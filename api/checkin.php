<?php
require_once __DIR__ . '/../config/auth.php';
require_once __DIR__ . '/../config/room_logic.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed']);
    exit;
}

$user = require_login();
$data = request_data();
$scheduleId = (int) ($data['schedule_id'] ?? 0);

if ($scheduleId <= 0) {
    http_response_code(400);
    echo json_encode(['error' => 'Invalid schedule.']);
    exit;
}

$nowTs = time();

$stmt = $pdo->prepare(
    'SELECT id, room_id, schedule_date, start_time, end_time, title, source_type, status, requested_by
     FROM schedules WHERE id = :id AND schedule_date = :today'
);
$stmt->execute([':id' => $scheduleId, ':today' => date('Y-m-d', $nowTs)]);
$schedule = $stmt->fetch();

if (!$schedule) {
    http_response_code(404);
    echo json_encode(['error' => 'No booking found for today.']);
    exit;
}

if (!can_check_in($schedule, $user, $nowTs)) {
    http_response_code(403);
    echo json_encode(['error' => 'You cannot check in to this booking right now. Check-in opens 10 minutes before the start, and a reservation is released 10 minutes after it.']);
    exit;
}

$upd = $pdo->prepare("UPDATE schedules SET status = 'Checked-In' WHERE id = :id AND status IN ('Reserved', 'Scheduled')");
$upd->execute([':id' => $scheduleId]);

echo json_encode(['message' => "Checked in to '{$schedule['title']}'."]);
