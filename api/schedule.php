<?php
// Who has booked what on a given date (optionally for one room), so people can see conflicts BEFORE reserving.
require_once __DIR__ . '/../config/auth.php';
require_once __DIR__ . '/../config/room_logic.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed']);
    exit;
}

$user = require_login();
$nowTs = time();

$date = trim($_GET['date'] ?? date('Y-m-d', $nowTs));
$d = DateTime::createFromFormat('Y-m-d', $date);
if (!$d || $d->format('Y-m-d') !== $date) {
    http_response_code(400);
    echo json_encode(['error' => 'Invalid date.']);
    exit;
}

$roomId = (int) ($_GET['room_id'] ?? 0);

$sql = 'SELECT s.id, s.room_id, s.schedule_date, s.start_time, s.end_time, s.title, s.source_type,
               s.purpose, s.status, s.requested_by, u.full_name AS requester, r.room_code, r.room_type
        FROM schedules s
        JOIN rooms r ON r.id = s.room_id
        LEFT JOIN users u ON u.id = s.requested_by
        WHERE s.schedule_date = :d';
$params = [':d' => $date];
if ($roomId > 0) {
    $sql .= ' AND s.room_id = :rid';
    $params[':rid'] = $roomId;
}
$sql .= ' ORDER BY r.sort_order ASC, s.start_time ASC';

$stmt = $pdo->prepare($sql);
$stmt->execute($params);

$canSeeNames = in_array($user['role'], ['faculty', 'admin'], true);
$kinds = ['org_meeting' => 'Org meeting', 'class_use' => 'Class use'];

$bookings = [];
foreach ($stmt->fetchAll() as $s) {
    $bookings[] = [
        'id' => (int) $s['id'],
        'room_code' => $s['room_code'],
        'room_type' => $s['room_type'],
        'start' => substr($s['start_time'], 0, 5),
        'end' => substr($s['end_time'], 0, 5),
        'title' => $s['title'],
        'kind' => $s['source_type'] === 'csv_seed' ? 'Class schedule' : ($kinds[$s['purpose']] ?? 'Reservation'),
        'status' => $s['status'],
        'released' => schedule_is_released($s, $nowTs),
        'reserved_by' => $canSeeNames ? $s['requester'] : null,
    ];
}

echo json_encode([
    'date' => $date,
    'date_label' => $d->format('l, F j, Y'),
    'bookings' => $bookings,
]);
