<?php
session_start();
include 'config.php';

if (!isset($_SESSION['user_id']) || $_SESSION['role_id'] != 3) {
    header("Location: login_form.php");
    die();
}

if (isset($_GET['search'])) {
    header('Content-Type: application/json; charset=utf-8');

    $search_type = $_GET['search'];
    if (!in_array($search_type, ['students', 'units', 'geofences'], true)) {
        http_response_code(400);
        echo json_encode(['error' => 'Invalid search type.']);
        exit();
    }

    $search_term = trim((string) ($_GET['q'] ?? ''));
    $character_count = preg_match_all('/./us', $search_term);
    if ($character_count === false) {
        http_response_code(400);
        echo json_encode(['error' => 'Invalid search text.']);
        exit();
    }
    if ($character_count < 3) {
        echo json_encode([]);
        exit();
    }

    $search_pattern = '%' . $search_term . '%';
    if ($search_type === 'students') {
        $search_sql = "SELECT user_id AS id,
                       CONCAT(full_name, ' (', email, ') - ID: ', user_id) AS label
                       FROM users
                       WHERE role_id = 1
                         AND (full_name LIKE ? OR email LIKE ? OR CAST(user_id AS CHAR) LIKE ?)
                       ORDER BY full_name ASC
                       LIMIT 20";
    } elseif ($search_type === 'units') {
        $search_sql = "SELECT unit_id AS id, CONCAT(unit_code, ' - ', unit_name) AS label
                       FROM units
                       WHERE unit_code LIKE ? OR unit_name LIKE ? OR CAST(unit_id AS CHAR) LIKE ?
                       ORDER BY unit_name ASC
                       LIMIT 20";
    } else {
        $search_sql = "SELECT geofence_id AS id, name AS label
                       FROM geofences
                       WHERE name LIKE ?
                       ORDER BY name ASC
                       LIMIT 20";
    }

    $search_stmt = $conn->prepare($search_sql);
    if (!$search_stmt) {
        http_response_code(500);
        echo json_encode(['error' => 'Could not prepare database search.']);
        exit();
    }

    if ($search_type === 'geofences') {
        $search_stmt->bind_param('s', $search_pattern);
    } else {
        $search_stmt->bind_param('sss', $search_pattern, $search_pattern, $search_pattern);
    }

    if (!$search_stmt->execute()) {
        $search_stmt->close();
        http_response_code(500);
        echo json_encode(['error' => 'Database search failed.']);
        exit();
    }

    $search_result = $search_stmt->get_result();
    $search_matches = [];
    while ($search_match = $search_result->fetch_assoc()) {
        $search_matches[] = $search_match;
    }
    $search_stmt->close();
    echo json_encode($search_matches, JSON_UNESCAPED_UNICODE);
    exit();
}

$message = isset($_SESSION['message']) ? $_SESSION['message'] : '';
$message_type = isset($_SESSION['message_type']) ? $_SESSION['message_type'] : '';

unset($_SESSION['message']);
unset($_SESSION['message_type']);

$dashboard_view = isset($_GET['view']) && in_array($_GET['view'], ['enrollments', 'users', 'geofences', 'lecturers'], true)
    ? $_GET['view']
    : 'home';

$id = $_SESSION['user_id'];
$stmt = $conn->prepare("SELECT full_name, email FROM users WHERE user_id = ?");
$stmt->bind_param("i", $id);
$stmt->execute();
$result = $stmt->get_result();

if ($result-> num_rows > 0) {
  $user = $result->fetch_assoc();
} else {
  session_destroy();
  header("Location: login_form.php");
  die();
}

$first_name = explode(" ", $user['full_name'])[0];

if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['create_geofence'])) {
    $name = $_POST['name'];
    $latitude = $_POST['latitude'];
    $longitude = $_POST['longitude'];
    $radius = $_POST['radius'];
    $unit_id = $_POST['unit_id'];
    
    $stmt = $conn->prepare("INSERT INTO geofences (name, latitude, longitude, radius, unit_id) VALUES (?, ?, ?, ?, ?)");
    $stmt->bind_param("sddii", $name, $latitude, $longitude, $radius, $unit_id);
    $stmt->execute();
    $_SESSION['message'] = "Geofence created successfully!";
    $_SESSION['message_type'] = "success";

    header("Location: admin_dashboard.php");
    exit();
}

if (isset($_GET['delete_id'])) {
    $delete_id = $_GET['delete_id'];
    
    $check = $conn->prepare("SELECT geofence_id FROM geofences WHERE geofence_id = ?");
    $check->bind_param("i", $delete_id);
    $check->execute();
    $result = $check->get_result();
    
    if ($result->num_rows > 0) {
        
        $delete = $conn->prepare("DELETE FROM geofences WHERE geofence_id = ?");
        $delete->bind_param("i", $delete_id);
        if ($delete->execute()) {
            $_SESSION['message'] = "Geofence deleted successfully!";
            $_SESSION['message_type'] = "success";
        } else {
            $_SESSION['message'] = "Error deleting geofence: " . $delete->error;
            $_SESSION['message_type'] = "error";
        }
        $delete->close();
    } else {
        $_SESSION['message'] = "Geofence not found!";
        $_SESSION['message_type'] = "error";
    }
    $check->close();
    
    header("Location: admin_dashboard.php");
    exit();
}

if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['update_geofence'])) {
    $geofence_id = $_POST['geofence_id'];
    $name = $_POST['name'];
    $latitude = $_POST['latitude'];
    $longitude = $_POST['longitude'];
    $radius = $_POST['radius'];
    $unit_id = $_POST['unit_id'];
    
    $stmt = $conn->prepare("UPDATE geofences SET name = ?, latitude = ?, longitude = ?, radius = ?, unit_id = ? WHERE geofence_id = ?");
    $stmt->bind_param("sddiii", $name, $latitude, $longitude, $radius, $unit_id, $geofence_id);
    
    if ($stmt->execute()) {
        $_SESSION['message'] = "Geofence updated successfully!";
        $_SESSION['message_type'] = "success";
    } else {
        $_SESSION['message'] = "Error updating geofence: " . $stmt->error;
        $_SESSION['message_type'] = "error";
    }
    $stmt->close();
    
    header("Location: admin_dashboard.php");
    exit();
}

if (isset($_GET['delete_user'])) {
    $delete_user_id = $_GET['delete_user'];
    
    if ($delete_user_id == $_SESSION['user_id']) {
        $_SESSION['message'] = "You cannot delete yourself!";
        $_SESSION['message_type'] = "error";
    } else {
        $check = $conn->prepare("SELECT user_id FROM users WHERE user_id = ?");
        $check->bind_param("i", $delete_user_id);
        $check->execute();
        $check_result = $check->get_result();
        
        if ($check_result->num_rows > 0) {
            $delete = $conn->prepare("DELETE FROM users WHERE user_id = ?");
            $delete->bind_param("i", $delete_user_id);
            if ($delete->execute()) {
                $_SESSION['message'] = "User deleted successfully!";
                $_SESSION['message_type'] = "success";
            } else {
                $_SESSION['message'] = "Error deleting user: " . $delete->error;
                $_SESSION['message_type'] = "error";
            }
            $delete->close();
        } else {
            $_SESSION['message'] = "User not found!";
            $_SESSION['message_type'] = "error";
        }
        $check->close();
    }
    
    header("Location: admin_dashboard.php");
    exit();
}

if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['update_user_role'])) {
    $user_id = $_POST['user_id'];
    $role_id = $_POST['role_id'];

    if ($user_id && $role_id) {
        $stmt = $conn->prepare("UPDATE users SET role_id = ? WHERE user_id = ?");
        $stmt->bind_param("ii", $role_id, $user_id);
        if ($stmt->execute()) {
            $_SESSION['message'] = "User role updated successfully!";
            $_SESSION['message_type'] = "success";
        } else {
            $_SESSION['message'] = "Error updating user role: " . $stmt->error;
            $_SESSION['message_type'] = "error";
        }
        $stmt->close();
    } else {
        $_SESSION['message'] = "Please select both a user and a role.";
        $_SESSION['message_type'] = "error";
    }

    header("Location: admin_dashboard.php");
    exit();
}

if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['assign_lecturer'])) {
    $lecturer_id = filter_var($_POST['lecturer_id'] ?? null, FILTER_VALIDATE_INT);
    $unit_id = filter_var($_POST['unit_id'] ?? null, FILTER_VALIDATE_INT);

    if (!$lecturer_id || !$unit_id) {
        $_SESSION['message'] = "Please select both a lecturer and a unit.";
        $_SESSION['message_type'] = "error";
    } else {
        $lecturer_check = $conn->prepare("SELECT user_id FROM users WHERE user_id = ? AND role_id = 2");
        $lecturer_check->bind_param("i", $lecturer_id);
        $lecturer_check->execute();
        $is_lecturer = $lecturer_check->get_result()->num_rows > 0;
        $lecturer_check->close();

        $unit_check = $conn->prepare("SELECT unit_id FROM units WHERE unit_id = ?");
        $unit_check->bind_param("i", $unit_id);
        $unit_check->execute();
        $unit_exists = $unit_check->get_result()->num_rows > 0;
        $unit_check->close();

        if (!$is_lecturer) {
            $_SESSION['message'] = "Only users with the lecturer role can be assigned to a unit.";
            $_SESSION['message_type'] = "error";
        } elseif (!$unit_exists) {
            $_SESSION['message'] = "The selected unit could not be found.";
            $_SESSION['message_type'] = "error";
        } else {
            $assign = $conn->prepare("UPDATE units SET user_id = ? WHERE unit_id = ?");
            $assign->bind_param("ii", $lecturer_id, $unit_id);
            if ($assign->execute()) {
                $_SESSION['message'] = "Lecturer assigned to the unit successfully. Existing geofences were preserved.";
                $_SESSION['message_type'] = "success";
            } else {
                $_SESSION['message'] = "Error assigning lecturer: " . $assign->error;
                $_SESSION['message_type'] = "error";
            }
            $assign->close();
        }
    }

    header("Location: admin_dashboard.php?view=lecturers");
    exit();
}

if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['remove_lecturer'])) {
    $unit_id = filter_var($_POST['unit_id'] ?? null, FILTER_VALIDATE_INT);

    if (!$unit_id) {
        $_SESSION['message'] = "Please select a valid unit.";
        $_SESSION['message_type'] = "error";
    } else {
        $remove_lecturer = $conn->prepare("UPDATE units SET user_id = NULL WHERE unit_id = ? AND user_id IS NOT NULL");
        $remove_lecturer->bind_param("i", $unit_id);
        if ($remove_lecturer->execute() && $remove_lecturer->affected_rows > 0) {
            $_SESSION['message'] = "Lecturer removed from the unit. Existing geofences were preserved.";
            $_SESSION['message_type'] = "success";
        } elseif ($remove_lecturer->error) {
            $_SESSION['message'] = "Error removing lecturer: " . $remove_lecturer->error;
            $_SESSION['message_type'] = "error";
        } else {
            $_SESSION['message'] = "No lecturer is currently assigned to that unit.";
            $_SESSION['message_type'] = "error";
        }
        $remove_lecturer->close();
    }

    header("Location: admin_dashboard.php?view=lecturers");
    exit();
}

if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['enroll_student'])) {
    $user_id = $_POST['user_id'];
    $unit_id = $_POST['unit_id'];
    
    $check = $conn->prepare("SELECT * FROM enrollment WHERE user_id = ? AND unit_id = ?");
    $check->bind_param("ii", $user_id, $unit_id);
    $check->execute();
    $check_result = $check->get_result();
    
    if ($check_result->num_rows > 0) {
        $_SESSION['message'] = "Student is already enrolled in this unit!";
        $_SESSION['message_type'] = "error";
    } else {
        $stmt = $conn->prepare("INSERT INTO enrollment (user_id, unit_id) VALUES (?, ?)");
        $stmt->bind_param("ii", $user_id, $unit_id);
        if ($stmt->execute()) {
            $_SESSION['message'] = "Student enrolled successfully!";
            $_SESSION['message_type'] = "success";
        } else {
            $_SESSION['message'] = "Error enrolling student: " . $stmt->error;
            $_SESSION['message_type'] = "error";
        }
        $stmt->close();
    }
    $check->close();
    
    header("Location: admin_dashboard.php");
    exit();
}

if (isset($_GET['remove_enrollment'])) {
    $user_id = $_GET['user_id'];
    $unit_id = $_GET['unit_id'];
    
    $stmt = $conn->prepare("DELETE FROM enrollment WHERE user_id = ? AND unit_id = ?");
    $stmt->bind_param("ii", $user_id, $unit_id);
    if ($stmt->execute()) {
        $_SESSION['message'] = "Student removed from unit successfully!";
        $_SESSION['message_type'] = "success";
    } else {
        $_SESSION['message'] = "Error removing student: " . $stmt->error;
        $_SESSION['message_type'] = "error";
    }
    $stmt->close();
    
    header("Location: admin_dashboard.php");
    exit();
}

$geofences = $conn->query("SELECT g.*, u.unit_name FROM geofences g LEFT JOIN units u ON g.unit_id = u.unit_id");

$roles = $conn->query("SELECT role_id, role_name FROM roles ORDER BY role_id ASC");
$units = $conn->query("SELECT unit_id, unit_name, unit_code FROM units ORDER BY unit_name ASC");
$lecturers = $conn->query("SELECT user_id, full_name, email FROM users WHERE role_id = 2 ORDER BY full_name ASC");
$unit_assignments = $conn->query("SELECT un.unit_id, un.unit_name, un.unit_code,
                                  u.user_id AS lecturer_id, u.full_name AS lecturer_name, u.email AS lecturer_email
                                  FROM units un
                                  LEFT JOIN users u ON un.user_id = u.user_id
                                  ORDER BY un.unit_code ASC, un.unit_name ASC");
$all_users = $conn->query("SELECT u.user_id, u.full_name, u.email, u.role_id, r.role_name FROM users u JOIN roles r ON u.role_id = r.role_id ORDER BY u.full_name ASC");
$enrollments_query = "SELECT e.enrollment_id, e.user_id, e.unit_id, e.enrolled_at,
                      u.full_name as student_name, u.email as student_email,
                      un.unit_name, un.unit_code
                      FROM enrollment e
                      JOIN users u ON e.user_id = u.user_id
                      JOIN units un ON e.unit_id = un.unit_id
                      ORDER BY e.enrolled_at DESC, u.full_name ASC";
$enrollments = $conn->query($enrollments_query);

$total_students = $conn->query("SELECT COUNT(*) as count FROM users WHERE role_id = 1")->fetch_assoc()['count'];
$total_units = $conn->query("SELECT COUNT(*) as count FROM units")->fetch_assoc()['count'];
$total_enrollments = $conn->query("SELECT COUNT(*) as count FROM enrollment")->fetch_assoc()['count'];

$edit_geofence = null;
if (isset($_GET['edit_id'])) {
    $edit_id = $_GET['edit_id'];
    $edit_query = $conn->prepare("SELECT * FROM geofences WHERE geofence_id = ?");
    $edit_query->bind_param("i", $edit_id);
    $edit_query->execute();
    $edit_result = $edit_query->get_result();
    $edit_geofence = $edit_result->fetch_assoc();
    $edit_query->close();
}

$edit_user = null;
if (isset($_GET['edit_user_id'])) {
    $edit_user_id = $_GET['edit_user_id'];
    $edit_user_query = $conn->prepare("SELECT u.user_id, u.full_name, u.email, u.role_id FROM users u WHERE u.user_id = ?");
    $edit_user_query->bind_param("i", $edit_user_id);
    $edit_user_query->execute();
    $edit_user_result = $edit_user_query->get_result();
    $edit_user = $edit_user_result->fetch_assoc();
    $edit_user_query->close();
}
?>
<!DOCTYPE html>
<html>
<head>
    <title>Admin Dashboard - GeoQR</title>
    <style>
        
        * { margin: 0; padding: 0; box-sizing: border-box; }
        
        body { 
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; 
            background: #f0f2f5; 
            padding: 20px; 
        }
        
        .container { 
            max-width: 1200px; 
            margin: 0 auto; 
        }
        
        .header { 
            background: linear-gradient(135deg, #1A2A4A 0%, #2C3E6A 100%);
            color: #FFFFFF; 
            padding: 25px 30px; 
            border-radius: 12px; 
            margin-bottom: 25px; 
            display: flex; 
            justify-content: space-between; 
            align-items: center; 
            flex-wrap: wrap;
            box-shadow: 0 4px 15px rgba(26, 42, 74, 0.3);
            border-bottom: 4px solid #C9A84C;
        }
        
        .header-left { 
            display: flex; 
            align-items: center; 
            gap: 15px; 
        }
        
        .header-logo {
            display: flex;
            align-items: center;
            gap: 12px;
        }
        
        .header-logo .logo-text {
            font-size: 14px;
            opacity: 0.7;
            letter-spacing: 2px;
        }
        
        .header h1 { 
            font-size: 24px; 
            font-weight: 300; 
        }
        
        .header h1 span { 
            font-weight: 600; 
            color: #C9A84C;
        }
        
        .header .email { 
            font-size: 13px; 
            opacity: 0.8; 
            margin-top: 3px; 
        }
        
        .header .logout-btn { 
            background: #C9A84C; 
            color: #1A2A4A; 
            padding: 10px 25px; 
            border-radius: 6px; 
            text-decoration: none; 
            font-weight: 600;
            transition: all 0.3s ease;
            border: 2px solid #C9A84C;
        }
        
        .header .logout-btn:hover { 
            background: transparent; 
            color: #C9A84C;
            border-color: #C9A84C;
        }
        
        .message { 
            padding: 14px 20px; 
            border-radius: 8px; 
            margin-bottom: 20px; 
            font-weight: 500;
        }
        
        .message.success { 
            background: #d4edda; 
            color: #155724; 
            border-left: 4px solid #28a745;
        }
        
        .message.error { 
            background: #f8d7da; 
            color: #721c24; 
            border-left: 4px solid #dc3545;
        }
        
        .stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(150px, 1fr));
            gap: 15px;
            margin-bottom: 25px;
        }
        
        .stat-card {
            background: #FFFFFF;
            padding: 20px;
            border-radius: 10px;
            text-align: center;
            box-shadow: 0 2px 8px rgba(0,0,0,0.08);
            border-top: 4px solid #C9A84C;
            transition: transform 0.2s;
        }
        
        .stat-card:hover {
            transform: translateY(-3px);
        }
        
        .stat-card .number {
            font-size: 28px;
            font-weight: 700;
            color: #1A2A4A;
        }
        
        .stat-card .label {
            color: #7f8c8d;
            font-size: 13px;
            margin-top: 5px;
        }
        
        .home-grid {
            display: grid; 
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 25px; 
        }
        
        @media (max-width: 992px) { 
            .home-grid {
                grid-template-columns: 1fr 1fr; 
            } 
        }
        
        @media (max-width: 768px) { 
            .home-grid {
                grid-template-columns: 1fr; 
            } 
        }
        
        .card { 
            background: #FFFFFF; 
            padding: 25px; 
            border-radius: 12px; 
            box-shadow: 0 2px 12px rgba(0,0,0,0.08); 
            border-top: 4px solid #C9A84C;
            transition: transform 0.2s ease, box-shadow 0.2s ease;
            margin-bottom: 25px;
        }
        
        .card:hover {
            transform: translateY(-2px);
            box-shadow: 0 6px 20px rgba(0,0,0,0.12);
        }
        
        .card h2 { 
            color: #1A2A4A; 
            font-size: 20px; 
            margin-bottom: 20px; 
            padding-bottom: 12px; 
            border-bottom: 2px solid #f0f2f5;
            display: flex;
            align-items: center;
            gap: 10px;
        }
        
        .card h2 .badge {
            background: #C9A84C;
            color: #1A2A4A;
            font-size: 12px;
            padding: 2px 12px;
            border-radius: 20px;
            font-weight: 600;
        }
        
        input, select { 
            width: 100%; 
            padding: 12px 15px; 
            margin-bottom: 12px; 
            border: 2px solid #e0e0e0; 
            border-radius: 6px; 
            box-sizing: border-box; 
            font-size: 14px;
            transition: border-color 0.3s ease;
            background: #fafafa;
        }
        
        input:focus, select:focus { 
            border-color: #C9A84C; 
            outline: none;
            background: #FFFFFF;
            box-shadow: 0 0 0 3px rgba(201, 168, 76, 0.15);
        }
        
        .btn { 
            background: #1A2A4A; 
            color: #FFFFFF; 
            padding: 12px 20px; 
            border: none; 
            border-radius: 6px; 
            cursor: pointer; 
            width: 100%; 
            font-size: 16px;
            font-weight: 600;
            transition: all 0.3s ease;
            letter-spacing: 0.5px;
        }
        
        .btn:hover { 
            background: #C9A84C; 
            color: #1A2A4A;
            transform: translateY(-2px);
            box-shadow: 0 4px 12px rgba(201, 168, 76, 0.4);
        }
        
        .btn-success {
            background: #C9A84C;
            color: #1A2A4A;
        }
        
        .btn-success:hover {
            background: #1A2A4A;
            color: #FFFFFF;
            box-shadow: 0 4px 12px rgba(26, 42, 74, 0.4);
        }
        
        .btn-danger {
            background: #dc3545;
            color: #FFFFFF;
        }
        
        .btn-danger:hover {
            background: #c82333;
            color: #FFFFFF;
        }
        
        .btn-sm {
            padding: 6px 14px;
            font-size: 13px;
            width: auto;
        }
        
        table { 
            width: 100%; 
            border-collapse: collapse; 
            font-size: 14px;
        }
        
        th, td { 
            padding: 12px 10px; 
            text-align: left; 
            border-bottom: 1px solid #ecf0f1; 
        }
        
        th { 
            background: #f8f9fa; 
            font-weight: 600; 
            color: #1A2A4A;
            border-bottom: 2px solid #C9A84C;
        }
        
        tr:hover { 
            background: #f8f9fa; 
        }
        
        .delete-link { 
            color: #dc3545; 
            text-decoration: none; 
            font-weight: 500;
            padding: 4px 12px;
            border-radius: 4px;
            transition: all 0.3s ease;
            background: #f8d7da;
            display: inline-block;
            font-size: 13px;
        }
        
        .delete-link:hover { 
            background: #dc3545; 
            color: #FFFFFF;
            text-decoration: none;
        }
        
        .edit-link {
            color: #1A2A4A;
            text-decoration: none;
            font-weight: 500;
            padding: 4px 12px;
            border-radius: 4px;
            transition: all 0.3s ease;
            background: #e8f4fd;
            display: inline-block;
            font-size: 13px;
        }
        
        .edit-link:hover {
            background: #C9A84C;
            color: #FFFFFF;
            text-decoration: none;
        }
        
        .remove-link {
            color: #dc3545;
            text-decoration: none;
            font-weight: 500;
            padding: 4px 12px;
            border-radius: 4px;
            transition: all 0.3s ease;
            background: #f8d7da;
            display: inline-block;
            font-size: 12px;
        }

        button.remove-link {
            border: 0;
            cursor: pointer;
            font: inherit;
            font-size: 12px;
        }
        
        .remove-link:hover {
            background: #dc3545;
            color: #FFFFFF;
            text-decoration: none;
        }
        
        .no-data { 
            color: #95a5a6; 
            text-align: center; 
            padding: 30px; 
            font-style: italic;
        }
        
        .count-badge {
            background: #1A2A4A;
            color: #FFFFFF;
            padding: 2px 10px;
            border-radius: 20px;
            font-size: 12px;
            font-weight: 600;
        }
        
        .count-badge.gold {
            background: #C9A84C;
            color: #1A2A4A;
        }
        
        .two-col {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 25px;
        }
        
        @media (max-width: 768px) {
            .two-col {
                grid-template-columns: 1fr;
            }
        }
        
        .footer {
            margin-top: 30px;
            text-align: center;
            padding: 20px;
            color: #95a5a6;
            font-size: 13px;
            border-top: 1px solid #ecf0f1;
        }
        
        .footer .brand {
            color: #1A2A4A;
            font-weight: 600;
        }
        
        .footer .gold {
            color: #C9A84C;
        }

        @media (max-width: 768px) {
            .header {
                flex-direction: column;
                text-align: center;
                gap: 15px;
            }
            .header-left {
                flex-direction: column;
                text-align: center;
            }
            .header h1 { font-size: 20px; }
        }
        
        .student-id {
            font-size: 11px;
            color: #95a5a6;
            display: block;
        }
        
        .student-name {
            font-weight: 600;
            color: #1A2A4A;
        }
        
        .unit-code {
            font-weight: 600;
            color: #1A2A4A;
        }
        
        .unit-name-small {
            font-size: 11px;
            color: #95a5a6;
            display: block;
        }
        
        .edit-form {
            background: #f8f9fa;
            padding: 20px;
            border-radius: 8px;
            margin-bottom: 20px;
            border-left: 4px solid #C9A84C;
        }
        
        .edit-form h3 {
            color: #1A2A4A;
            margin-bottom: 15px;
            font-size: 16px;
        }
        
        .edit-form .form-row {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 15px;
        }
        
        @media (max-width: 768px) {
            .edit-form .form-row {
                grid-template-columns: 1fr;
            }
        }
        
        .edit-form .btn-cancel {
            background: #95a5a6;
            color: #FFFFFF;
            padding: 12px 20px;
            border: none;
            border-radius: 6px;
            cursor: pointer;
            font-size: 16px;
            font-weight: 600;
            transition: all 0.3s ease;
            text-decoration: none;
            display: inline-block;
            text-align: center;
        }
        
        .edit-form .btn-cancel:hover {
            background: #7f8c8d;
        }
        
        .edit-form .btn-update {
            background: #C9A84C;
            color: #1A2A4A;
            padding: 12px 20px;
            border: none;
            border-radius: 6px;
            cursor: pointer;
            font-size: 16px;
            font-weight: 600;
            transition: all 0.3s ease;
            width: 100%;
        }
        
        .edit-form .btn-update:hover {
            background: #1A2A4A;
            color: #C9A84C;
        }

        .role-badge {
            padding: 4px 12px;
            border-radius: 20px;
            font-size: 12px;
            font-weight: 600;
            display: inline-block;
            background: #e8f4fd;
            color: #1A2A4A;
        }

        .role-badge.admin {
            background: #e74c3c;
            color: #ffffff;
        }

        .role-badge.lecturer {
            background: #f39c12;
            color: #ffffff;
        }

        .role-badge.student {
            background: #27ae60;
            color: #ffffff;
        }

        .dashboard-nav {
            display: flex;
            flex-wrap: wrap;
            gap: 10px;
            margin: 0 0 25px;
        }

        .dashboard-nav a {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            padding: 10px 16px;
            border: 1px solid #dfe4eb;
            border-radius: 8px;
            background: #ffffff;
            color: #1A2A4A;
            font-weight: 600;
            text-decoration: none;
            transition: border-color 0.2s ease, background 0.2s ease;
        }

        .dashboard-nav a:hover,
        .dashboard-nav a.active {
            border-color: #C9A84C;
            background: #fffaf0;
        }

        .table-tools {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            margin: -4px 0 16px;
        }

        .table-tools label {
            color: #64748b;
            font-size: 13px;
            font-weight: 500;
        }

        .table-search {
            width: min(100%, 360px);
            margin: 0;
        }

        .search-controls {
            display: flex;
            align-items: center;
            gap: 8px;
            width: min(100%, 500px);
        }

        .enrollment-filters {
            display: flex;
            align-items: center;
            gap: 8px;
            width: min(100%, 900px);
        }

        .enrollment-filters .search-controls {
            flex: 1;
            width: auto;
        }

        .user-filters {
            display: flex;
            align-items: center;
            gap: 8px;
            width: min(100%, 720px);
        }

        .user-filters .search-controls {
            flex: 1;
            width: auto;
        }

        .search-mode {
            width: auto;
            min-width: 175px;
            margin: 0;
        }

        .user-role-filter {
            flex: 0 0 170px;
            margin: 0;
        }

        .enrollment-unit-filter {
            flex: 0 0 200px;
            margin: 0;
        }

        .refresh-button {
            flex: 0 0 auto;
            padding: 10px 14px;
            border: 1px solid #dfe4eb;
            border-radius: 6px;
            background: #ffffff;
            color: #1A2A4A;
            font-weight: 600;
            cursor: pointer;
        }

        .refresh-button:hover {
            border-color: #C9A84C;
            background: #fffaf0;
        }

        .sort-button {
            padding: 0;
            border: 0;
            background: transparent;
            color: inherit;
            font: inherit;
            font-weight: 600;
            cursor: pointer;
        }

        .sort-button:hover {
            color: #94751f;
        }

        .sort-indicator {
            margin-left: 4px;
            color: #7f8c8d;
            font-size: 11px;
        }

        .pagination-controls {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            margin-top: 16px;
            padding-top: 14px;
            border-top: 1px solid #ecf0f1;
        }

        .pagination-controls[hidden] {
            display: none;
        }

        .pagination-controls button {
            padding: 8px 14px;
            border: 1px solid #dfe4eb;
            border-radius: 6px;
            background: #ffffff;
            color: #1A2A4A;
            font-weight: 600;
            cursor: pointer;
        }

        .pagination-controls button:disabled {
            opacity: 0.45;
            cursor: not-allowed;
        }

        .pagination-status {
            color: #64748b;
            font-size: 13px;
        }

        .table-wrap {
            overflow-x: auto;
        }

        .search-empty {
            padding: 20px;
            color: #64748b;
            text-align: center;
        }

        .field-label {
            display: block;
            margin: 0 0 6px;
            color: #64748b;
            font-size: 13px;
            font-weight: 500;
        }

        .searchable-combobox {
            position: relative;
            margin-bottom: 12px;
        }

        .searchable-combobox > input {
            margin-bottom: 0;
        }

        .combo-options,
        .combo-empty {
            position: absolute;
            z-index: 20;
            top: calc(100% + 4px);
            right: 0;
            left: 0;
            max-height: 220px;
            overflow-y: auto;
            border: 1px solid #dfe4eb;
            border-radius: 8px;
            background: #ffffff;
            box-shadow: 0 8px 20px rgba(26, 42, 74, 0.14);
        }

        .combo-option {
            display: block;
            width: 100%;
            padding: 10px 12px;
            border: 0;
            border-radius: 0;
            background: #ffffff;
            color: #1A2A4A;
            text-align: left;
            cursor: pointer;
        }

        .combo-option:hover,
        .combo-option.active {
            background: #fff7df;
        }

        .combo-empty {
            padding: 10px 12px;
            color: #64748b;
            font-size: 13px;
        }

        @media (max-width: 600px) {
            body { padding: 12px; }
            .card { padding: 18px; }
            .table-tools {
                align-items: stretch;
                flex-direction: column;
            }
            .enrollment-filters {
                align-items: stretch;
                flex-direction: column;
                width: 100%;
            }
            .user-filters {
                align-items: stretch;
                flex-direction: column;
                width: 100%;
            }
            .search-controls {
                align-items: stretch;
                flex-direction: column;
                width: 100%;
            }
            .enrollment-unit-filter {
                flex-basis: auto;
            }
            .user-role-filter {
                flex-basis: auto;
            }
            .refresh-button {
                align-self: flex-start;
            }
            .search-mode,
            .table-search { width: 100%; }
        }
    </style>
</head>
<body>
<div class="container">
    
    <div class="header">
        <div class="header-left">
            <div class="header-logo">
                <div>
                    <span class="logo-text">KCA UNIVERSITY</span>
                </div>
            </div>
            <div>
                <h1>Welcome, <span><?php echo htmlspecialchars($first_name); ?></span>!</h1>
                <div class="email"><?php echo htmlspecialchars($user['email']); ?></div>
            </div>
        </div>
        <a href="logout.php" class="logout-btn">Logout</a>
    </div>
    
    <div class="stats-grid">
        <div class="stat-card">
            <div class="number"><?php echo $total_students; ?></div>
            <div class="label">Total Students</div>
        </div>
        <div class="stat-card">
            <div class="number"><?php echo $total_units; ?></div>
            <div class="label">Total Units</div>
        </div>
        <div class="stat-card">
            <div class="number"><?php echo $total_enrollments; ?></div>
            <div class="label">Total Enrollments</div>
        </div>
        <div class="stat-card">
            <div class="number"><?php echo $geofences->num_rows; ?></div>
            <div class="label">Geofences</div>
        </div>
    </div>

    <nav class="dashboard-nav" aria-label="Dashboard sections">
        <a href="admin_dashboard.php" class="<?php echo $dashboard_view === 'home' ? 'active' : ''; ?>">Home</a>
        <a href="admin_dashboard.php?view=enrollments" class="<?php echo $dashboard_view === 'enrollments' ? 'active' : ''; ?>">
            All Enrollments <span class="count-badge gold"><?php echo $total_enrollments; ?></span>
        </a>
        <a href="admin_dashboard.php?view=users" class="<?php echo $dashboard_view === 'users' ? 'active' : ''; ?>">
            Manage Users <span class="count-badge gold"><?php echo $all_users->num_rows; ?></span>
        </a>
        <a href="admin_dashboard.php?view=lecturers" class="<?php echo $dashboard_view === 'lecturers' ? 'active' : ''; ?>">
            Unit Lecturers
        </a>
        <a href="admin_dashboard.php?view=geofences" class="<?php echo $dashboard_view === 'geofences' ? 'active' : ''; ?>">
            Geofences <span class="count-badge gold"><?php echo $geofences->num_rows; ?></span>
        </a>
    </nav>
    
    <?php if ($message): ?>
        <div class="message <?php echo $message_type; ?>">
            <?php echo $message; ?>
        </div>
    <?php endif; ?>
    
    <?php if ($edit_geofence): ?>
        <div class="card">
            <div class="edit-form">
                <h3>Edit Geofence</h3>
                <form method="post">
                    <input type="hidden" name="geofence_id" value="<?php echo $edit_geofence['geofence_id']; ?>">
                    
                    <div class="form-row">
                        <div>
                            <input type="text" name="name" value="<?php echo htmlspecialchars($edit_geofence['name']); ?>" placeholder="Geofence Name" required>
                        </div>
                        <div>
                            <input type="number" step="0.000001" name="latitude" value="<?php echo $edit_geofence['latitude']; ?>" placeholder="Latitude" required>
                        </div>
                    </div>
                    
                    <div class="form-row">
                        <div>
                            <input type="number" step="0.000001" name="longitude" value="<?php echo $edit_geofence['longitude']; ?>" placeholder="Longitude" required>
                        </div>
                        <div>
                            <input type="number" name="radius" value="<?php echo $edit_geofence['radius']; ?>" placeholder="Radius in meters" required>
                        </div>
                    </div>
                    
                    <select name="unit_id" required>
                        <option value="">Select Unit</option>
                        <?php 
                     
                        $units->data_seek(0);
                        while ($unit = $units->fetch_assoc()): 
                            $selected = ($unit['unit_id'] == $edit_geofence['unit_id']) ? 'selected' : '';
                        ?>
                            <option value="<?php echo $unit['unit_id']; ?>" <?php echo $selected; ?>>
                                <?php echo htmlspecialchars($unit['unit_name']); ?>
                            </option>
                        <?php endwhile; ?>
                    </select>
                    
                    <div style="display: flex; gap: 10px; margin-top: 10px;">
                        <button type="submit" name="update_geofence" class="btn-update">Update Geofence</button>
                        <a href="admin_dashboard.php" class="btn-cancel">Cancel</a>
                    </div>
                </form>
            </div>
        </div>
    <?php endif; ?>

    <?php if ($edit_user): ?>
        <div class="card">
            <div class="edit-form">
                <h3>Edit User Role</h3>
                <form method="post">
                    <input type="hidden" name="user_id" value="<?php echo $edit_user['user_id']; ?>">
                    
                    <div class="form-row">
                        <div>
                            <input type="text" name="full_name" value="<?php echo htmlspecialchars($edit_user['full_name']); ?>" placeholder="Full Name" readonly style="background: #f0f2f5; cursor: not-allowed;">
                        </div>
                        <div>
                            <input type="email" name="email" value="<?php echo htmlspecialchars($edit_user['email']); ?>" placeholder="Email" readonly style="background: #f0f2f5; cursor: not-allowed;">
                        </div>
                    </div>
                    
                    <select name="role_id" required>
                        <option value="">Select Role</option>
                        <?php 
                        $roles->data_seek(0);
                        while ($role = $roles->fetch_assoc()): 
                            $selected = ($role['role_id'] == $edit_user['role_id']) ? 'selected' : '';
                        ?>
                            <option value="<?php echo $role['role_id']; ?>" <?php echo $selected; ?>>
                                <?php echo htmlspecialchars($role['role_name']); ?>
                            </option>
                        <?php endwhile; ?>
                    </select>
                    
                    <div style="display: flex; gap: 10px; margin-top: 10px;">
                        <button type="submit" name="update_user_role" class="btn-update">Update User Role</button>
                        <a href="admin_dashboard.php" class="btn-cancel">Cancel</a>
                    </div>
                </form>
            </div>
        </div>
    <?php endif; ?>
    
    <?php if ($dashboard_view === 'users'): ?>
        <div class="card">
            <h2>Manage Users <span class="badge"><?php echo $all_users->num_rows; ?></span></h2>
            <?php if ($all_users->num_rows > 0): ?>
                <div class="table-tools">
                    <label for="users-search">Find a user</label>
                    <div class="user-filters">
                        <select id="users-role-filter" class="search-mode user-role-filter" aria-label="Filter users by role">
                            <option value="">All roles</option>
                            <?php
                            if ($roles->num_rows > 0):
                                $roles->data_seek(0);
                                while ($role = $roles->fetch_assoc()):
                            ?>
                                    <option value="<?php echo (int) $role['role_id']; ?>">
                                        <?php echo htmlspecialchars($role['role_name']); ?>
                                    </option>
                            <?php
                                endwhile;
                            endif;
                            ?>
                        </select>
                        <div class="search-controls">
                            <select class="search-mode" data-search-mode aria-label="Search users by">
                                <option value="all">Name or registration no.</option>
                                <option value="name">Name</option>
                                <option value="registration">Registration no. / ID</option>
                            </select>
                            <input id="users-search" class="table-search" type="search" data-table-search="users-table" placeholder="Enter a name or number">
                        </div>
                    </div>
                </div>
                <div class="table-wrap">
                    <table id="users-table">
                        <thead>
                            <tr>
                                <th>User</th>
                                <th>Email</th>
                                <th>Current Role</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php $all_users->data_seek(0); while ($user_row = $all_users->fetch_assoc()): ?>
                                <tr data-search-row
                                    data-role-id="<?php echo (int) $user_row['role_id']; ?>"
                                    data-search-name="<?php echo htmlspecialchars($user_row['full_name'], ENT_QUOTES, 'UTF-8'); ?>"
                                    data-search-registration="<?php echo htmlspecialchars($user_row['email'] . ' ' . $user_row['user_id'], ENT_QUOTES, 'UTF-8'); ?>">
                                    <td><span class="student-name"><?php echo htmlspecialchars($user_row['full_name']); ?></span></td>
                                    <td><?php echo htmlspecialchars($user_row['email']); ?></td>
                                    <td>
                                        <span class="role-badge <?php echo htmlspecialchars($user_row['role_name']); ?>">
                                            <?php echo htmlspecialchars($user_row['role_name']); ?>
                                        </span>
                                    </td>
                                    <td>
                                        <a href="admin_dashboard.php?edit_user_id=<?php echo $user_row['user_id']; ?>" class="edit-link">Edit Role</a>
                                        <?php if ($user_row['user_id'] != $_SESSION['user_id']): ?>
                                            <a href="admin_dashboard.php?delete_user=<?php echo $user_row['user_id']; ?>"
                                               onclick="return confirm('Are you sure you want to delete user: <?php echo addslashes($user_row['full_name']); ?>? This action cannot be undone!')"
                                               class="delete-link">Delete</a>
                                        <?php else: ?>
                                            <span style="color: #95a5a6; font-size: 12px; padding: 4px 12px; background: #ecf0f1; border-radius: 4px;">Current User</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endwhile; ?>
                        </tbody>
                    </table>
                </div>
                <div class="search-empty" hidden>No users match that search.</div>
            <?php else: ?>
                <div class="no-data">No users found.</div>
            <?php endif; ?>
        </div>
    <?php elseif ($dashboard_view === 'enrollments'): ?>
        <div class="card">
            <h2>All Enrollments <span class="badge"><?php echo $total_enrollments; ?></span></h2>
            <?php if ($enrollments->num_rows > 0): ?>
                <div class="table-tools">
                    <label for="enrollments-search">Find an enrollment</label>
                    <div class="enrollment-filters">
                        <select id="enrollments-unit-filter" class="search-mode enrollment-unit-filter" aria-label="Filter enrollments by unit">
                            <option value="">All units</option>
                            <?php
                            if ($units->num_rows > 0):
                                $units->data_seek(0);
                                while ($unit = $units->fetch_assoc()):
                            ?>
                                    <option value="<?php echo (int) $unit['unit_id']; ?>">
                                        <?php echo htmlspecialchars($unit['unit_code'] . ' - ' . $unit['unit_name']); ?>
                                    </option>
                            <?php
                                endwhile;
                            endif;
                            ?>
                        </select>
                        <div class="search-controls">
                            <select class="search-mode" data-search-mode aria-label="Search enrollments by">
                                <option value="all">Name or registration no.</option>
                                <option value="name">Name</option>
                                <option value="registration">Registration no. / ID</option>
                            </select>
                            <input id="enrollments-search" class="table-search" type="search" data-table-search="enrollments-table" placeholder="Enter a name or number">
                        </div>
                        <button type="button" class="refresh-button" data-refresh-enrollments
                                aria-label="Refresh enrollment list and reset filters">Refresh</button>
                    </div>
                </div>
                <div class="table-wrap">
                    <table id="enrollments-table">
                        <thead>
                            <tr>
                                <th scope="col" aria-sort="none">
                                    <button type="button" class="sort-button" data-sort-key="student">
                                        Student <span class="sort-indicator" data-sort-indicator="student">↕</span>
                                    </button>
                                </th>
                                <th scope="col" aria-sort="none">
                                    <button type="button" class="sort-button" data-sort-key="unit">
                                        Unit <span class="sort-indicator" data-sort-indicator="unit">↕</span>
                                    </button>
                                </th>
                                <th scope="col" aria-sort="none">
                                    <button type="button" class="sort-button" data-sort-key="date">
                                        Enrolled <span class="sort-indicator" data-sort-indicator="date">↕</span>
                                    </button>
                                </th>
                                <th>Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php $enrollments->data_seek(0); while ($enrollment = $enrollments->fetch_assoc()): ?>
                                <tr data-search-row
                                    data-unit-id="<?php echo (int) $enrollment['unit_id']; ?>"
                                    data-search-name="<?php echo htmlspecialchars($enrollment['student_name'], ENT_QUOTES, 'UTF-8'); ?>"
                                    data-search-registration="<?php echo htmlspecialchars($enrollment['student_email'] . ' ' . $enrollment['user_id'], ENT_QUOTES, 'UTF-8'); ?>"
                                    data-sort-student="<?php echo htmlspecialchars($enrollment['student_name'], ENT_QUOTES, 'UTF-8'); ?>"
                                    data-sort-unit="<?php echo htmlspecialchars($enrollment['unit_code'] . ' ' . $enrollment['unit_name'], ENT_QUOTES, 'UTF-8'); ?>"
                                    data-sort-date="<?php echo strtotime($enrollment['enrolled_at']); ?>">
                                    <td>
                                        <span class="student-name"><?php echo htmlspecialchars($enrollment['student_name']); ?></span>
                                        <span class="student-id">ID: <?php echo $enrollment['user_id']; ?> · <?php echo htmlspecialchars($enrollment['student_email']); ?></span>
                                    </td>
                                    <td>
                                        <span class="unit-code"><?php echo htmlspecialchars($enrollment['unit_code']); ?></span>
                                        <span class="unit-name-small"><?php echo htmlspecialchars($enrollment['unit_name']); ?></span>
                                    </td>
                                    <td><?php echo date('M d, Y', strtotime($enrollment['enrolled_at'])); ?></td>
                                    <td>
                                        <a href="admin_dashboard.php?remove_enrollment=1&amp;user_id=<?php echo $enrollment['user_id']; ?>&amp;unit_id=<?php echo $enrollment['unit_id']; ?>"
                                           onclick="return confirm('Are you sure you want to remove <?php echo addslashes($enrollment['student_name']); ?> (ID: <?php echo $enrollment['user_id']; ?>) from <?php echo addslashes($enrollment['unit_name']); ?>?')"
                                           class="remove-link">Remove</a>
                                    </td>
                                </tr>
                            <?php endwhile; ?>
                        </tbody>
                    </table>
                </div>
                <div class="search-empty" hidden>No enrollments match the selected filters.</div>
                <div class="pagination-controls" data-pagination-for="enrollments-table">
                    <button type="button" data-page-previous>Previous</button>
                    <span class="pagination-status" data-page-status></span>
                    <button type="button" data-page-next>Next</button>
                </div>
            <?php else: ?>
                <div class="no-data">No students enrolled yet.</div>
            <?php endif; ?>
        </div>
    <?php elseif ($dashboard_view === 'lecturers'): ?>
        <div class="card">
            <h2>Assign Lecturer to a Unit</h2>
            <p>Selecting a new lecturer replaces the current assignment for that unit. Geofences remain linked to the unit.</p>
            <?php if ($lecturers->num_rows > 0 && $units->num_rows > 0): ?>
                <form method="post">
                    <label class="field-label" for="lecturer-assignment-lecturer">Lecturer</label>
                    <select id="lecturer-assignment-lecturer" name="lecturer_id" required>
                        <option value="">Select a lecturer</option>
                        <?php $lecturers->data_seek(0); while ($lecturer = $lecturers->fetch_assoc()): ?>
                            <option value="<?php echo (int) $lecturer['user_id']; ?>">
                                <?php echo htmlspecialchars($lecturer['full_name'] . ' (' . $lecturer['email'] . ')'); ?>
                            </option>
                        <?php endwhile; ?>
                    </select>

                    <label class="field-label" for="lecturer-assignment-unit">Unit</label>
                    <select id="lecturer-assignment-unit" name="unit_id" required>
                        <option value="">Select a unit</option>
                        <?php $units->data_seek(0); while ($unit = $units->fetch_assoc()): ?>
                            <option value="<?php echo (int) $unit['unit_id']; ?>">
                                <?php echo htmlspecialchars($unit['unit_code'] . ' - ' . $unit['unit_name']); ?>
                            </option>
                        <?php endwhile; ?>
                    </select>
                    <button type="submit" name="assign_lecturer" class="btn btn-success">Assign / Change Lecturer</button>
                </form>
            <?php elseif ($lecturers->num_rows === 0): ?>
                <div class="no-data">No lecturer accounts are available to assign.</div>
            <?php else: ?>
                <div class="no-data">Create a unit before assigning a lecturer.</div>
            <?php endif; ?>
        </div>

        <div class="card">
            <h2>Current Unit Assignments</h2>
            <?php if ($unit_assignments->num_rows > 0): ?>
                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>Unit</th>
                                <th>Assigned Lecturer</th>
                                <th>Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php while ($assignment = $unit_assignments->fetch_assoc()): ?>
                                <tr>
                                    <td>
                                        <span class="unit-code"><?php echo htmlspecialchars($assignment['unit_code']); ?></span>
                                        <span class="unit-name-small"><?php echo htmlspecialchars($assignment['unit_name']); ?></span>
                                    </td>
                                    <td>
                                        <?php if ($assignment['lecturer_id']): ?>
                                            <span class="student-name"><?php echo htmlspecialchars($assignment['lecturer_name']); ?></span>
                                            <span class="student-id"><?php echo htmlspecialchars($assignment['lecturer_email']); ?></span>
                                        <?php else: ?>
                                            <span class="student-id">Unassigned</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if ($assignment['lecturer_id']): ?>
                                            <form method="post" onsubmit="return confirm('Remove the assigned lecturer from this unit? Existing geofences will be preserved.');">
                                                <input type="hidden" name="unit_id" value="<?php echo (int) $assignment['unit_id']; ?>">
                                                <button type="submit" name="remove_lecturer" class="remove-link">Unassign</button>
                                            </form>
                                        <?php else: ?>
                                            <span class="student-id">No action</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endwhile; ?>
                        </tbody>
                    </table>
                </div>
            <?php else: ?>
                <div class="no-data">No units are available.</div>
            <?php endif; ?>
        </div>
    <?php elseif ($dashboard_view === 'geofences'): ?>
        <div class="card">
            <h2>All Geofences <span class="badge"><?php echo $geofences->num_rows; ?></span></h2>
            <?php if ($geofences->num_rows > 0): ?>
                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>Name</th>
                                <th>Course</th>
                                <th>Radius</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php while ($geo = $geofences->fetch_assoc()): ?>
                                <tr>
                                    <td><?php echo htmlspecialchars($geo['name']); ?></td>
                                    <td><?php echo htmlspecialchars($geo['unit_name'] ?? 'Unassigned'); ?></td>
                                    <td><?php echo $geo['radius']; ?>m</td>
                                    <td>
                                        <a href="admin_dashboard.php?edit_id=<?php echo $geo['geofence_id']; ?>" class="edit-link">Edit</a>
                                        <a href="admin_dashboard.php?delete_id=<?php echo $geo['geofence_id']; ?>"
                                           onclick="return confirm('Are you sure you want to delete geofence: <?php echo addslashes($geo['name']); ?>? This action cannot be undone!')"
                                           class="delete-link">Delete</a>
                                    </td>
                                </tr>
                            <?php endwhile; ?>
                        </tbody>
                    </table>
                </div>
            <?php else: ?>
                <div class="no-data">No geofences created yet.</div>
            <?php endif; ?>
        </div>
    <?php else: ?>
    <div class="home-grid">
        
        <div class="card">
            <h2>Create Geofence</h2>
            <form method="post">
                <label class="field-label" for="geofence-name-search">Search existing names or enter a new one</label>
                <div class="searchable-combobox" data-searchable-combobox data-empty-message="No matching geofence names. You can still enter a new name.">
                    <input type="text" id="geofence-name-search" name="name" data-combobox-input data-search-endpoint="geofences"
                           role="combobox" aria-autocomplete="list" aria-expanded="false"
                           aria-controls="geofence-name-options" placeholder="Geofence Name (e.g., Main Campus)" required autocomplete="off">
                    <div class="combo-options" id="geofence-name-options" role="listbox" hidden>
                    </div>
                    <div class="combo-empty" role="status" hidden></div>
                </div>
                <input type="number" step="0.000001" name="latitude" placeholder="Latitude (e.g., -1.286389)" required>
                <input type="number" step="0.000001" name="longitude" placeholder="Longitude (e.g., 36.817223)" required>
                <input type="number" name="radius" placeholder="Radius in meters (e.g., 100)" required>
                <label class="field-label" for="geofence-unit-search">Find a unit</label>
                <div class="searchable-combobox" data-searchable-combobox data-empty-message="No matching units.">
                    <input type="search" id="geofence-unit-search" data-combobox-input data-search-endpoint="units" data-value-input="geofence-unit-value"
                           role="combobox" aria-autocomplete="list" aria-expanded="false"
                           aria-controls="geofence-unit-options" placeholder="Search units" required autocomplete="off">
                    <input type="hidden" id="geofence-unit-value" name="unit_id">
                    <div class="combo-options" id="geofence-unit-options" role="listbox" hidden>
                    </div>
                    <div class="combo-empty" role="status" hidden></div>
                </div>
                <button type="submit" name="create_geofence" class="btn btn-success">Create Geofence</button>
            </form>
        </div>
        
        <div class="card">
            <h2>Enroll Student</h2>
            
            <form method="post">
                <label class="field-label" for="enrollment-student-search">Find a student</label>
                <div class="searchable-combobox" data-searchable-combobox data-empty-message="No matching students.">
                    <input type="search" id="enrollment-student-search" data-combobox-input data-search-endpoint="students" data-value-input="enrollment-student-value"
                           role="combobox" aria-autocomplete="list" aria-expanded="false"
                           aria-controls="enrollment-student-options" placeholder="Search by name, email, or ID" required autocomplete="off">
                    <input type="hidden" id="enrollment-student-value" name="user_id">
                    <div class="combo-options" id="enrollment-student-options" role="listbox" hidden>
                    </div>
                    <div class="combo-empty" role="status" hidden></div>
                </div>
                
                <label class="field-label" for="enrollment-unit-search">Find a unit</label>
                <div class="searchable-combobox" data-searchable-combobox data-empty-message="No matching units.">
                    <input type="search" id="enrollment-unit-search" data-combobox-input data-search-endpoint="units" data-value-input="enrollment-unit-value"
                           role="combobox" aria-autocomplete="list" aria-expanded="false"
                           aria-controls="enrollment-unit-options" placeholder="Search by unit code or name" required autocomplete="off">
                    <input type="hidden" id="enrollment-unit-value" name="unit_id">
                    <div class="combo-options" id="enrollment-unit-options" role="listbox" hidden>
                    </div>
                    <div class="combo-empty" role="status" hidden></div>
                </div>
                
                <button type="submit" name="enroll_student" class="btn btn-success">Enroll Student</button>
            </form>
        </div>
        
    </div>
    
    <?php endif; ?>
    
</div>
<script>
document.querySelectorAll('[data-table-search]').forEach(function (input) {
    var table = document.getElementById(input.getAttribute('data-table-search'));
    var rows = Array.prototype.slice.call(table.querySelectorAll('[data-search-row]'));
    var emptyState = table.parentElement.parentElement.querySelector('.search-empty');
    var mode = input.parentElement.querySelector('[data-search-mode]');
    var isEnrollmentTable = table.id === 'enrollments-table';
    var isUserTable = table.id === 'users-table';
    var unitFilter = isEnrollmentTable ? document.getElementById('enrollments-unit-filter') : null;
    var roleFilter = isUserTable ? document.getElementById('users-role-filter') : null;
    var pagination = isEnrollmentTable
        ? table.parentElement.parentElement.querySelector('[data-pagination-for="enrollments-table"]')
        : null;
    var previousButton = pagination ? pagination.querySelector('[data-page-previous]') : null;
    var nextButton = pagination ? pagination.querySelector('[data-page-next]') : null;
    var pageStatus = pagination ? pagination.querySelector('[data-page-status]') : null;
    var pageSize = 15;
    var currentPage = 1;
    var sortKey = null;
    var sortDirection = 1;

    function renderRows() {
        var term = input.value.trim().toLocaleLowerCase();
        var selectedUnit = unitFilter ? unitFilter.value : '';
        var selectedRole = roleFilter ? roleFilter.value : '';
        var matchingRows = rows.filter(function (row) {
            var name = row.getAttribute('data-search-name').toLocaleLowerCase();
            var registration = row.getAttribute('data-search-registration').toLocaleLowerCase();
            var matchesSearch = term === '' ||
                (mode.value !== 'registration' && name.indexOf(term) !== -1) ||
                (mode.value !== 'name' && registration.indexOf(term) !== -1);
            var matchesUnit = !selectedUnit || row.getAttribute('data-unit-id') === selectedUnit;
            var matchesRole = !selectedRole || row.getAttribute('data-role-id') === selectedRole;
            return matchesSearch && matchesUnit && matchesRole;
        });

        if (isEnrollmentTable) {
            var pageCount = Math.max(1, Math.ceil(matchingRows.length / pageSize));
            currentPage = Math.min(currentPage, pageCount);
            rows.forEach(function (row) { row.hidden = true; });

            var firstIndex = (currentPage - 1) * pageSize;
            matchingRows.slice(firstIndex, firstIndex + pageSize).forEach(function (row) {
                row.hidden = false;
            });

            emptyState.hidden = matchingRows.length > 0;
            pagination.hidden = matchingRows.length === 0;
            if (matchingRows.length > 0) {
                var lastIndex = Math.min(firstIndex + pageSize, matchingRows.length);
                pageStatus.textContent = 'Showing ' + (firstIndex + 1) + '-' + lastIndex + ' of ' + matchingRows.length;
            }
            previousButton.disabled = currentPage <= 1;
            nextButton.disabled = currentPage >= pageCount;
            return;
        }

        rows.forEach(function (row) {
            row.hidden = matchingRows.indexOf(row) === -1;
        });
        emptyState.hidden = matchingRows.length > 0;
    }

    input.addEventListener('input', function () {
        currentPage = 1;
        renderRows();
    });
    mode.addEventListener('change', function () {
        currentPage = 1;
        renderRows();
    });

    if (roleFilter) {
        roleFilter.addEventListener('change', function () {
            renderRows();
        });
    }

    if (isEnrollmentTable) {
        var refreshButton = document.querySelector('[data-refresh-enrollments]');
        refreshButton.addEventListener('click', function () {
            window.location.reload();
        });

        unitFilter.addEventListener('change', function () {
            currentPage = 1;
            renderRows();
        });

        previousButton.addEventListener('click', function () {
            if (currentPage > 1) {
                currentPage--;
                renderRows();
            }
        });
        nextButton.addEventListener('click', function () {
            currentPage++;
            renderRows();
        });

        table.querySelectorAll('[data-sort-key]').forEach(function (button) {
            button.addEventListener('click', function () {
                var requestedKey = button.getAttribute('data-sort-key');
                if (sortKey === requestedKey) {
                    sortDirection *= -1;
                } else {
                    sortKey = requestedKey;
                    sortDirection = 1;
                }

                rows.sort(function (firstRow, secondRow) {
                    var firstValue = firstRow.getAttribute('data-sort-' + sortKey);
                    var secondValue = secondRow.getAttribute('data-sort-' + sortKey);
                    var comparison = sortKey === 'date'
                        ? Number(firstValue) - Number(secondValue)
                        : firstValue.localeCompare(secondValue, undefined, { numeric: true, sensitivity: 'base' });
                    return comparison * sortDirection;
                });

                rows.forEach(function (row) { table.querySelector('tbody').appendChild(row); });
                table.querySelectorAll('thead th').forEach(function (header) {
                    header.setAttribute('aria-sort', 'none');
                });
                button.closest('th').setAttribute('aria-sort', sortDirection === 1 ? 'ascending' : 'descending');
                table.querySelectorAll('[data-sort-indicator]').forEach(function (indicator) {
                    var active = indicator.getAttribute('data-sort-indicator') === sortKey;
                    indicator.textContent = active ? (sortDirection === 1 ? '▲' : '▼') : '↕';
                });

                currentPage = 1;
                renderRows();
            });
        });
    }

    renderRows();
});

document.querySelectorAll('[data-searchable-combobox]').forEach(function (container) {
    var input = container.querySelector('[data-combobox-input]');
    var hiddenValue = input.hasAttribute('data-value-input')
        ? document.getElementById(input.getAttribute('data-value-input'))
        : null;
    var list = container.querySelector('[role="listbox"]');
    var emptyState = container.querySelector('.combo-empty');
    var endpoint = input.getAttribute('data-search-endpoint');
    var emptyMessage = container.getAttribute('data-empty-message');
    var searchTimer = null;
    var requestNumber = 0;
    var activeIndex = -1;

    function showStatus(message) {
        list.replaceChildren();
        list.hidden = true;
        emptyState.textContent = message;
        emptyState.hidden = false;
        input.setAttribute('aria-expanded', 'true');
        activeIndex = -1;
        input.removeAttribute('aria-activedescendant');
    }

    function hideOptions() {
        window.clearTimeout(searchTimer);
        requestNumber++;
        list.hidden = true;
        emptyState.hidden = true;
        input.setAttribute('aria-expanded', 'false');
        input.removeAttribute('aria-activedescendant');
        activeIndex = -1;
    }

    function chooseOption(option) {
        input.value = option.getAttribute('data-label');
        if (hiddenValue) {
            hiddenValue.value = option.getAttribute('data-value');
            input.setCustomValidity('');
        }
        input.focus();
        hideOptions();
    }

    function renderOptions(results) {
        list.replaceChildren();
        if (results.length === 0) {
            showStatus(emptyMessage);
            return;
        }

        results.forEach(function (result, index) {
            var option = document.createElement('button');
            option.type = 'button';
            option.className = 'combo-option';
            option.id = input.id + '-option-' + index;
            option.setAttribute('role', 'option');
            option.setAttribute('aria-selected', 'false');
            option.setAttribute('data-combobox-option', '');
            option.setAttribute('data-label', result.label);
            if (typeof result.id !== 'undefined') {
                option.setAttribute('data-value', result.id);
            }
            option.textContent = result.label;
            option.addEventListener('mousedown', function (event) {
                event.preventDefault();
            });
            option.addEventListener('click', function () {
                chooseOption(option);
            });
            list.appendChild(option);
        });

        list.hidden = false;
        emptyState.hidden = true;
        input.setAttribute('aria-expanded', 'true');
        activeIndex = -1;
    }

    function searchDatabase() {
        window.clearTimeout(searchTimer);
        var term = input.value.trim();
        requestNumber++;
        var currentRequest = requestNumber;

        if (Array.from(term).length < 3) {
            showStatus('Type at least 3 characters to search.');
            return;
        }

        showStatus('Searching database...');
        searchTimer = window.setTimeout(function () {
            var url = new URL(window.location.href);
            url.searchParams.set('search', endpoint);
            url.searchParams.set('q', term);

            fetch(url.toString(), { headers: { 'Accept': 'application/json' } })
                .then(function (response) {
                    if (!response.ok) {
                        throw new Error('Search request failed with status ' + response.status);
                    }
                    return response.json();
                })
                .then(function (results) {
                    if (currentRequest !== requestNumber) return;
                    if (!Array.isArray(results)) {
                        throw new Error('Search response was not a result list');
                    }
                    renderOptions(results);
                })
                .catch(function (error) {
                    if (currentRequest !== requestNumber) return;
                    console.error('Dashboard database search failed:', error);
                    showStatus('Search failed. Please try again.');
                });
        }, 200);
    }

    function setActiveOption(index) {
        var options = Array.prototype.slice.call(list.querySelectorAll('[data-combobox-option]'));
        if (options.length === 0) return;

        activeIndex = Math.max(0, Math.min(index, options.length - 1));
        options.forEach(function (option, optionIndex) {
            var isActive = optionIndex === activeIndex;
            option.classList.toggle('active', isActive);
            option.setAttribute('aria-selected', isActive ? 'true' : 'false');
        });
        input.setAttribute('aria-activedescendant', options[activeIndex].id);
    }

    input.addEventListener('focus', searchDatabase);
    input.addEventListener('input', function () {
        if (hiddenValue) {
            hiddenValue.value = '';
            input.setCustomValidity('Choose an item from the search results.');
        }
        searchDatabase();
    });
    input.addEventListener('keydown', function (event) {
        if (event.key === 'ArrowDown') {
            event.preventDefault();
            if (input.getAttribute('aria-expanded') !== 'true') searchDatabase();
            setActiveOption(activeIndex + 1);
        } else if (event.key === 'ArrowUp') {
            event.preventDefault();
            setActiveOption(activeIndex - 1);
        } else if (event.key === 'Enter' && activeIndex >= 0) {
            event.preventDefault();
            var options = list.querySelectorAll('[data-combobox-option]');
            if (options[activeIndex]) options[activeIndex].click();
        } else if (event.key === 'Escape') {
            hideOptions();
        }
    });
    document.addEventListener('click', function (event) {
        if (!container.contains(event.target)) hideOptions();
    });
});
</script>
</body>
</html>