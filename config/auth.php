<?php
require_once __DIR__ . '/db.php';

if (session_status() === PHP_SESSION_NONE) {
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'httponly' => true,
        'samesite' => 'Lax', // browser will not send the cookie on cross-site POSTs (CSRF protection)
    ]);
    session_start();
}

/**
 * Returns the logged-in user, re-read from the database on every request,
 * so a role change or deactivation by the admin takes effect immediately.
 */
function current_user(): ?array
{
    global $pdo;
    static $cached = false;
    if ($cached !== false) {
        return $cached;
    }

    $cached = null;
    $uid = (int) ($_SESSION['uid'] ?? 0);
    if ($uid > 0) {
        $stmt = $pdo->prepare('SELECT id, full_name, email, role, status FROM users WHERE id = :id');
        $stmt->execute([':id' => $uid]);
        $row = $stmt->fetch();
        if ($row && $row['status'] === 'verified') {
            $cached = $row;
        } else {
            unset($_SESSION['uid']);
        }
    }
    return $cached;
}

function require_login(): array
{
    $user = current_user();
    if (!$user) {
        http_response_code(401);
        echo json_encode(['error' => 'Please log in to continue.']);
        exit;
    }
    return $user;
}

/** Admin always passes. Pass [] for admin-only endpoints. */
function require_role(array $roles): array
{
    $user = require_login();
    if ($user['role'] !== 'admin' && !in_array($user['role'], $roles, true)) {
        http_response_code(403);
        echo json_encode(['error' => 'Your role is not allowed to do this.']);
        exit;
    }
    return $user;
}

/** Reads a JSON body, falling back to form fields. */
function request_data(): array
{
    $data = json_decode(file_get_contents('php://input'), true);
    return is_array($data) ? $data : $_POST;
}
