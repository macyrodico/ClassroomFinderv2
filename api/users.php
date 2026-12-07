<?php
require_once __DIR__ . '/../config/auth.php';

$admin = require_role([]); // admin only
$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'GET') {
    $stmt = $pdo->query(
        "SELECT id, full_name, email, role, status, (verification_doc_path IS NOT NULL) AS has_doc, created_at
         FROM users
         ORDER BY FIELD(status, 'pending', 'rejected', 'verified'), created_at DESC"
    );
    echo json_encode(['users' => $stmt->fetchAll(), 'me' => (int) $admin['id']]);
    exit;
}

if ($method === 'POST') {
    $data = request_data();
    $action = $data['action'] ?? '';
    $userId = (int) ($data['user_id'] ?? 0);

    if ($userId <= 0) {
        http_response_code(400);
        echo json_encode(['error' => 'Invalid user.']);
        exit;
    }

    // Prevents the admin from locking themselves out
    if ($userId === (int) $admin['id']) {
        http_response_code(400);
        echo json_encode(['error' => 'You cannot change your own role or status.']);
        exit;
    }

    // Older cached front-end builds send 'set_active'; map it to the current action
    if ($action === 'set_active') {
        $action = 'set_status';
        $data['status'] = !empty($data['active']) ? 'verified' : 'rejected';
    }

    if ($action === 'set_role') {
        $role = $data['role'] ?? '';
        if (!in_array($role, ['student_leader', 'class_officer', 'faculty', 'admin'], true)) {
            http_response_code(400);
            echo json_encode(['error' => 'Invalid role.']);
            exit;
        }
        $stmt = $pdo->prepare('UPDATE users SET role = :role WHERE id = :id');
        $stmt->execute([':role' => $role, ':id' => $userId]);
        echo json_encode(['message' => 'Role updated.']);
        exit;
    }

    if ($action === 'set_status') {
        $status = $data['status'] ?? '';
        if (!in_array($status, ['verified', 'rejected'], true)) {
            http_response_code(400);
            echo json_encode(['error' => 'Invalid status.']);
            exit;
        }
        $stmt = $pdo->prepare('UPDATE users SET status = :s WHERE id = :id');
        $stmt->execute([':s' => $status, ':id' => $userId]);
        echo json_encode(['message' => $status === 'verified'
            ? 'Account verified. The user can now log in.'
            : 'Account rejected. The user can no longer log in.']);
        exit;
    }

    http_response_code(400);
    echo json_encode(['error' => 'Unknown action.']);
    exit;
}

http_response_code(405);
echo json_encode(['error' => 'Method not allowed']);
