<?php
session_start();
include 'config.php';

if (!isset($_SESSION['user_id']) || $_SESSION['role_id'] != 2) {
    header("Location: login_form.php");
    exit();
}

$unit_id = filter_input(INPUT_GET, 'unit_id', FILTER_VALIDATE_INT);
if ($unit_id === false || $unit_id === null || $unit_id < 1) {
    http_response_code(400);
    exit("A valid unit is required.");
}

$lecturer_id = (int) $_SESSION['user_id'];
$unit_stmt = $conn->prepare("SELECT unit_code, unit_name FROM units WHERE unit_id = ? AND user_id = ?");
if (!$unit_stmt) {
    http_response_code(500);
    exit("Could not prepare the unit lookup.");
}
$unit_stmt->bind_param("ii", $unit_id, $lecturer_id);
if (!$unit_stmt->execute()) {
    $unit_stmt->close();
    http_response_code(500);
    exit("Could not load the requested unit.");
}
$unit_result = $unit_stmt->get_result();
$unit = $unit_result->fetch_assoc();
$unit_stmt->close();

if (!$unit) {
    http_response_code(404);
    exit("The unit was not found or is not assigned to your account.");
}

$report_stmt = $conn->prepare(
    "SELECT u.user_id AS student_id, u.full_name, u.email,
            s.session_id, s.start_time, s.end_time,
            al.log_id, al.check_in_time, al.status
     FROM enrollment e
     JOIN users u ON e.user_id = u.user_id AND u.role_id = 1
     LEFT JOIN attendance_sessions s ON s.unit_id = e.unit_id
     LEFT JOIN (
         SELECT session_id, user_id, MIN(log_id) AS log_id
         FROM attendance_logs
         GROUP BY session_id, user_id
     ) attendance ON attendance.session_id = s.session_id AND attendance.user_id = e.user_id
     LEFT JOIN attendance_logs al ON al.log_id = attendance.log_id
     WHERE e.unit_id = ?
     ORDER BY u.full_name ASC, s.start_time ASC"
);
if (!$report_stmt) {
    http_response_code(500);
    exit("Could not prepare the attendance report.");
}
$report_stmt->bind_param("i", $unit_id);
if (!$report_stmt->execute()) {
    $report_stmt->close();
    http_response_code(500);
    exit("Could not generate the attendance report.");
}
$report_result = $report_stmt->get_result();

function safe_csv_value($value)
{
    $value = (string) $value;
    if ($value !== '' && preg_match('/^[\t\r\n ]*[=+\-@]/', $value)) {
        return "'" . $value;
    }
    return $value;
}

$safe_unit_code = preg_replace('/[^A-Za-z0-9_-]/', '-', $unit['unit_code']);
$filename = 'attendance-' . $safe_unit_code . '-' . date('Ymd') . '.csv';
header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Cache-Control: no-store, no-cache, must-revalidate');

$output = fopen('php://output', 'w');
fwrite($output, "\xEF\xBB\xBF");
fputcsv($output, [
    'Unit Code',
    'Unit Name',
    'Student ID',
    'Student Name',
    'Email',
    'Session ID',
    'Session Start',
    'Session End',
    'Attendance Status',
    'Check-in Time'
], ',', '"', '\\');

while ($row = $report_result->fetch_assoc()) {
    if ($row['session_id'] === null) {
        $attendance_status = 'No sessions yet';
    } elseif ($row['log_id'] === null) {
        $attendance_status = 'Absent';
    } else {
        $attendance_status = ucfirst(strtolower($row['status'] ?: 'present'));
    }

    fputcsv($output, [
        safe_csv_value($unit['unit_code']),
        safe_csv_value($unit['unit_name']),
        safe_csv_value($row['student_id']),
        safe_csv_value($row['full_name']),
        safe_csv_value($row['email']),
        safe_csv_value($row['session_id']),
        safe_csv_value($row['start_time']),
        safe_csv_value($row['end_time']),
        safe_csv_value($attendance_status),
        safe_csv_value($row['check_in_time'])
    ], ',', '"', '\\');
}

$report_stmt->close();
fclose($output);
$conn->close();
?>
