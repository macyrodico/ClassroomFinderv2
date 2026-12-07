<?php
// Admin-only viewer for uploaded photo IDs (the uploads/ folder itself is blocked from the web).
require_once __DIR__ . '/../config/auth.php';
header_remove('Content-Type');

$admin = current_user();
if (!$admin || $admin['role'] !== 'admin') {
    http_response_code(403);
    header('Content-Type: text/plain');
    echo 'Forbidden';
    exit;
}

$userId = (int) ($_GET['user_id'] ?? 0);
$stmt = $pdo->prepare('SELECT id_photo_path FROM users WHERE id = :id');
$stmt->execute([':id' => $userId]);
$row = $stmt->fetch();

$base = realpath(__DIR__ . '/../uploads/ids');
$file = $row && $row['id_photo_path'] ? realpath(__DIR__ . '/../' . $row['id_photo_path']) : false;

if (!$base || !$file || strpos($file, $base) !== 0 || !is_file($file)) {
    http_response_code(404);
    header('Content-Type: text/plain');
    echo 'Not found';
    exit;
}

$mime = (new finfo(FILEINFO_MIME_TYPE))->file($file);
header('Content-Type: ' . $mime);
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, max-age=300');
readfile($file);
