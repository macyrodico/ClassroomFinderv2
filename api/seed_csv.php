<?php
require_once __DIR__ . '/../config/auth.php';
require_role(['faculty']); // faculty (and admin) only

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed']);
    exit;
}

if (!isset($_FILES['csv_file']) || $_FILES['csv_file']['error'] !== UPLOAD_ERR_OK) {
    http_response_code(400);
    echo json_encode(['error' => 'Please upload a valid CSV file.']);
    exit;
}

$ext = strtolower(pathinfo($_FILES['csv_file']['name'], PATHINFO_EXTENSION));
if ($ext !== 'csv') {
    http_response_code(400);
    echo json_encode(['error' => 'Only .csv files are accepted.']);
    exit;
}

$handle = fopen($_FILES['csv_file']['tmp_name'], 'r');
if ($handle === false) {
    http_response_code(500);
    echo json_encode(['error' => 'Unable to read uploaded CSV file.']);
    exit;
}

$header = fgetcsv($handle);
if ($header) { $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', $header[0]); } // strip Excel BOM
if (!$header || count($header) < 6) {
    fclose($handle);
    http_response_code(400);
    echo json_encode(['error' => 'CSV must have columns: room_code,schedule_date,start_time,end_time,title,status']);
    exit;
}

$inserted = 0;
$errors = [];
$rowNum = 1;

$roomStmt = $pdo->prepare('SELECT id FROM rooms WHERE room_code = :code');
$insertStmt = $pdo->prepare(
    "INSERT INTO schedules (room_id, schedule_date, start_time, end_time, title, source_type, status)
     VALUES (:room_id, :schedule_date, :start_time, :end_time, :title, 'csv_seed', :status)"
);
$dupCheck = $pdo->prepare(
    'SELECT id FROM schedules WHERE room_id = :r AND schedule_date = :d AND start_time < :e AND end_time > :s LIMIT 1'
);

$pdo->beginTransaction();

try {
    while (($row = fgetcsv($handle)) !== false) {
        $rowNum++;
        if ($row === [null]) { continue; } // blank line
        if (count($row) < 6) {
            $errors[] = "Row {$rowNum}: Incomplete columns.";
            continue;
        }

        [$roomCode, $date, $startTime, $endTime, $title, $status] = array_map('trim', $row);

        $roomStmt->execute([':code' => $roomCode]);
        $room = $roomStmt->fetch();

        if (!$room) {
            $errors[] = "Row {$rowNum}: Room '{$roomCode}' not found.";
            continue;
        }

        // Normalize dates/times (Excel often writes 7:30 or 7:30 AM, which breaks string comparison)
        $dObj = DateTime::createFromFormat('Y-m-d', $date);
        $sTs = strtotime($startTime);
        $eTs = strtotime($endTime);
        if (!$dObj || $dObj->format('Y-m-d') !== $date || $sTs === false || $eTs === false) {
            $errors[] = "Row {$rowNum}: Invalid date or time.";
            continue;
        }
        $startTime = date('H:i:s', $sTs);
        $endTime = date('H:i:s', $eTs);

        if ($startTime >= $endTime) {
            $errors[] = "Row {$rowNum}: Start time must be earlier than end time.";
            continue;
        }

        $validStatuses = ['Scheduled', 'Reserved', 'Checked-In'];
        $cleanStatus = in_array($status, $validStatuses, true) ? $status : 'Scheduled';

        $dupCheck->execute([':r' => $room['id'], ':d' => $date, ':s' => $startTime, ':e' => $endTime]);
        if ($dupCheck->fetch()) {
            $errors[] = "Row {$rowNum}: Overlaps an existing schedule, skipped.";
            continue;
        }

        $insertStmt->execute([
            ':room_id' => $room['id'],
            ':schedule_date' => $date,
            ':start_time' => $startTime,
            ':end_time' => $endTime,
            ':title' => $title,
            ':status' => $cleanStatus,
        ]);


        $inserted++;
    }

    fclose($handle);
    $pdo->commit();

    echo json_encode([
        'message' => "CSV seeding complete. {$inserted} schedule(s) imported.",
        'warnings' => $errors,
    ]);
} catch (Exception $e) {
    fclose($handle);
    $pdo->rollBack();
    http_response_code(500);
    echo json_encode(['error' => 'CSV import failed: ' . $e->getMessage()]);
}