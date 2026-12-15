<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

/** @var Database $db */
$pdo = $db->pdo();

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    Response::error('Method not allowed', 405);
}

$billId = isset($_GET['bill_id']) ? (int) $_GET['bill_id'] : 0;
$from = trim((string) ($_GET['from'] ?? ''));
$to = trim((string) ($_GET['to'] ?? ''));

$sql = 'SELECT b.id AS bill_id, b.merchant_name, b.bill_date, b.currency, b.total AS bill_total,
               bi.item_name, bi.quantity, bi.unit_price, bi.line_total
        FROM bills b
        INNER JOIN bill_items bi ON bi.bill_id = b.id
        WHERE b.status = \'saved\'';
$params = [];

if ($billId > 0) {
    $sql .= ' AND b.id = ?';
    $params[] = $billId;
}
if ($from !== '') {
    $sql .= ' AND b.bill_date >= ?';
    $params[] = $from;
}
if ($to !== '') {
    $sql .= ' AND b.bill_date <= ?';
    $params[] = $to;
}

$sql .= ' ORDER BY b.bill_date DESC, b.id DESC, bi.sort_order ASC, bi.id ASC';
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$rows = $stmt->fetchAll();

$filename = $billId > 0 ? "bill_{$billId}.csv" : 'bills_export.csv';
header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Access-Control-Allow-Origin: ' . FRONTEND_ORIGIN);
header('Access-Control-Allow-Headers: Content-Type, X-API-KEY');

$out = fopen('php://output', 'w');
fputcsv($out, ['bill_id', 'merchant_name', 'bill_date', 'currency', 'item_name', 'quantity', 'unit_price', 'line_total', 'bill_total']);
foreach ($rows as $row) {
    fputcsv($out, [
        $row['bill_id'],
        $row['merchant_name'],
        $row['bill_date'],
        $row['currency'],
        $row['item_name'],
        $row['quantity'],
        $row['unit_price'],
        $row['line_total'],
        $row['bill_total'],
    ]);
}
fclose($out);
exit;
