<?php
require_once __DIR__ . '/../config/auth.php';

$user = current_user();
echo json_encode(['user' => $user ? [
    'id' => (int) $user['id'],
    'full_name' => $user['full_name'],
    'email' => $user['email'],
    'role' => $user['role'],
] : null]);
