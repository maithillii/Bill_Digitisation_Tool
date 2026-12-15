<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

/** @var Database $db */
$pdo = $db->pdo();

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    Response::error('Method not allowed', 405);
}

$imageId = isset($_GET['image_id']) ? (int) $_GET['image_id'] : 0;
$billId = isset($_GET['bill_id']) ? (int) $_GET['bill_id'] : 0;

if ($imageId <= 0 || $billId <= 0) {
    Response::error('bill_id and image_id are required');
}

$stmt = $pdo->prepare(
    'SELECT id, bill_id, image_path FROM bill_images WHERE id = ? AND bill_id = ? LIMIT 1'
);
$stmt->execute([$imageId, $billId]);
$row = $stmt->fetch();
if (!$row) {
    Response::error('Image not found', 404);
}

$rel = (string) $row['image_path'];
if ($rel === '' || str_contains($rel, '..') || !str_starts_with($rel, 'bills/')) {
    Response::error('Invalid image path', 400);
}

$abs = dirname(__DIR__) . '/uploads/' . $rel;
if (!is_file($abs)) {
    Response::error('Image file missing', 404);
}

$finfo = new finfo(FILEINFO_MIME_TYPE);
$mime = $finfo->file($abs) ?: 'application/octet-stream';
$allowed = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];
if (!in_array($mime, $allowed, true)) {
    Response::error('Unsupported image type', 415);
}

header('Content-Type: ' . $mime);
header('Content-Length: ' . (string) filesize($abs));
header('Cache-Control: private, max-age=3600');
header('Access-Control-Allow-Origin: ' . FRONTEND_ORIGIN);
readfile($abs);
exit;
