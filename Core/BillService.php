<?php
declare(strict_types=1);

class BillService
{
    public static function normalizeExtraction(array $data): array
    {
        $items = [];
        $needsReview = false;
        $computed = 0.0;

        foreach (($data['items'] ?? []) as $i => $item) {
            $qty = self::num($item['quantity'] ?? 1, 1.0);
            $unit = self::num($item['unit_price'] ?? 0, 0.0);
            $line = array_key_exists('line_total', $item) && $item['line_total'] !== null
                ? self::num($item['line_total'], $qty * $unit)
                : round($qty * $unit, 2);
            $confidence = self::confidence($item['confidence'] ?? 'medium');
            $itemNeeds = !empty($item['needs_review']) || $confidence === 'low';
            if ($itemNeeds) {
                $needsReview = true;
            }
            $computed += $line;
            $items[] = [
                'item_name' => trim((string) ($item['item_name'] ?? 'Unknown item')) ?: 'Unknown item',
                'quantity' => $qty,
                'unit_price' => $unit,
                'line_total' => $line,
                'confidence' => $confidence,
                'needs_review' => $itemNeeds,
                'sort_order' => $i,
            ];
        }

        $fieldConf = $data['field_confidence'] ?? [];
        foreach (['merchant_name', 'bill_date', 'total'] as $field) {
            $c = self::confidence($fieldConf[$field] ?? 'medium');
            $fieldConf[$field] = $c;
            if ($c === 'low') {
                $needsReview = true;
            }
        }

        $total = isset($data['total']) ? self::num($data['total'], null) : null;
        $subtotal = isset($data['subtotal']) ? self::num($data['subtotal'], null) : null;
        $tax = isset($data['tax']) ? self::num($data['tax'], null) : null;
        $computed = round($computed, 2);
        $totals = self::totalsCheck($computed, $total);

        return [
            'merchant_name' => self::nullableString($data['merchant_name'] ?? null),
            'bill_date' => self::nullableDate($data['bill_date'] ?? null),
            'currency' => self::nullableString($data['currency'] ?? 'INR') ?: 'INR',
            'detected_language' => self::nullableString($data['detected_language'] ?? null),
            'subtotal' => $subtotal,
            'tax' => $tax,
            'total' => $total,
            'computed_total' => $computed,
            'totals_check' => $totals,
            'totals_status' => $totals['status'],
            'notes' => self::nullableString($data['notes'] ?? null),
            'field_confidence' => $fieldConf,
            'needs_review' => $needsReview || $totals['status'] === 'mismatch',
            'items' => $items,
        ];
    }

    public static function totalsCheck(float $computed, ?float $reported): array
    {
        if ($reported === null) {
            return [
                'computed' => $computed,
                'reported_total' => null,
                'delta' => null,
                'status' => 'unknown',
            ];
        }
        $delta = round($computed - $reported, 2);
        $abs = abs($delta);
        if ($abs < 0.005) {
            $status = 'match';
        } elseif ($abs <= TOTALS_TOLERANCE) {
            $status = 'tolerance';
        } else {
            $status = 'mismatch';
        }
        return [
            'computed' => $computed,
            'reported_total' => $reported,
            'delta' => $delta,
            'status' => $status,
        ];
    }

    public static function findDuplicates(PDO $pdo, ?string $merchant, ?string $billDate, ?float $total, ?int $excludeId = null): array
    {
        if (!$billDate || $total === null) {
            return [];
        }
        $sql = 'SELECT id, merchant_name, bill_date, total, created_at
                FROM bills
                WHERE bill_date = ?
                  AND ABS(COALESCE(total, 0) - ?) <= ?
                  AND status = \'saved\'';
        $params = [$billDate, $total, TOTALS_TOLERANCE];
        if ($excludeId) {
            $sql .= ' AND id <> ?';
            $params[] = $excludeId;
        }
        $sql .= ' ORDER BY id DESC LIMIT 5';
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll();

        if (!$merchant) {
            return $rows;
        }

        $norm = self::normalizeName($merchant);
        return array_values(array_filter($rows, static function ($row) use ($norm) {
            if (!$row['merchant_name']) {
                return true;
            }
            similar_text($norm, self::normalizeName($row['merchant_name']), $percent);
            return $percent >= 70;
        }));
    }

    public static function loadCorrections(PDO $pdo, int $limit = 40): array
    {
        $stmt = $pdo->prepare('SELECT scope, raw_value, corrected_value, merchant_hint, hit_count
                               FROM corrections
                               ORDER BY hit_count DESC, updated_at DESC
                               LIMIT ?');
        $stmt->bindValue(1, $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll();
    }

    public static function applyCorrections(array $normalized, array $corrections): array
    {
        $itemMap = [];
        $merchantMap = [];
        foreach ($corrections as $c) {
            $key = mb_strtolower(trim($c['raw_value']));
            if ($c['scope'] === 'merchant') {
                $merchantMap[$key] = $c['corrected_value'];
            } else {
                $itemMap[$key] = $c['corrected_value'];
            }
        }

        if ($normalized['merchant_name']) {
            $k = mb_strtolower(trim($normalized['merchant_name']));
            if (isset($merchantMap[$k])) {
                $normalized['merchant_name'] = $merchantMap[$k];
            }
        }

        foreach ($normalized['items'] as &$item) {
            $k = mb_strtolower(trim($item['item_name']));
            if (isset($itemMap[$k])) {
                $item['item_name'] = $itemMap[$k];
            }
        }
        unset($item);

        return $normalized;
    }

    public static function recordCorrections(PDO $pdo, ?array $rawAi, array $final, ?string $merchantHint): void
    {
        if (!$rawAi) {
            return;
        }

        $rawMerchant = self::nullableString($rawAi['merchant_name'] ?? null);
        $finalMerchant = self::nullableString($final['merchant_name'] ?? null);
        if ($rawMerchant && $finalMerchant && self::normalizeName($rawMerchant) !== self::normalizeName($finalMerchant)) {
            self::upsertCorrection($pdo, 'merchant', $rawMerchant, $finalMerchant, null);
        }

        $rawItems = $rawAi['items'] ?? [];
        $finalItems = $final['items'] ?? [];
        $count = min(count($rawItems), count($finalItems));
        for ($i = 0; $i < $count; $i++) {
            $rawName = trim((string) ($rawItems[$i]['item_name'] ?? ''));
            $finalName = trim((string) ($finalItems[$i]['item_name'] ?? ''));
            if ($rawName !== '' && $finalName !== '' && self::normalizeName($rawName) !== self::normalizeName($finalName)) {
                self::upsertCorrection($pdo, 'item_name', $rawName, $finalName, $merchantHint);
            }
        }
    }

    private static function upsertCorrection(PDO $pdo, string $scope, string $raw, string $corrected, ?string $merchantHint): void
    {
        $stmt = $pdo->prepare(
            'INSERT INTO corrections (scope, raw_value, corrected_value, merchant_hint, hit_count)
             VALUES (?, ?, ?, ?, 1)
             ON DUPLICATE KEY UPDATE
               corrected_value = VALUES(corrected_value),
               hit_count = hit_count + 1,
               updated_at = CURRENT_TIMESTAMP'
        );
        $stmt->execute([$scope, mb_substr($raw, 0, 255), mb_substr($corrected, 0, 255), $merchantHint]);
    }

    private static function normalizeName(string $value): string
    {
        $value = mb_strtolower(trim($value));
        return preg_replace('/\s+/', ' ', $value) ?? $value;
    }

    private static function confidence(mixed $value): string
    {
        $v = strtolower((string) $value);
        return in_array($v, ['high', 'medium', 'low'], true) ? $v : 'medium';
    }

    private static function num(mixed $value, ?float $fallback): ?float
    {
        if ($value === null || $value === '') {
            return $fallback;
        }
        if (is_string($value)) {
            $value = preg_replace('/[^0-9.\-]/', '', $value);
        }
        if (!is_numeric($value)) {
            return $fallback;
        }
        return round((float) $value, 2);
    }

    private static function nullableString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $s = trim((string) $value);
        return $s === '' ? null : $s;
    }

    private static function nullableDate(mixed $value): ?string
    {
        $s = self::nullableString($value);
        if (!$s) {
            return null;
        }
        $dt = date_create($s);
        return $dt ? $dt->format('Y-m-d') : null;
    }
}
