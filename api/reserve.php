<?php
require_once __DIR__ . '/../config/auth.php';
require_once __DIR__ . '/../config/room_logic.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed']);
    exit;
}

// Student leaders (org meetings) and class officers (class use). Admin always allowed.
$user = require_role(['student_leader', 'class_officer']);

$roomId = (int) ($_POST['room_id'] ?? 0);
$date = trim($_POST['schedule_date'] ?? '');
$startTime = trim($_POST['start_time'] ?? '');
$endTime = trim($_POST['end_time'] ?? '');
$title = trim($_POST['title'] ?? '');

// The reservation purpose comes from the ROLE, not from something the user can type
if ($user['role'] === 'student_leader') {
    $purpose = 'org_meeting';
} elseif ($user['role'] === 'class_officer') {
    $purpose = 'class_use';
} else { // admin chooses
    $purpose = $_POST['purpose'] ?? '';
    if (!in_array($purpose, ['org_meeting', 'class_use'], true)) {
        http_response_code(400);
        echo json_encode(['error' => 'Please choose a reservation purpose.']);
        exit;
    }
}

// Org meetings need an approval document (admin is exempt). Class use does not.
$docRequired = $user['role'] === 'student_leader';

if ($roomId <= 0 || $date === '' || $startTime === '' || $endTime === '' || $title === '') {
    http_response_code(400);
    echo json_encode(['error' => 'All reservation fields are required.']);
    exit;
}

if (mb_strlen($title) > 150) {
    http_response_code(400);
    echo json_encode(['error' => 'Title must be 150 characters or fewer.']);
    exit;
}

// Strict format checks (string comparison is only safe on zero-padded HH:MM / YYYY-MM-DD)
$d = DateTime::createFromFormat('Y-m-d', $date);
$validDate = $d && $d->format('Y-m-d') === $date;
$validTimes = preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $startTime) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $endTime);
if (!$validDate || !$validTimes) {
    http_response_code(400);
    echo json_encode(['error' => 'Invalid date or time format.']);
    exit;
}

$today = date('Y-m-d');
if ($date < $today) {
    http_response_code(400);
    echo json_encode(['error' => 'Past dates are not allowed for room reservations.']);
    exit;
}

if ($date === $today && $startTime < date('H:i')) {
    http_response_code(400);
    echo json_encode(['error' => 'Start time has already passed today.']);
    exit;
}

if ($startTime >= $endTime) {
    http_response_code(400);
    echo json_encode(['error' => 'End time must be later than start time.']);
    exit;
}

// Approval document: required for student leaders, optional otherwise, always validated if sent
$hasDoc = isset($_FILES['approval_doc']) && $_FILES['approval_doc']['error'] !== UPLOAD_ERR_NO_FILE;
$docExt = null;

if ($docRequired && !$hasDoc) {
    http_response_code(400);
    echo json_encode(['error' => 'Approval document upload (PDF, JPG, or PNG) is required for org meetings.']);
    exit;
}

if ($hasDoc) {
    $err = $_FILES['approval_doc']['error'];
    if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
        http_response_code(400);
        echo json_encode(['error' => 'Approval document is too large (max 5 MB).']);
        exit;
    }
    if ($err !== UPLOAD_ERR_OK) {
        http_response_code(400);
        echo json_encode(['error' => 'Approval document upload failed. Please try again.']);
        exit;
    }

    $maxBytes = 5 * 1024 * 1024; // 5 MB
    if ($_FILES['approval_doc']['size'] > $maxBytes) {
        http_response_code(400);
        echo json_encode(['error' => 'Approval document must be 5 MB or smaller.']);
        exit;
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->file($_FILES['approval_doc']['tmp_name']);
    $allowedDocs = [
        'application/pdf' => 'pdf',
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
    ];

    if (!isset($allowedDocs[$mime])) {
        http_response_code(400);
        echo json_encode(['error' => 'Only PDF, JPG, and PNG approval files are allowed.']);
        exit;
    }
    $docExt = $allowedDocs[$mime];
}

$roomCheck = $pdo->prepare('SELECT id, room_code FROM rooms WHERE id = :id');
$roomCheck->execute([':id' => $roomId]);
$roomRow = $roomCheck->fetch();
if (!$roomRow) {
    http_response_code(404);
    echo json_encode(['error' => 'Selected room does not exist.']);
    exit;
}

// Lock + check + insert in one transaction so two people can't double-book
$pdo->beginTransaction();
$pdo->prepare('SELECT id FROM rooms WHERE id = :id FOR UPDATE')->execute([':id' => $roomId]);

// A reservation nobody checked in to (released after the grace period) no longer blocks the slot
$grace = RESERVATION_GRACE_MINUTES;
$conflictStmt = $pdo->prepare(
    "SELECT id, title, start_time, end_time
     FROM schedules
     WHERE room_id = :room_id
       AND schedule_date = :schedule_date
       AND start_time < :end_time
       AND end_time > :start_time
       AND NOT (source_type = 'reservation' AND status = 'Reserved'
                AND TIMESTAMP(schedule_date, start_time) + INTERVAL {$grace} MINUTE < :now_ts)"
);
$conflictStmt->execute([
    ':room_id' => $roomId,
    ':schedule_date' => $date,
    ':start_time' => $startTime,
    ':end_time' => $endTime,
    ':now_ts' => date('Y-m-d H:i:s'),
]);

if ($conflict = $conflictStmt->fetch()) {
    $pdo->rollBack();
    http_response_code(409);
    echo json_encode([
        'error' => "Room {$roomRow['room_code']} is already booked at that time: '{$conflict['title']}' (" . fmt12($conflict['start_time']) . ' - ' . fmt12($conflict['end_time']) . '). Pick another time or room.'
    ]);
    exit;
}

$docPath = null;
$docFull = null;
if ($hasDoc) {
    $docDir = __DIR__ . '/../uploads/approvals/';
    if (!is_dir($docDir)) {
        mkdir($docDir, 0775, true);
    }
    $docFilename = 'doc_' . time() . '_' . bin2hex(random_bytes(4)) . '.' . $docExt;
    $docFull = $docDir . $docFilename;
    if (!move_uploaded_file($_FILES['approval_doc']['tmp_name'], $docFull)) {
        $pdo->rollBack();
        http_response_code(500);
        echo json_encode(['error' => 'Could not store approval document.']);
        exit;
    }
    $docPath = 'uploads/approvals/' . $docFilename;
}

try {
    $insertRes = $pdo->prepare(
        "INSERT INTO schedules (room_id, schedule_date, start_time, end_time, title, source_type, purpose, approval_doc_path, requested_by, status)
         VALUES (:room_id, :schedule_date, :start_time, :end_time, :title, 'reservation', :purpose, :doc_path, :requested_by, 'Reserved')"
    );
    $insertRes->execute([
        ':room_id' => $roomId,
        ':schedule_date' => $date,
        ':start_time' => $startTime,
        ':end_time' => $endTime,
        ':title' => $title,
        ':purpose' => $purpose,
        ':doc_path' => $docPath,
        ':requested_by' => $user['id'],
    ]);
    $pdo->commit();

    echo json_encode([
        'message' => "Room {$roomRow['room_code']} reserved for " . fmt12($startTime) . ' - ' . fmt12($endTime)
            . ' on ' . $d->format('l, F j, Y') . '. Check in within ' . RESERVATION_GRACE_MINUTES
            . ' minutes of the start time, or the room is released.',
        'date' => $date,
    ]);
} catch (PDOException $e) {
    $pdo->rollBack();
    if ($docFull) { @unlink($docFull); }
    http_response_code(500);
    echo json_encode(['error' => db_error_message($e)]);
}
