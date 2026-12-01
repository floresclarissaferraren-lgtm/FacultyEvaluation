<?php
require_once __DIR__ . "/../shared/security.php";
requireRole("admin");
requireMethod("POST");
include __DIR__ . "/../shared/connect.php";
require_once __DIR__ . "/../shared/ensure_schema_column.php";

// 🔥 IMPORTANT: set JSON header
header("Content-Type: application/json");

ensureColumnExists(
    $conn,
    "add_programs",
    "department",
    "VARCHAR(100) NOT NULL DEFAULT ''",
    "program_name",
);

function normalizeProgramCodeInput(string $code): string
{
    $code = trim($code);
    $code = preg_replace("/\\\\[rnt]/i", "", $code);
    $code = preg_replace("/\s+/", "", $code);
    return strtoupper($code);
}

function programCodeExists(mysqli $conn, string $normalizedCode): bool
{
    $result = $conn->query("SELECT program_code FROM add_programs");
    if (!$result) {
        return false;
    }

    while ($row = $result->fetch_assoc()) {
        if (
            normalizeProgramCodeInput((string) $row["program_code"]) ===
            $normalizedCode
        ) {
            return true;
        }
    }

    return false;
}

if ($_SERVER["REQUEST_METHOD"] == "POST") {
    $code = normalizeProgramCodeInput($_POST["program_code"] ?? "");
    $name = trim($_POST["program_name"] ?? "");
    $department = trim($_POST["department"] ?? "");

    // basic validation
    if (empty($code) || empty($name) || empty($department)) {
        echo json_encode([
            "status" => "error",
            "message" => "Program code, name, and department are required.",
        ]);
        exit();
    }

    if (programCodeExists($conn, $code)) {
        echo json_encode([
            "status" => "error",
            "message" =>
                "Program code already exists. Please use a different program code.",
        ]);
        exit();
    }

    $stmt = $conn->prepare(
        "INSERT INTO add_programs (program_code, program_name, department) VALUES (?, ?, ?)",
    );
    $stmt->bind_param("sss", $code, $name, $department);

    if ($stmt->execute()) {
        echo json_encode([
            "status" => "success",
            "id" => $conn->insert_id,
            "program_code" => $code,
            "program_name" => $name,
            "department" => $department,
        ]);
    } else {
        echo json_encode([
            "status" => "error",
            "message" => $stmt->error,
        ]);
    }

    $stmt->close();
    $conn->close();
}
?>
