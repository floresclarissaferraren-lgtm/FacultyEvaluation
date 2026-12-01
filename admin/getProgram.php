<?php
require_once __DIR__ . "/../shared/security.php";
requireRole("admin");
include __DIR__ . "/../shared/connect.php";

header("Content-Type: application/json");
require_once __DIR__ . "/../shared/ensure_schema_column.php";

ensureColumnExists(
    $conn,
    "add_programs",
    "department",
    "VARCHAR(100) NOT NULL DEFAULT ''",
    "program_name",
);

$query = "
    SELECT p.id, p.program_code, p.program_name, p.department,
        (
            SELECT COUNT(*)
            FROM add_students st
            WHERE st.program = CAST(p.id AS CHAR)
               OR UPPER(TRIM(st.program)) = UPPER(TRIM(p.program_code))
               OR UPPER(TRIM(st.program)) = UPPER(TRIM(p.program_name))
        ) AS enrolled_students
    FROM add_programs p
    ORDER BY p.id DESC
";
$result = mysqli_query($conn, $query);

$programs = [];

if ($result) {
    while ($row = mysqli_fetch_assoc($result)) {
        $programs[] = $row;
    }
}

echo json_encode($programs);
exit();
