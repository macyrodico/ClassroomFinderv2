<?php
require_once __DIR__ . '/../config/auth.php';
require_once __DIR__ . '/../config/room_logic.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed']);
    exit;
}

$user = require_login();
$nowTs = time();
$today = date('Y-m-d', $nowTs);

$rooms = $pdo->query(
    'SELECT id, room_code, floor_number, category, room_type, capacity FROM rooms ORDER BY sort_order ASC, room_code ASC'
)->fetchAll();

$stmt = $pdo->prepare(
    'SELECT id, room_id, schedule_date, start_time, end_time, title, source_type, status, requested_by
     FROM schedules
     WHERE schedule_date = :today
     ORDER BY start_time ASC'
);
$stmt->execute([':today' => $today]);

$byRoom = [];
foreach ($stmt->fetchAll() as $s) {
    $byRoom[$s['room_id']][] = $s;
}

$out = [];
foreach ($rooms as $room) {
    $todays = $byRoom[$room['id']] ?? [];
    $state = compute_room_state($todays, $nowTs);

    $checkinId = null;
    $slots = [];
    foreach ($todays as $s) {
        if (can_check_in($s, $user, $nowTs)) {
            $checkinId = $checkinId ?? (int) $s['id'];
        }
        if (!schedule_is_released($s, $nowTs)) {
            $slots[] = [
                'start' => substr($s['start_time'], 0, 5),
                'end' => substr($s['end_time'], 0, 5),
                'title' => $s['title'],
                'status' => $s['status'],
            ];
        }
    }

    $room['status'] = $state['status'];
    $room['current_title'] = $state['current']['title'] ?? null;
    $room['current_end'] = $state['current'] ? substr($state['current']['end_time'], 0, 5) : null;
    $room['next_title'] = $state['next']['title'] ?? null;
    $room['next_start'] = $state['next'] ? substr($state['next']['start_time'], 0, 5) : null;
    $room['checkin_schedule_id'] = $checkinId;
    $room['today_slots'] = $slots; // every active booking today, so nothing is hidden
    $out[] = $room;
}

echo json_encode(['rooms' => $out, 'server_time' => date('g:i A', $nowTs)]);
