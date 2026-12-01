<?php
require_once __DIR__ . "/security.php";
requireMethod("POST");
requireRole("faculty", "department_head");

$targetRole = trim((string) ($_POST["role"] ?? ""));
if (!in_array($targetRole, ["faculty", "department_head"], true)) {
    failUnauthorized("Invalid dashboard role.", 400);
}

require_once __DIR__ . "/connect.php";

$facultyId = (int) ($_SESSION["id"] ?? 0);
$facultyStmt = $conn->prepare("
    SELECT id, status
    FROM add_faculties
    WHERE id = ? AND COALESCE(status, 'active') <> 'archived'
    LIMIT 1
");
$facultyStmt->bind_param("i", $facultyId);
$facultyStmt->execute();
$faculty = $facultyStmt->get_result()->fetch_assoc();
$facultyStmt->close();

if (!$faculty) {
    failUnauthorized("Faculty account is unavailable.", 403);
}

if ($targetRole === "department_head") {
    $assignmentStmt = $conn->prepare("
        SELECT 1
        FROM department_heads
        WHERE faculty_id = ?
        LIMIT 1
    ");
    $assignmentStmt->bind_param("i", $facultyId);
    $assignmentStmt->execute();
    $isDepartmentHead = $assignmentStmt->get_result()->num_rows === 1;
    $assignmentStmt->close();

    if (!$isDepartmentHead) {
        failUnauthorized("Department Head access is not assigned to this account.", 403);
    }
}

$_SESSION["role"] = $targetRole;
rotateSessionSecurityState();
$conn->close();

$destination =
    $targetRole === "department_head"
        ? "../department_head/DepartmentHead.php"
        : "../instructor/FacultyInstructor.php";
header("Location: " . $destination);
exit();
?>
