<?php
require_once __DIR__ . '/../config/auth.php';

$user = require_login();
$method = $_SERVER['REQUEST_METHOD'];
$allowedEquipment = ['Remote', 'HDMI', 'Remote & HDMI'];

if ($method === 'GET') {
    $stmt = $pdo->query(
        'SELECT id, item_name, borrower_name, user_id, room_code, quantity, borrowed_at, returned_at, state
         FROM equipment_logs
         ORDER BY id DESC
         LIMIT 200'
    );
    $logs = $stmt->fetchAll();
    $privileged = in_array($user['role'], ['faculty', 'admin'], true);
    foreach ($logs as &$log) {
        $log['can_return'] = $log['state'] === 'Checked-Out'
            && ($privileged || (int) $log['user_id'] === (int) $user['id']);
    }
    unset($log);
    echo json_encode(['logs' => $logs]);
    exit;
}

if ($method === 'POST') {
    $data = request_data();
    $action = $data['action'] ?? 'borrow';

    if ($action === 'return') {
        $logId = (int) ($data['log_id'] ?? 0);
        if ($logId <= 0) {
            http_response_code(400);
            echo json_encode(['error' => 'Invalid equipment log ID.']);
            exit;
        }

        $find = $pdo->prepare("SELECT user_id FROM equipment_logs WHERE id = :id AND state = 'Checked-Out'");
        $find->execute([':id' => $logId]);
        $log = $find->fetch();
        if (!$log) {
            http_response_code(404);
            echo json_encode(['error' => 'Active checked-out record not found.']);
            exit;
        }

        $privileged = in_array($user['role'], ['faculty', 'admin'], true);
        if (!$privileged && (int) $log['user_id'] !== (int) $user['id']) {
            http_response_code(403);
            echo json_encode(['error' => 'Only the borrower, faculty, or admin can mark this as returned.']);
            exit;
        }

        $stmt = $pdo->prepare(
            "UPDATE equipment_logs
             SET state = 'Returned', returned_at = CURRENT_TIMESTAMP
             WHERE id = :id AND state = 'Checked-Out'"
        );
        $stmt->execute([':id' => $logId]);

        echo json_encode(['message' => 'Equipment marked as returned.']);
        exit;
    }

    $itemName = trim($data['item_name'] ?? '');
    $borrowerName = $user['full_name']; // taken from the login, not typed
    $roomCode = strtoupper(trim($data['room_code'] ?? ''));
    $quantity = 1; // Enforced 1-to-1 per room

    if (!in_array($itemName, $allowedEquipment, true)) {
        http_response_code(400);
        echo json_encode(['error' => 'Only Remote, HDMI, or Remote & HDMI can be borrowed.']);
        exit;
    }

    if ($roomCode === '') {
        http_response_code(400);
        echo json_encode(['error' => 'Please choose a room.']);
        exit;
    }

    $roomCheck = $pdo->prepare('SELECT id, room_code FROM rooms WHERE room_code = :room_code LIMIT 1');
    $roomCheck->execute([':room_code' => $roomCode]);
    $roomRow = $roomCheck->fetch();
    if (!$roomRow) {
        http_response_code(404);
        echo json_encode(['error' => "Room {$roomCode} does not exist."]);
        exit;
    }
    $roomCode = $roomRow['room_code'];

    // Enforce 1-to-1 per room: block duplicate active checkouts for the same room (transaction avoids a race)
    $itemsToCheck = $itemName === 'Remote & HDMI'
        ? ['Remote', 'HDMI', 'Remote & HDMI']
        : [$itemName, 'Remote & HDMI'];

    $pdo->beginTransaction();
    $pdo->prepare('SELECT id FROM rooms WHERE id = :id FOR UPDATE')->execute([':id' => $roomRow['id']]);

    $placeholders = implode(',', array_fill(0, count($itemsToCheck), '?'));
    $dupStmt = $pdo->prepare(
        "SELECT item_name FROM equipment_logs
         WHERE room_code = ? AND state = 'Checked-Out' AND item_name IN ($placeholders)
         LIMIT 1"
    );
    $dupStmt->execute(array_merge([$roomCode], $itemsToCheck));

    if ($existing = $dupStmt->fetch()) {
        $pdo->rollBack();
        http_response_code(409);
        echo json_encode([
            'error' => "Room {$roomCode} already has an active checkout ({$existing['item_name']}). Return it first."
        ]);
        exit;
    }

    $stmt = $pdo->prepare(
        "INSERT INTO equipment_logs (item_name, borrower_name, user_id, room_code, quantity, state)
         VALUES (:item_name, :borrower_name, :user_id, :room_code, :quantity, 'Checked-Out')"
    );
    $stmt->execute([
        ':item_name' => $itemName,
        ':borrower_name' => $borrowerName,
        ':user_id' => $user['id'],
        ':room_code' => $roomCode,
        ':quantity' => $quantity,
    ]);
    $logId = $pdo->lastInsertId();
    $pdo->commit();

    echo json_encode([
        'message' => "{$itemName} (1-to-1) checked out for Room {$roomCode}.",
        'log_id' => $logId,
    ]);
    exit;
}

http_response_code(405);
echo json_encode(['error' => 'Method not allowed']);
