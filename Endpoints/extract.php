<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::error('Method not allowed', 405);
}

/** @var Database $db */
$pdo = $db->pdo();

$languages = [];
if (!empty($_POST['languages'])) {
    $decoded = json_decode((string) $_POST['languages'], true);
    if (is_array($decoded)) {
        $languages = array_values(array_filter(array_map('strval', $decoded)));
    }
}
if (!$languages) {
    $languages = ['en', 'hi'];
}

$files = [];
if (!empty($_FILES['images'])) {
    $images = $_FILES['images'];
    if (is_array($images['name'])) {
        $count = count($images['name']);
        for ($i = 0; $i < $count; $i++) {
            $files[] = [
                'name' => $images['name'][$i],
                'type' => $images['type'][$i],
                'tmp_name' => $images['tmp_name'][$i],
                'error' => $images['error'][$i],
                'size' => $images['size'][$i],
            ];
        }
    } else {
        $files[] = $images;
    }
} elseif (!empty($_FILES['image'])) {
    $files[] = $_FILES['image'];
}

if (!$files) {
    Response::error('At least one image is required');
}
if (count($files) > MAX_IMAGES_PER_BILL) {
    Response::error('Maximum ' . MAX_IMAGES_PER_BILL . ' images allowed');
}

$allowed = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
$imageParts = [];
$savedTempMeta = [];
$uploadDir = dirname(__DIR__) . '/uploads/tmp';
if (!is_dir($uploadDir)) {
    mkdir($uploadDir, 0775, true);
}

foreach ($files as $index => $file) {
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        Response::error('Upload failed for image #' . ($index + 1));
    }
    if (($file['size'] ?? 0) > UPLOAD_MAX_BYTES) {
        Response::error('Image #' . ($index + 1) . ' exceeds size limit');
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->file($file['tmp_name']) ?: ($file['type'] ?? '');
    if (!isset($allowed[$mime])) {
        Response::error('Unsupported image type: ' . $mime);
    }

    $bytes = file_get_contents($file['tmp_name']);
    if ($bytes === false) {
        Response::error('Could not read uploaded image');
    }

    $token = bin2hex(random_bytes(8));
    $rel = 'tmp/' . date('Ymd_His') . "_{$token}_{$index}." . $allowed[$mime];
    $abs = dirname(__DIR__) . '/uploads/' . $rel;
    if (!move_uploaded_file($file['tmp_name'], $abs)) {
        file_put_contents($abs, $bytes);
    }

    $imageParts[] = [
        'mime' => $mime,
        'base64' => base64_encode((string) file_get_contents($abs)),
    ];
    $savedTempMeta[] = [
        'temp_path' => $rel,
        'sort_order' => $index,
        'mime' => $mime,
    ];
}

try {
    $corrections = BillService::loadCorrections($pdo);
    $raw = Gemini::extractBill($imageParts, $corrections, $languages);
    $normalized = BillService::normalizeExtraction($raw);
    $normalized = BillService::applyCorrections($normalized, $corrections);
    $duplicates = BillService::findDuplicates(
        $pdo,
        $normalized['merchant_name'],
        $normalized['bill_date'],
        $normalized['total']
    );

    Response::ok([
        'extraction' => $normalized,
        'raw_ai' => $raw,
        'temp_images' => $savedTempMeta,
        'duplicates' => $duplicates,
    ]);
} catch (Throwable $e) {
    Response::serverError($e, 'Could not read the bill. Please try a clearer photo.');
}
