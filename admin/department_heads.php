<?php
require_once __DIR__ . "/../shared/security.php";
requireRole("admin");
requireMethod("GET", "POST");
header("Content-Type: application/json");
require_once __DIR__ . "/../shared/connect.php";
require_once __DIR__ . "/../shared/ensure_schema_column.php";

try {
    ensureColumnExists(
        $conn,
        "add_programs",
        "department",
        "VARCHAR(100) NOT NULL DEFAULT ''",
        "program_name",
    );
    ensureColumnExists(
        $conn,
        "add_faculties",
        "department",
        "VARCHAR(100) NOT NULL DEFAULT ''",
        "suffix",
    );

    $conn->query("
        CREATE TABLE IF NOT EXISTS department_heads (
            id INT NOT NULL AUTO_INCREMENT,
            faculty_id INT NOT NULL,
            department VARCHAR(100) NOT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY department_heads_faculty_unique (faculty_id),
            CONSTRAINT department_heads_faculty_fk
                FOREIGN KEY (faculty_id) REFERENCES add_faculties (id)
                ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
    ");
    if ($_SERVER["REQUEST_METHOD"] === "GET") {
        $action = trim((string) ($_GET["action"] ?? ""));

        if ($action === "faculty-options") {
            $backfillResult = $conn->query("
                UPDATE add_faculties f
                INNER JOIN department_heads dh ON dh.faculty_id = f.id
                SET f.department = dh.department
                WHERE TRIM(COALESCE(f.department, '')) = ''
                  AND TRIM(COALESCE(dh.department, '')) <> ''
            ");
            if (!$backfillResult) {
                throw new RuntimeException(
                    "Unable to synchronize existing department assignments: " .
                        $conn->error,
                );
            }

            $result = $conn->query("
                SELECT id, faculty_id, firstname, lastname, suffix, department
                FROM add_faculties
                WHERE COALESCE(status, 'active') <> 'archived'
                ORDER BY lastname, firstname
            ");
        } elseif ($action === "department-options") {
            $result = $conn->query("
                SELECT DISTINCT TRIM(department) AS department
                FROM add_programs
                WHERE TRIM(COALESCE(department, '')) <> ''
                ORDER BY department
            ");
        } else {
            $result = $conn->query("
                SELECT
                    dh.id,
                    dh.faculty_id AS faculty_database_id,
                    COALESCE(NULLIF(TRIM(f.department), ''), dh.department) AS department,
                    f.faculty_id,
                    f.firstname,
                    f.lastname,
                    f.suffix
                FROM department_heads dh
                INNER JOIN add_faculties f ON f.id = dh.faculty_id
                ORDER BY f.lastname, f.firstname
            ");
        }

        echo json_encode($result->fetch_all(MYSQLI_ASSOC));
        $conn->close();
        exit();
    }

    $data = json_decode(file_get_contents("php://input"), true);
    if (!is_array($data)) {
        http_response_code(400);
        echo json_encode(["success" => false, "message" => "Invalid request data."]);
        exit();
    }

    $action = trim((string) ($data["action"] ?? ""));

    if ($action === "save") {
        $id = filter_var($data["id"] ?? 0, FILTER_VALIDATE_INT);
        $facultyId = filter_var(
            $data["faculty_id"] ?? 0,
            FILTER_VALIDATE_INT,
        );

        if (
            $id === false ||
            $id < 0 ||
            !$facultyId ||
            $facultyId < 1
        ) {
            http_response_code(400);
            echo json_encode([
                "success" => false,
                "message" => "Select a faculty member.",
            ]);
            exit();
        }

        if ($id > 0) {
            $recordCheck = $conn->prepare(
                "SELECT id FROM department_heads WHERE id = ? LIMIT 1",
            );
            $recordCheck->bind_param("i", $id);
            $recordCheck->execute();
            $recordResult = $recordCheck->get_result();
            $recordCheck->close();

            if (!$recordResult->fetch_assoc()) {
                http_response_code(404);
                echo json_encode([
                    "success" => false,
                    "message" => "Department head not found.",
                ]);
                exit();
            }
        }

        $facultyCheck = $conn->prepare("
            SELECT id, department FROM add_faculties
            WHERE id = ? AND COALESCE(status, 'active') <> 'archived'
            LIMIT 1
        ");
        $facultyCheck->bind_param("i", $facultyId);
        $facultyCheck->execute();
        $facultyResult = $facultyCheck->get_result();
        $facultyCheck->close();
        $faculty = $facultyResult->fetch_assoc();

        if (!$faculty) {
            http_response_code(400);
            echo json_encode([
                "success" => false,
                "message" => "The selected faculty member is unavailable.",
            ]);
            exit();
        }

        $department = trim((string) ($faculty["department"] ?? ""));
        if ($department === "") {
            http_response_code(400);
            echo json_encode([
                "success" => false,
                "message" => "Assign a department to this faculty member first.",
            ]);
            exit();
        }

        $duplicateCheck = $conn->prepare("
            SELECT id FROM department_heads
            WHERE faculty_id = ? AND id <> ?
            LIMIT 1
        ");
        $duplicateCheck->bind_param("ii", $facultyId, $id);
        $duplicateCheck->execute();
        $duplicateResult = $duplicateCheck->get_result();
        $duplicateCheck->close();

        if ($duplicateResult->fetch_assoc()) {
            http_response_code(409);
            echo json_encode([
                "success" => false,
                "message" => "This faculty member is already assigned as a department head.",
            ]);
            exit();
        }

        if ($id > 0) {
            $stmt = $conn->prepare("
                UPDATE department_heads
                SET faculty_id = ?, department = ?
                WHERE id = ?
            ");
            $stmt->bind_param("isi", $facultyId, $department, $id);
        } else {
            $stmt = $conn->prepare("
                INSERT INTO department_heads (faculty_id, department)
                VALUES (?, ?)
            ");
            $stmt->bind_param("is", $facultyId, $department);
        }

        $stmt->execute();
        $stmt->close();
        echo json_encode(["success" => true]);
        $conn->close();
        exit();
    }

    if ($action === "delete") {
        $id = filter_var($data["id"] ?? 0, FILTER_VALIDATE_INT);
        if (!$id || $id < 1) {
            http_response_code(400);
            echo json_encode([
                "success" => false,
                "message" => "A valid department head is required.",
            ]);
            exit();
        }

        $stmt = $conn->prepare("DELETE FROM department_heads WHERE id = ?");
        $stmt->bind_param("i", $id);
        $stmt->execute();
        $deleted = $stmt->affected_rows > 0;
        $stmt->close();

        if (!$deleted) {
            http_response_code(404);
            echo json_encode([
                "success" => false,
                "message" => "Department head not found.",
            ]);
            exit();
        }

        echo json_encode(["success" => true]);
        $conn->close();
        exit();
    }

    http_response_code(400);
    echo json_encode(["success" => false, "message" => "Invalid action."]);
} catch (Throwable $exception) {
    error_log("Department head request failed: " . $exception->getMessage());
    http_response_code(500);
    echo json_encode([
        "success" => false,
        "message" => "Unable to process department head request.",
    ]);
} finally {
    if (isset($conn) && $conn instanceof mysqli) {
        $conn->close();
    }
}
?>
