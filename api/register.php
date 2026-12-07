<?php
require_once __DIR__ . '/../config/db.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed']);
    exit;
}

$fullName = trim($_POST['full_name'] ?? '');
$email = strtolower(trim($_POST['email'] ?? ''));
$role = $_POST['role'] ?? '';
$password = (string) ($_POST['password'] ?? '');
$passwordConfirm = (string) ($_POST['password_confirm'] ?? '');
$dpaAccepted = isset($_POST['dpa_accepted']) && $_POST['dpa_accepted'] === '1';

// Replace '@pup.edu.ph' with your actual institutional domain
$allowedDomain = '@pup.edu.ph';

if ($fullName === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || substr($email, -strlen($allowedDomain)) !== $allowedDomain) {
    http_response_code(400);
    echo json_encode(['error' => "Please enter a valid institutional email ending in {$allowedDomain}."]);
    exit;
}

// 'admin' can NOT be self-registered. Admins are created in the database / promoted by another admin.
if (!in_array($role, ['student_leader', 'class_officer', 'faculty'], true)) {
    http_response_code(400);
    echo json_encode(['error' => 'Invalid user role selected.']);
    exit;
}

if (strlen($password) < 8) {
    http_response_code(400);
    echo json_encode(['error' => 'Password must be at least 8 characters.']);
    exit;
}

if ($password !== $passwordConfirm) {
    http_response_code(400);
    echo json_encode(['error' => 'Passwords do not match.']);
    exit;
}

if (!$dpaAccepted) {
    http_response_code(400);
    echo json_encode(['error' => 'Data Privacy Act consent is required to register.']);
    exit;
}

// Check duplicate BEFORE saving any file
$dup = $pdo->prepare('SELECT id FROM users WHERE email = :email LIMIT 1');
$dup->execute([':email' => $email]);
if ($dup->fetch()) {
    http_response_code(409);
    echo json_encode(['error' => 'That institutional email is already registered.']);
    exit;
}

// EVERY role must upload proof for the admin to review: a student ID, or a faculty ID / certificate
if (!isset($_FILES['verification_doc']) || $_FILES['verification_doc']['error'] !== UPLOAD_ERR_OK) {
    http_response_code(400);
    echo json_encode(['error' => 'Please upload your ID or certificate (JPG, PNG or PDF, max 5 MB) so the admin can verify you.']);
    exit;
}

$maxBytes = 5 * 1024 * 1024; // 5 MB
if ($_FILES['verification_doc']['size'] > $maxBytes) {
    http_response_code(400);
    echo json_encode(['error' => 'The ID/certificate file must be 5 MB or smaller.']);
    exit;
}

$finfo = new finfo(FILEINFO_MIME_TYPE);
$mime = $finfo->file($_FILES['verification_doc']['tmp_name']);
$allowedMimes = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'application/pdf' => 'pdf'];

if (!isset($allowedMimes[$mime])) {
    http_response_code(400);
    echo json_encode(['error' => 'Only JPG, PNG and PDF files are allowed.']);
    exit;
}

$uploadDir = __DIR__ . '/../uploads/ids/';
if (!is_dir($uploadDir)) {
    mkdir($uploadDir, 0775, true);
}

$filename = 'id_' . time() . '_' . bin2hex(random_bytes(4)) . '.' . $allowedMimes[$mime];
$destination = $uploadDir . $filename;

if (!move_uploaded_file($_FILES['verification_doc']['tmp_name'], $destination)) {
    http_response_code(500);
    echo json_encode(['error' => 'Failed to save the uploaded file.']);
    exit;
}

$idPhotoPath = 'uploads/ids/' . $filename;
$savedFile = $destination;

try {
    $stmt = $pdo->prepare(
        'INSERT INTO users (full_name, email, password_hash, role, verification_doc_path, dpa_accepted, status)
         VALUES (:full_name, :email, :password_hash, :role, :doc_path, 1, :status)'
    );
    $stmt->execute([
        ':full_name' => $fullName,
        ':email' => $email,
        ':password_hash' => password_hash($password, PASSWORD_DEFAULT),
        ':role' => $role,
        ':doc_path' => $idPhotoPath,
        ':status' => 'pending',
    ]);

    echo json_encode([
        'message' => 'Registration received. The admin will review your ID/certificate. You can log in once your account is verified.',
    ]);
} catch (PDOException $e) {
    if ($savedFile && file_exists($savedFile)) { unlink($savedFile); } // no orphan uploads
    if ($e->getCode() === '23000') {
        http_response_code(409);
        echo json_encode(['error' => 'That institutional email is already registered.']);
    } else {
        http_response_code(500);
        echo json_encode(['error' => db_error_message($e)]);
    }
}
