<?php
header('Content-Type: application/json; charset=utf-8');

date_default_timezone_set('Asia/Manila'); // otherwise XAMPP uses UTC and 'today' is wrong for 8 hrs/day

$host = 'localhost';
$dbname = 'classroom_finder';
$username = 'root';
$password = ''; // Default XAMPP MySQL password is empty

try {
    $pdo = new PDO(
        "mysql:host={$host};dbname={$dbname};charset=utf8mb4",
        $username,
        $password,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::MYSQL_ATTR_FOUND_ROWS => true, // rowCount() = matched rows, not only changed rows
        ]
    );
} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode(['error' => 'Database connection failed. Is MySQL running and schema.sql imported?']);
    exit;
}

/**
 * Turns a database exception into a message people can act on, and logs the real error
 * (XAMPP: C:\xampp\apache\logs\error.log).
 */
function db_error_message(Throwable $e): string
{
    error_log('[classroom-finder] ' . $e->getMessage());
    if (in_array((string) $e->getCode(), ['42S22', '42S02'], true)) {
        // 42S22 = unknown column, 42S02 = unknown table
        return 'The database is out of date. Re-import the latest schema.sql in phpMyAdmin, then try again.';
    }
    return 'Database error. Please check the PHP/Apache error log for details.';
}

// Anything uncaught still returns readable JSON instead of a blank page
set_exception_handler(function (Throwable $e) {
    http_response_code(500);
    echo json_encode(['error' => $e instanceof PDOException
        ? db_error_message($e)
        : 'Server error. Please check the PHP/Apache error log.']);
});
