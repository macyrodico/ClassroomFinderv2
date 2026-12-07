<?php
require_once __DIR__ . '/../config/auth.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed']);
    exit;
}

$data = request_data();
$email = strtolower(trim($data['email'] ?? ''));
$password = (string) ($data['password'] ?? '');

if ($email === '' || $password === '') {
    http_response_code(400);
    echo json_encode(['error' => 'Email and password are required.']);
    exit;
}

$stmt = $pdo->prepare('SELECT id, full_name, email, password_hash, role, status FROM users WHERE email = :email');
$stmt->execute([':email' => $email]);
$user = $stmt->fetch();

// Same message for "no such user" and "wrong password" so emails can't be guessed
if (!$user || !password_verify($password, $user['password_hash'])) {
    http_response_code(401);
    echo json_encode(['error' => 'Incorrect email or password.']);
    exit;
}

if ($user['status'] === 'pending') {
    http_response_code(403);
    echo json_encode(['error' => 'Your account is still waiting for the admin to verify your ID/certificate. You can log in once it is verified.']);
    exit;
}

if ($user['status'] !== 'verified') {
    http_response_code(403);
    echo json_encode(['error' => 'Your account could not be verified. Please contact the admin.']);
    exit;
}

session_regenerate_id(true); // prevents session fixation
$_SESSION['uid'] = (int) $user['id'];

echo json_encode([
    'message' => 'Logged in.',
    'user' => [
        'id' => (int) $user['id'],
        'full_name' => $user['full_name'],
        'email' => $user['email'],
        'role' => $user['role'],
    ],
]);
