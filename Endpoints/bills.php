<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

/** @var Database $db */
$pdo = $db->pdo();
$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'GET') {
    $id = isset($_GET['id']) ? (int) $_GET['id'] : 0;
    if ($id > 0) {
        $bill = fetchBill($pdo, $id);
        if (!$bill) {
            Response::error('Bill not found', 404);
        }
        Response::ok(['bill' => $bill]);
    }

    $q = trim((string) ($_GET['q'] ?? ''));
    $from = trim((string) ($_GET['from'] ?? ''));
    $to = trim((string) ($_GET['to'] ?? ''));
    $minTotal = $_GET['min_total'] ?? null;
    $maxTotal = $_GET['max_total'] ?? null;
    $needsReview = $_GET['needs_review'] ?? null;

    $sql = 'SELECT b.*,
                   (SELECT COUNT(*) FROM bill_items bi WHERE bi.bill_id = b.id) AS item_count
            FROM bills b
            WHERE b.status = \'saved\'';
    $params = [];

    if ($q !== '') {
        $sql .= ' AND (
            b.merchant_name LIKE ?
            OR EXISTS (
              SELECT 1 FROM bill_items bi2
              WHERE bi2.bill_id = b.id AND bi2.item_name LIKE ?
            )
        )';
        $like = '%' . $q . '%';
        $params[] = $like;
        $params[] = $like;
    }
    if ($from !== '') {
        $sql .= ' AND b.bill_date >= ?';
        $params[] = $from;
    }
    if ($to !== '') {
        $sql .= ' AND b.bill_date <= ?';
        $params[] = $to;
    }
    if ($minTotal !== null && $minTotal !== '') {
        $sql .= ' AND b.total >= ?';
        $params[] = (float) $minTotal;
    }
    if ($maxTotal !== null && $maxTotal !== '') {
        $sql .= ' AND b.total <= ?';
        $params[] = (float) $maxTotal;
    }
    if ($needsReview === '1' || $needsReview === 'true') {
        $sql .= ' AND b.needs_review = 1';
    } elseif ($needsReview === '0' || $needsReview === 'false') {
        $sql .= ' AND b.needs_review = 0';
    }

    $sql .= ' ORDER BY b.created_at DESC, b.id DESC LIMIT 200';
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    Response::ok(['bills' => $stmt->fetchAll()]);
}

if ($method === 'POST') {
    $payload = json_decode(file_get_contents('php://input') ?: '{}', true);
    if (!is_array($payload)) {
        Response::error('Invalid JSON body');
    }

    $force = !empty($payload['force']);
    $rawAi = $payload['raw_ai'] ?? null;
    $billData = $payload['bill'] ?? $payload;
    $items = $billData['items'] ?? [];
    if (!is_array($items) || !$items) {
        Response::error('At least one line item is required');
    }

    $normalized = BillService::normalizeExtraction([
        'merchant_name' => $billData['merchant_name'] ?? null,
        'bill_date' => $billData['bill_date'] ?? null,
        'currency' => $billData['currency'] ?? 'INR',
        'detected_language' => $billData['detected_language'] ?? null,
        'subtotal' => $billData['subtotal'] ?? null,
        'tax' => $billData['tax'] ?? null,
        'total' => $billData['total'] ?? null,
        'notes' => $billData['notes'] ?? null,
        'field_confidence' => $billData['field_confidence'] ?? [],
        'items' => $items,
    ]);

    $duplicates = BillService::findDuplicates(
        $pdo,
        $normalized['merchant_name'],
        $normalized['bill_date'],
        $normalized['total']
    );
    if ($duplicates && !$force) {
        Response::json([
            'ok' => false,
            'error' => 'Possible duplicate bill',
            'code' => 'duplicate',
            'duplicates' => $duplicates,
            'bill' => $normalized,
        ], 409);
    }

    $tempImages = $payload['temp_images'] ?? [];
    if (!is_array($tempImages)) {
        $tempImages = [];
    }

    try {
        $pdo->beginTransaction();

        $stmt = $pdo->prepare(
            'INSERT INTO bills (
                merchant_name, bill_date, subtotal, tax, total, computed_total, totals_status,
                currency, detected_language, needs_review, status, raw_ai_json, notes
             ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, \'saved\', ?, ?)'
        );
        $stmt->execute([
            $normalized['merchant_name'],
            $normalized['bill_date'],
            $normalized['subtotal'],
            $normalized['tax'],
            $normalized['total'],
            $normalized['computed_total'],
            $normalized['totals_status'],
            $normalized['currency'],
            $normalized['detected_language'],
            $normalized['needs_review'] ? 1 : 0,
            $rawAi ? json_encode($rawAi, JSON_UNESCAPED_UNICODE) : null,
            $normalized['notes'],
        ]);
        $billId = (int) $pdo->lastInsertId();

        $itemStmt = $pdo->prepare(
            'INSERT INTO bill_items (
                bill_id, item_name, quantity, unit_price, line_total, confidence, needs_review, sort_order
             ) VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        foreach ($normalized['items'] as $item) {
            $itemStmt->execute([
                $billId,
                $item['item_name'],
                $item['quantity'],
                $item['unit_price'],
                $item['line_total'],
                $item['confidence'],
                $item['needs_review'] ? 1 : 0,
                $item['sort_order'],
            ]);
        }

        $permanentDir = dirname(__DIR__) . '/uploads/bills/' . $billId;
        if (!is_dir($permanentDir)) {
            mkdir($permanentDir, 0775, true);
        }
        $imgStmt = $pdo->prepare(
            'INSERT INTO bill_images (bill_id, image_path, sort_order) VALUES (?, ?, ?)'
        );
        foreach ($tempImages as $img) {
            $tempRel = (string) ($img['temp_path'] ?? '');
            $sort = (int) ($img['sort_order'] ?? 0);
            // Only accept files from this upload's temp folder.
            if (
                $tempRel === ''
                || str_contains($tempRel, '..')
                || !preg_match('#^tmp/[A-Za-z0-9_]+\.(jpg|png|webp)$#', $tempRel)
            ) {
                continue;
            }
            $src = dirname(__DIR__) . '/uploads/' . $tempRel;
            if (!is_file($src)) {
                continue;
            }
            $base = basename($tempRel);
            $destRel = 'bills/' . $billId . '/' . $base;
            $dest = dirname(__DIR__) . '/uploads/' . $destRel;
            rename($src, $dest);
            $imgStmt->execute([$billId, $destRel, $sort]);
        }

        BillService::recordCorrections(
            $pdo,
            is_array($rawAi) ? $rawAi : null,
            $normalized,
            $normalized['merchant_name']
        );

        $pdo->commit();
        Response::ok(['bill' => fetchBill($pdo, $billId)], 201);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        Response::serverError($e, 'Could not save the bill.');
    }
}

if ($method === 'PUT' || $method === 'PATCH') {
    $payload = json_decode(file_get_contents('php://input') ?: '{}', true);
    if (!is_array($payload)) {
        Response::error('Invalid JSON body');
    }

    $id = isset($_GET['id']) ? (int) $_GET['id'] : (int) ($payload['id'] ?? 0);
    if ($id <= 0) {
        Response::error('id is required');
    }

    $existing = fetchBill($pdo, $id);
    if (!$existing) {
        Response::error('Bill not found', 404);
    }

    $force = !empty($payload['force']);
    $billData = $payload['bill'] ?? $payload;
    $items = $billData['items'] ?? [];
    if (!is_array($items) || !$items) {
        Response::error('At least one line item is required');
    }

    $normalized = BillService::normalizeExtraction([
        'merchant_name' => $billData['merchant_name'] ?? null,
        'bill_date' => $billData['bill_date'] ?? null,
        'currency' => $billData['currency'] ?? 'INR',
        'detected_language' => $billData['detected_language'] ?? ($existing['detected_language'] ?? null),
        'subtotal' => $billData['subtotal'] ?? null,
        'tax' => $billData['tax'] ?? null,
        'total' => $billData['total'] ?? null,
        'notes' => $billData['notes'] ?? null,
        'field_confidence' => $billData['field_confidence'] ?? [],
        'items' => $items,
    ]);

    $duplicates = BillService::findDuplicates(
        $pdo,
        $normalized['merchant_name'],
        $normalized['bill_date'],
        $normalized['total'],
        $id
    );
    if ($duplicates && !$force) {
        Response::json([
            'ok' => false,
            'error' => 'Possible duplicate bill',
            'code' => 'duplicate',
            'duplicates' => $duplicates,
            'bill' => $normalized,
        ], 409);
    }

    try {
        $pdo->beginTransaction();

        $stmt = $pdo->prepare(
            'UPDATE bills SET
                merchant_name = ?, bill_date = ?, subtotal = ?, tax = ?, total = ?,
                computed_total = ?, totals_status = ?, currency = ?, detected_language = ?,
                needs_review = ?, notes = ?
             WHERE id = ?'
        );
        $stmt->execute([
            $normalized['merchant_name'],
            $normalized['bill_date'],
            $normalized['subtotal'],
            $normalized['tax'],
            $normalized['total'],
            $normalized['computed_total'],
            $normalized['totals_status'],
            $normalized['currency'],
            $normalized['detected_language'],
            $normalized['needs_review'] ? 1 : 0,
            $normalized['notes'],
            $id,
        ]);

        $pdo->prepare('DELETE FROM bill_items WHERE bill_id = ?')->execute([$id]);
        $itemStmt = $pdo->prepare(
            'INSERT INTO bill_items (
                bill_id, item_name, quantity, unit_price, line_total, confidence, needs_review, sort_order
             ) VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        foreach ($normalized['items'] as $item) {
            $itemStmt->execute([
                $id,
                $item['item_name'],
                $item['quantity'],
                $item['unit_price'],
                $item['line_total'],
                $item['confidence'],
                $item['needs_review'] ? 1 : 0,
                $item['sort_order'],
            ]);
        }

        $rawAi = null;
        if (!empty($existing['raw_ai_json'])) {
            $decoded = json_decode((string) $existing['raw_ai_json'], true);
            $rawAi = is_array($decoded) ? $decoded : null;
        }
        BillService::recordCorrections(
            $pdo,
            $rawAi,
            $normalized,
            $normalized['merchant_name']
        );

        $pdo->commit();
        Response::ok(['bill' => fetchBill($pdo, $id)]);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        Response::serverError($e, 'Could not save the bill.');
    }
}

if ($method === 'DELETE') {
    $id = isset($_GET['id']) ? (int) $_GET['id'] : 0;
    if ($id <= 0) {
        Response::error('id is required');
    }

    $imgStmt = $pdo->prepare('SELECT image_path FROM bill_images WHERE bill_id = ?');
    $imgStmt->execute([$id]);
    $paths = $imgStmt->fetchAll(PDO::FETCH_COLUMN);

    $stmt = $pdo->prepare('DELETE FROM bills WHERE id = ?');
    $stmt->execute([$id]);
    if ($stmt->rowCount() === 0) {
        Response::error('Bill not found', 404);
    }

    foreach ($paths as $rel) {
        $rel = (string) $rel;
        if ($rel === '' || str_contains($rel, '..')) {
            continue;
        }
        $abs = dirname(__DIR__) . '/uploads/' . $rel;
        if (is_file($abs)) {
            @unlink($abs);
        }
    }
    $dir = dirname(__DIR__) . '/uploads/bills/' . $id;
    if (is_dir($dir)) {
        @rmdir($dir);
    }

    Response::ok(['deleted' => $id]);
}

Response::error('Method not allowed', 405);

function fetchBill(PDO $pdo, int $id): ?array
{
    $stmt = $pdo->prepare('SELECT * FROM bills WHERE id = ?');
    $stmt->execute([$id]);
    $bill = $stmt->fetch();
    if (!$bill) {
        return null;
    }

    $items = $pdo->prepare('SELECT * FROM bill_items WHERE bill_id = ? ORDER BY sort_order, id');
    $items->execute([$id]);
    $bill['items'] = $items->fetchAll();

    $images = $pdo->prepare('SELECT * FROM bill_images WHERE bill_id = ? ORDER BY sort_order, id');
    $images->execute([$id]);
    $bill['images'] = $images->fetchAll();

    $bill['totals_check'] = BillService::totalsCheck(
        (float) ($bill['computed_total'] ?? 0),
        $bill['total'] !== null ? (float) $bill['total'] : null
    );
    $bill['needs_review'] = (bool) $bill['needs_review'];
    return $bill;
}
