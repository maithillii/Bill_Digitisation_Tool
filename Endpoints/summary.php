<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

/** @var Database $db */
$pdo = $db->pdo();

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    Response::error('Method not allowed', 405);
}

$today = new DateTimeImmutable('today');
$weekStart = $today->modify('monday this week')->format('Y-m-d');
$monthStart = $today->format('Y-m-01');
$todayStr = $today->format('Y-m-d');

function periodStats(PDO $pdo, string $from, string $to): array
{
    // Prefer bill_date; fall back to created_at so undated bills still count.
    $dateExpr = 'COALESCE(bill_date, DATE(created_at))';

    $stmt = $pdo->prepare(
        "SELECT
            COUNT(*) AS bill_count,
            COALESCE(SUM(COALESCE(total, computed_total, 0)), 0) AS total_spent,
            COALESCE(AVG(COALESCE(total, computed_total, 0)), 0) AS avg_bill
         FROM bills
         WHERE status = 'saved'
           AND {$dateExpr} >= ?
           AND {$dateExpr} <= ?"
    );
    $stmt->execute([$from, $to]);
    $row = $stmt->fetch() ?: [];

    $byMerchant = $pdo->prepare(
        "SELECT
            COALESCE(NULLIF(TRIM(merchant_name), ''), 'Unknown') AS merchant_name,
            COUNT(*) AS bill_count,
            COALESCE(SUM(COALESCE(total, computed_total, 0)), 0) AS total_spent
         FROM bills
         WHERE status = 'saved'
           AND {$dateExpr} >= ?
           AND {$dateExpr} <= ?
         GROUP BY COALESCE(NULLIF(TRIM(merchant_name), ''), 'Unknown')
         ORDER BY total_spent DESC
         LIMIT 12"
    );
    $byMerchant->execute([$from, $to]);

    return [
        'from' => $from,
        'to' => $to,
        'bill_count' => (int) ($row['bill_count'] ?? 0),
        'total_spent' => round((float) ($row['total_spent'] ?? 0), 2),
        'avg_bill' => round((float) ($row['avg_bill'] ?? 0), 2),
        'by_merchant' => array_map(static function (array $m): array {
            return [
                'merchant_name' => $m['merchant_name'],
                'bill_count' => (int) $m['bill_count'],
                'total_spent' => round((float) $m['total_spent'], 2),
            ];
        }, $byMerchant->fetchAll()),
    ];
}

Response::ok([
    'currency' => 'INR',
    'week' => periodStats($pdo, $weekStart, $todayStr),
    'month' => periodStats($pdo, $monthStart, $todayStr),
]);
