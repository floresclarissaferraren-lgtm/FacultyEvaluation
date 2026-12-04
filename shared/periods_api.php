<?php
require_once __DIR__ . "/security.php";
$action = $_GET["action"] ?? "";
if (in_array($action, ["status", "faculty_periods", "list"], true)) {
    requireMethod("GET");
} else {
    requireMethod("POST");
}
if ($action === "faculty_periods") {
    requireRole("faculty");
} elseif ($action !== "status") {
    requireRole("admin");
}
if ($action === "status" && session_status() === PHP_SESSION_ACTIVE) {
    // Status responses do not need session data after access checks. Release
    // the session lock before database reads so this poll cannot block the
    // same account's other dashboard requests.
    session_write_close();
}
header("Content-Type: application/json");
include __DIR__ . "/connect.php";
require_once __DIR__ . "/evaluation_schema.php";
require_once __DIR__ . "/mailer.php";
require_once __DIR__ . "/notify_evaluation_open.php";
require_once __DIR__ . "/evaluation_period_helper.php";
date_default_timezone_set("Asia/Manila");

function ensurePeriodTables(mysqli $conn): void
{
    $conn->query("
        CREATE TABLE IF NOT EXISTS evaluation_periods (
            id INT(11) NOT NULL AUTO_INCREMENT PRIMARY KEY,
            ay VARCHAR(20) NOT NULL,
            semester VARCHAR(20) NOT NULL,
            start_date DATE NULL,
            start_time TIME NOT NULL DEFAULT '00:00:00',
            end_date DATE NULL,
            end_time TIME NOT NULL DEFAULT '23:59:59',
            is_active TINYINT(1) NOT NULL DEFAULT 0,
            is_completed TINYINT(1) NOT NULL DEFAULT 0,
            is_archived TINYINT(1) NOT NULL DEFAULT 0,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            KEY idx_active (is_active)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    // Modify existing columns to allow NULL
    $conn->query("ALTER TABLE evaluation_periods MODIFY start_date DATE NULL");
    $conn->query("ALTER TABLE evaluation_periods MODIFY end_date DATE NULL");
    ensurePeriodTimeColumns($conn);
    if (!tableColumnExists($conn, "evaluation_periods", "is_completed")) {
        $conn->query(
            "ALTER TABLE evaluation_periods ADD COLUMN is_completed TINYINT(1) NOT NULL DEFAULT 0 AFTER is_active",
        );
    }
    if (!tableColumnExists($conn, "evaluation_periods", "is_archived")) {
        $conn->query(
            "ALTER TABLE evaluation_periods ADD COLUMN is_archived TINYINT(1) NOT NULL DEFAULT 0 AFTER is_active",
        );
    }

    $conn->query("
        CREATE TABLE IF NOT EXISTS evaluation_settings (
            id INT(11) NOT NULL PRIMARY KEY,
            evaluation_open TINYINT(1) NOT NULL DEFAULT 0,
            active_period_id INT(11) NULL,
            selected_ay VARCHAR(20) NULL,
            selected_semester VARCHAR(20) NULL,
            display_ay VARCHAR(20) NULL,
            display_semester VARCHAR(20) NULL,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            KEY idx_active_period (active_period_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    if (!tableColumnExists($conn, "evaluation_settings", "selected_ay")) {
        $conn->query(
            "ALTER TABLE evaluation_settings ADD COLUMN selected_ay VARCHAR(20) NULL AFTER active_period_id",
        );
    }
    if (!tableColumnExists($conn, "evaluation_settings", "selected_semester")) {
        $conn->query(
            "ALTER TABLE evaluation_settings ADD COLUMN selected_semester VARCHAR(20) NULL AFTER selected_ay",
        );
    }
    if (!tableColumnExists($conn, "evaluation_settings", "display_ay")) {
        $conn->query(
            "ALTER TABLE evaluation_settings ADD COLUMN display_ay VARCHAR(20) NULL AFTER selected_semester",
        );
    }
    if (!tableColumnExists($conn, "evaluation_settings", "display_semester")) {
        $conn->query(
            "ALTER TABLE evaluation_settings ADD COLUMN display_semester VARCHAR(20) NULL AFTER display_ay",
        );
    }

    // Ensure singleton row exists.
    $conn->query(
        "INSERT IGNORE INTO evaluation_settings (id, evaluation_open, active_period_id) VALUES (1, 0, NULL)",
    );
}

function tableColumnExists(mysqli $conn, string $table, string $column): bool
{
    $stmt = $conn->prepare("
        SELECT COUNT(*) AS count
        FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = ?
          AND COLUMN_NAME = ?
    ");
    $stmt->bind_param("ss", $table, $column);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    return intval($row["count"] ?? 0) > 0;
}

function requireAdmin(): void
{
    if (!isset($_SESSION["role"]) || $_SESSION["role"] !== "admin") {
        echo json_encode(["success" => false, "message" => "Unauthorized"]);
        exit();
    }
}

function validPeriodDate(string $date): bool
{
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        return false;
    }

    [$year, $month, $day] = array_map("intval", explode("-", $date));
    return checkdate($month, $day, $year);
}

function normalizePeriodTime(string $time): ?string
{
    if (preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time)) {
        return $time . ":00";
    }
    if (preg_match('/^([01]\d|2[0-3]):[0-5]\d:[0-5]\d$/', $time)) {
        return $time;
    }

    return null;
}

function findPeriodMonthConflict(
    mysqli $conn,
    string $ay,
    string $semester,
    string $startDate,
    string $endDate,
    int $excludeId = 0,
): ?string {
    $sql = "SELECT start_date, end_date FROM evaluation_periods
            WHERE TRIM(ay) = ? AND LOWER(TRIM(semester)) = LOWER(?)
              AND start_date IS NOT NULL AND end_date IS NOT NULL";
    if ($excludeId > 0) {
        $sql .= " AND id <> ?";
    }

    $stmt = $conn->prepare($sql);
    if ($excludeId > 0) {
        $stmt->bind_param("ssi", $ay, $semester, $excludeId);
    } else {
        $stmt->bind_param("ss", $ay, $semester);
    }
    $stmt->execute();
    $result = $stmt->get_result();

    $newStartMonth = new DateTimeImmutable(substr($startDate, 0, 7) . "-01");
    $newEndMonth = new DateTimeImmutable(substr($endDate, 0, 7) . "-01");
    while ($period = $result->fetch_assoc()) {
        $existingStartMonth = new DateTimeImmutable(
            substr($period["start_date"], 0, 7) . "-01",
        );
        $existingEndMonth = new DateTimeImmutable(
            substr($period["end_date"], 0, 7) . "-01",
        );

        for (
            $month = $newStartMonth;
            $month <= $newEndMonth;
            $month = $month->modify("+1 month")
        ) {
            if ($month >= $existingStartMonth && $month <= $existingEndMonth) {
                $stmt->close();
                return "A period already exists for {$ay} - {$semester} in " .
                    $month->format("F Y") .
                    ". Choose a different month or date range.";
            }
        }
    }

    $stmt->close();
    return null;
}

function academicYearSemesterExists(
    mysqli $conn,
    string $ay,
    string $semester,
    int $excludeId = 0,
): bool {
    $sql = "SELECT id FROM evaluation_periods
            WHERE TRIM(ay) = ? AND LOWER(TRIM(semester)) = LOWER(?)";
    if ($excludeId > 0) {
        $sql .= " AND id <> ?";
    }
    $sql .= " LIMIT 1";

    $stmt = $conn->prepare($sql);
    if ($excludeId > 0) {
        $stmt->bind_param("ssi", $ay, $semester, $excludeId);
    } else {
        $stmt->bind_param("ss", $ay, $semester);
    }
    $stmt->execute();
    $exists = $stmt->get_result()->num_rows > 0;
    $stmt->close();

    return $exists;
}

function closeExpiredActivePeriod(mysqli $conn): void
{
    closeExpiredEvaluationPeriod($conn);
}

if ($action === "status") {
    // Apply the one-time time-column migration here as well, so legacy
    // installations can safely use scheduled periods before an admin edits one.
    ensurePeriodTimeColumns($conn);
    $now = date("Y-m-d H:i:s");
    $expiredStmt = $conn->prepare(
        "SELECT 1 FROM evaluation_periods
         WHERE is_active = 1 AND end_date IS NOT NULL
           AND TIMESTAMP(end_date, end_time) <= ?
         LIMIT 1",
    );
    $expiredStmt->bind_param("s", $now);
    $expiredStmt->execute();
    $hasExpiredPeriod = $expiredStmt->get_result()->num_rows > 0;
    $expiredStmt->close();

    // Preserve automatic period closing, but only run the report and
    // notification work when an active period has actually expired.
    if ($hasExpiredPeriod) {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        closeExpiredActivePeriod($conn);
    }
    $activatedPeriod = activateScheduledEvaluationPeriod($conn);
    if ($activatedPeriod !== null) {
        try {
            $notificationResult = sendEvaluationOpenNotifications(
                $conn,
                $activatedPeriod["ay"],
                $activatedPeriod["semester"],
            );
            if (($notificationResult["failed"] ?? 0) > 0) {
                error_log(
                    "Automatic opening notices for evaluation period " .
                        $activatedPeriod["id"] .
                        ": " .
                        ($notificationResult["sent"] ?? 0) .
                        " sent, " .
                        $notificationResult["failed"] .
                        " failed.",
                );
            }
        } catch (Throwable $error) {
            error_log(
                "Evaluation period " .
                    $activatedPeriod["id"] .
                    " opened, but automatic opening notices failed: " .
                    $error->getMessage(),
            );
        }
    }
} else {
    ensurePeriodTables($conn);
    ensureEvaluationsSchema($conn);
    // The status poll owns automatic expiry handling. Running it before an
    // admin's manual close could classify that close as automatic and email
    // faculty PDFs before the admin uses the envelope action.
    if (!in_array($action, ["deactivate", "process_closing", "send_reports"], true)) {
        closeExpiredActivePeriod($conn);
    }
}

// Public-ish read used by other pages
if ($action === "status") {
    $settingsRes = $conn->query("
        SELECT evaluation_open, active_period_id, selected_ay, selected_semester, display_ay, display_semester
        FROM evaluation_settings
        WHERE id = 1
        LIMIT 1
    ");
    $settings = $settingsRes ? $settingsRes->fetch_assoc() : null;
    $evaluationOpen = $settings
        ? intval($settings["evaluation_open"]) === 1
        : false;
    $activePeriodId = $settings
        ? intval($settings["active_period_id"] ?? 0)
        : 0;

    $activeName = null;
    $activeAcademicYear = null;
    $activeSemester = null;
    $activeStartDate = null;
    $activeStartTime = null;
    $activeEndDate = null;
    $activeEndTime = null;
    $activePeriodStatus = "closed";
    $currentAcademicYear = $settings
        ? (string) ($settings["display_ay"] ?? "" ?:
        $settings["selected_ay"] ?? "")
        : "";
    $currentSemester = $settings
        ? (string) ($settings["display_semester"] ?? "" ?:
        $settings["selected_semester"] ?? "")
        : "";
    $activeInDuration = false;
    if ($activePeriodId > 0) {
        $stmt = $conn->prepare(
            "SELECT ay, semester, start_date, start_time, end_date, end_time
             FROM evaluation_periods WHERE id = ? LIMIT 1",
        );
        $stmt->bind_param("i", $activePeriodId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($row) {
            $sem = (string) ($row["semester"] ?? "");
            $activeAcademicYear = (string) ($row["ay"] ?? "");
            $activeSemester = $sem;
            $activeStartDate = $row["start_date"] ?? null;
            $activeStartTime = $row["start_time"] ?? null;
            $activeEndDate = $row["end_date"] ?? null;
            $activeEndTime = $row["end_time"] ?? null;
            $currentAcademicYear = $activeAcademicYear;
            $currentSemester = $activeSemester;
            $prefix = $sem;
            if (stripos($sem, "1st") !== false) {
                $prefix = "1st";
            } elseif (stripos($sem, "2nd") !== false) {
                $prefix = "2nd";
            }
            $activeName = trim($prefix . " " . $activeAcademicYear);
            $startDateTime = ($row["start_date"] ?? "") . " " . ($row["start_time"] ?? "");
            $endDateTime = ($row["end_date"] ?? "") . " " . ($row["end_time"] ?? "");
            $now = date("Y-m-d H:i:s");
            $activeInDuration =
                !empty($row["start_date"]) &&
                !empty($row["end_date"]) &&
                !empty($row["start_time"]) &&
                !empty($row["end_time"]) &&
                $startDateTime <= $now &&
                $endDateTime > $now;
            if (
                empty($row["start_date"]) ||
                empty($row["end_date"]) ||
                empty($row["start_time"]) ||
                empty($row["end_time"])
            ) {
                $activePeriodStatus = "setup";
            } elseif ($endDateTime <= $now) {
                $activePeriodStatus = "expired";
            } elseif ($startDateTime > $now) {
                $activePeriodStatus = "scheduled";
            } else {
                $activePeriodStatus = $evaluationOpen ? "open" : "ready";
            }
        }
    }
    if ($activePeriodId <= 0 && $currentAcademicYear !== "" && $currentSemester !== "") {
        $currentPeriod = null;
        try {
            $currentPeriodStmt = $conn->prepare(
                "SELECT ep.start_date, ep.start_time, ep.end_date, ep.end_time, ep.is_completed,
                        EXISTS (
                            SELECT 1
                            FROM evaluations e
                            WHERE TRIM(e.academic_year) = TRIM(ep.ay)
                              AND LOWER(TRIM(e.semester)) = LOWER(TRIM(ep.semester))
                        ) AS has_evaluations
                 FROM evaluation_periods ep
                 WHERE TRIM(ep.ay) = ? AND LOWER(TRIM(ep.semester)) = LOWER(?)
                 ORDER BY ep.id DESC LIMIT 1",
            );
        } catch (Throwable $error) {
            $currentPeriodStmt = null;
        }
        if (!$currentPeriodStmt) {
            $currentPeriodStmt = $conn->prepare(
                "SELECT ep.start_date, ep.start_time, ep.end_date, ep.end_time,
                        EXISTS (
                            SELECT 1
                            FROM evaluations e
                            WHERE TRIM(e.academic_year) = TRIM(ep.ay)
                              AND LOWER(TRIM(e.semester)) = LOWER(TRIM(ep.semester))
                        ) AS has_evaluations
                 FROM evaluation_periods ep
                 WHERE TRIM(ep.ay) = ? AND LOWER(TRIM(ep.semester)) = LOWER(?)
                 ORDER BY ep.id DESC LIMIT 1",
            );
        }
        if ($currentPeriodStmt) {
            $currentPeriodStmt->bind_param(
                "ss",
                $currentAcademicYear,
                $currentSemester,
            );
            $currentPeriodStmt->execute();
            $currentPeriod = $currentPeriodStmt->get_result()->fetch_assoc();
            $currentPeriodStmt->close();
            if ($currentPeriod) {
                $isPastEndDate =
                    !empty($currentPeriod["end_date"]) &&
                    !empty($currentPeriod["end_time"]) &&
                    ($currentPeriod["end_date"] . " " . $currentPeriod["end_time"]) <=
                        date("Y-m-d H:i:s");
                if (intval($currentPeriod["is_completed"] ?? 0) === 1 || $isPastEndDate) {
                    $activePeriodStatus =
                        intval($currentPeriod["has_evaluations"] ?? 0) > 0
                            ? "done"
                            : "closed";
                }
                if (
                    $currentPeriod &&
                    $activePeriodStatus === "closed" &&
                    intval($currentPeriod["is_completed"] ?? 0) !== 1 &&
                    !empty($currentPeriod["start_date"]) &&
                    !empty($currentPeriod["start_time"]) &&
                    !empty($currentPeriod["end_date"]) &&
                    !empty($currentPeriod["end_time"]) &&
                    ($currentPeriod["end_date"] . " " . $currentPeriod["end_time"]) >
                        date("Y-m-d H:i:s") &&
                    ($currentPeriod["start_date"] . " " . $currentPeriod["start_time"]) >
                        date("Y-m-d H:i:s")
                ) {
                    $activeStartDate = $currentPeriod["start_date"];
                    $activeStartTime = $currentPeriod["start_time"];
                    $activeEndDate = $currentPeriod["end_date"];
                    $activeEndTime = $currentPeriod["end_time"];
                    $activePeriodStatus = "scheduled";
                }
            }
        }
    }
    $evaluationOpen =
        $evaluationOpen && $activePeriodId > 0 && $activeInDuration;

    echo json_encode([
        "success" => true,
        "evaluation_open" => $evaluationOpen,
        "active_period_id" => $activePeriodId > 0 ? $activePeriodId : null,
        "active_period_name" => $activeName,
        "active_academic_year" => $activeAcademicYear,
        "active_semester" => $activeSemester,
        "active_start_date" => $activeStartDate ?? null,
        "active_start_time" => $activeStartTime ?? null,
        "active_end_date" => $activeEndDate ?? null,
        "active_end_time" => $activeEndTime ?? null,
        "active_period_status" => $activePeriodStatus,
        "current_academic_year" =>
            $currentAcademicYear !== "" ? $currentAcademicYear : null,
        "current_semester" => $currentSemester !== "" ? $currentSemester : null,
    ]);
    exit();
}

if ($action === "faculty_periods") {
    if (
        !isset($_SESSION["role"]) ||
        $_SESSION["role"] !== "faculty" ||
        !isset($_SESSION["id"])
    ) {
        echo json_encode(["success" => false, "message" => "Unauthorized"]);
        exit();
    }

    $facultyId = intval($_SESSION["id"]);
    $stmt = $conn->prepare("
        SELECT p.id, p.ay, p.semester, p.start_date, p.start_time,
               p.end_date, p.end_time,
               COUNT(DISTINCT e.id) AS response_count
        FROM evaluation_periods p
        INNER JOIN evaluations e
            ON e.faculty_id = ?
           AND (
                TRIM(e.academic_year) = TRIM(p.ay)
                AND LOWER(TRIM(e.semester)) = LOWER(TRIM(p.semester))
           )
        WHERE p.is_active = 0
        GROUP BY p.id, p.ay, p.semester, p.start_date, p.start_time,
                 p.end_date, p.end_time
        HAVING COUNT(DISTINCT e.id) > 0
        ORDER BY p.end_date DESC, p.id DESC
    ");
    $stmt->bind_param("i", $facultyId);
    $stmt->execute();
    $result = $stmt->get_result();
    $periods = [];
    while ($row = $result->fetch_assoc()) {
        $periods[] = [
            "id" => intval($row["id"]),
            "academic_year" => $row["ay"],
            "semester" => $row["semester"],
            "start_date" => $row["start_date"],
            "start_time" => $row["start_time"],
            "end_date" => $row["end_date"],
            "end_time" => $row["end_time"],
            "response_count" => intval($row["response_count"]),
        ];
    }
    $stmt->close();

    echo json_encode([
        "success" => true,
        "periods" => $periods,
        "default_period_id" => $periods[0]["id"] ?? null,
    ]);
    exit();
}

// Admin-only actions beyond this point.
requireAdmin();

if ($action === "list") {
    $res = $conn->query(
        "SELECT id, ay, semester, start_date, start_time, end_date, end_time,
                is_active, is_archived,
                (SELECT COUNT(*) FROM evaluations e
                 WHERE TRIM(e.academic_year) = TRIM(evaluation_periods.ay)
                   AND LOWER(TRIM(e.semester)) = LOWER(TRIM(evaluation_periods.semester))
                ) AS evaluation_count
         FROM evaluation_periods ORDER BY created_at DESC, id DESC",
    );
    $periods = [];
    if ($res) {
        $now = date("Y-m-d H:i:s");
        while ($row = $res->fetch_assoc()) {
            $startDate = $row["start_date"] ?? null;
            $endDate = $row["end_date"] ?? null;
            $startDateTime = ($startDate ?? "") . " " . ($row["start_time"] ?? "");
            $endDateTime = ($endDate ?? "") . " " . ($row["end_time"] ?? "");
            if (intval($row["is_archived"]) === 1) {
                $status = "archived";
            } elseif (
                empty($startDate) ||
                empty($endDate) ||
                empty($row["start_time"]) ||
                empty($row["end_time"])
            ) {
                $status = "setup";
            } elseif ($endDateTime <= $now) {
                $status = "expired";
            } elseif ($startDateTime > $now) {
                $status = "scheduled";
            } elseif (intval($row["is_active"]) === 1) {
                $status = "open";
            } else {
                $status = "ready";
            }

            $periods[] = [
                "id" => intval($row["id"]),
                "ay" => $row["ay"],
                "semester" => $row["semester"],
                "start_date" => $startDate,
                "start_time" => $row["start_time"],
                "end_date" => $endDate,
                "end_time" => $row["end_time"],
                "is_active" => intval($row["is_active"]) === 1,
                "is_archived" => intval($row["is_archived"]) === 1,
                "status" => $status,
                "evaluation_count" => intval($row["evaluation_count"] ?? 0),
            ];
        }
    }
    echo json_encode(["success" => true, "periods" => $periods]);
    exit();
}

$payload = json_decode(file_get_contents("php://input"), true);
if (!is_array($payload)) {
    $payload = [];
}

if ($action === "send_reports") {
    $periodId = intval($payload["id"] ?? 0);
    if ($periodId <= 0) {
        http_response_code(400);
        echo json_encode([
            "success" => false,
            "message" => "Invalid evaluation period.",
        ]);
        exit();
    }

    $periodStmt = $conn->prepare("
        SELECT ep.id, ep.ay, ep.semester
        FROM evaluation_periods ep
        WHERE ep.id = ?
          AND ep.is_active = 0
          AND NOT EXISTS (
              SELECT 1 FROM evaluation_settings es
              WHERE es.id = 1 AND es.evaluation_open = 1
          )
        LIMIT 1
    ");
    if (!$periodStmt) {
        http_response_code(500);
        echo json_encode([
            "success" => false,
            "message" => "Unable to prepare report resend request.",
        ]);
        exit();
    }
    $periodStmt->bind_param("i", $periodId);
    $periodStmt->execute();
    $period = $periodStmt->get_result()->fetch_assoc();
    $periodStmt->close();

    if (!$period) {
        http_response_code(409);
        echo json_encode([
            "success" => false,
            "message" =>
                "Only a closed evaluation period can have its reports sent.",
        ]);
        exit();
    }

    $evaluationCountStmt = $conn->prepare("
        SELECT COUNT(*) AS total
        FROM evaluations e
        INNER JOIN evaluation_periods ep ON ep.id = ?
          AND TRIM(e.academic_year) = TRIM(ep.ay)
          AND LOWER(TRIM(e.semester)) = LOWER(TRIM(ep.semester))
    ");
    $evaluationCountStmt->bind_param("i", $periodId);
    $evaluationCountStmt->execute();
    $evaluationCount = intval(
        $evaluationCountStmt->get_result()->fetch_assoc()["total"] ?? 0,
    );
    $evaluationCountStmt->close();
    if ($evaluationCount === 0) {
        http_response_code(409);
        echo json_encode([
            "success" => false,
            "message" => "Evaluation Period not started: No evaluations have been submitted yet.",
        ]);
        exit();
    }

    try {
        $result = handleExpiredPeriodClosing(
            $conn,
            intval($period["id"]),
            (string) $period["ay"],
            (string) $period["semester"],
            false,
        );
        echo json_encode(array_merge(["success" => true], $result));
    } catch (Throwable $e) {
        error_log(
            "Failed to resend evaluation reports for period $periodId: " .
                $e->getMessage(),
        );
        http_response_code(500);
        echo json_encode([
            "success" => false,
            "message" =>
                "Unable to generate or send the evaluation reports. Check the server error log.",
        ]);
    }
    exit();
}

if ($action === "set_dashboard_period") {
    $academicYear = trim((string) ($payload["academic_year"] ?? ""));
    $semester = trim((string) ($payload["semester"] ?? ""));

    if ($academicYear !== "" && !preg_match('/^\d{4}-\d{4}$/', $academicYear)) {
        echo json_encode([
            "success" => false,
            "message" => "Invalid academic year",
        ]);
        exit();
    }

    if (
        $semester !== "" &&
        !in_array($semester, ["1st Semester", "2nd Semester", "Summer"], true)
    ) {
        echo json_encode(["success" => false, "message" => "Invalid semester"]);
        exit();
    }

    $stmt = $conn->prepare("
        UPDATE evaluation_settings
        SET selected_ay = ?, selected_semester = ?, display_ay = ?, display_semester = ?
        WHERE id = 1
    ");
    $stmt->bind_param(
        "ssss",
        $academicYear,
        $semester,
        $academicYear,
        $semester,
    );
    $ok = $stmt->execute();
    $stmt->close();

    echo json_encode(["success" => $ok]);
    exit();
}

if ($action === "create") {
    $ay = trim((string) ($payload["ay"] ?? ""));
    $semester = trim((string) ($payload["semester"] ?? ""));
    $startDate = trim((string) ($payload["start_date"] ?? ""));
    $endDate = trim((string) ($payload["end_date"] ?? ""));
    $startTimeInput = trim((string) ($payload["start_time"] ?? ""));
    $endTimeInput = trim((string) ($payload["end_time"] ?? ""));

    if ($ay === "" || $semester === "") {
        echo json_encode(["success" => false, "message" => "Missing fields"]);
        exit();
    }

    if (!preg_match('/^\d{4}-\d{4}$/', $ay)) {
        echo json_encode([
            "success" => false,
            "message" => "Invalid academic year. Use YYYY-YYYY format.",
        ]);
        exit();
    }
    if (
        !in_array($semester, ["1st Semester", "2nd Semester", "Summer"], true)
    ) {
        echo json_encode(["success" => false, "message" => "Invalid semester"]);
        exit();
    }

    if (academicYearSemesterExists($conn, $ay, $semester)) {
        echo json_encode([
            "success" => false,
            "message" => "This academic year and semester already exists.",
        ]);
        exit();
    }

    // Academic-year creation may leave the schedule unset until it is edited.
    if (
        $startDate === "" &&
        $endDate === "" &&
        $startTimeInput === "" &&
        $endTimeInput === ""
    ) {
        // Insert with NULL dates - admin must set dates before activating
        $stmt = $conn->prepare(
            "INSERT INTO evaluation_periods (ay, semester, start_date, end_date, is_active) VALUES (?, ?, NULL, NULL, 0)",
        );
        $stmt->bind_param("ss", $ay, $semester);
        $ok = $stmt->execute();
        $newId = $stmt->insert_id;
        $stmt->close();

        echo json_encode(["success" => $ok, "id" => $newId]);
        exit();
    }

    $startTime = normalizePeriodTime($startTimeInput);
    $endTime = normalizePeriodTime($endTimeInput);
    if (
        !validPeriodDate($startDate) ||
        !validPeriodDate($endDate) ||
        $startTime === null ||
        $endTime === null
    ) {
        echo json_encode([
            "success" => false,
            "message" => "Enter valid start and end dates and times.",
        ]);
        exit();
    }
    $start = $startDate;
    $end = $endDate;
    $startDateTime = "$start $startTime";
    $endDateTime = "$end $endTime";

    if ($startDateTime >= $endDateTime) {
        echo json_encode([
            "success" => false,
            "message" => "End date and time must be later than the start date and time.",
        ]);
        exit();
    }
    if ($startDateTime < date("Y-m-d H:i:s")) {
        echo json_encode([
            "success" => false,
            "message" => "Start date and time cannot be in the past.",
        ]);
        exit();
    }

    $conflict = findPeriodMonthConflict($conn, $ay, $semester, $start, $end);
    if ($conflict !== null) {
        echo json_encode(["success" => false, "message" => $conflict]);
        exit();
    }

    $stmt = $conn->prepare(
        "INSERT INTO evaluation_periods
            (ay, semester, start_date, start_time, end_date, end_time, is_active)
         VALUES (?, ?, ?, ?, ?, ?, 0)",
    );
    $stmt->bind_param("ssssss", $ay, $semester, $start, $startTime, $end, $endTime);
    $ok = $stmt->execute();
    $newId = $stmt->insert_id;
    $stmt->close();

    echo json_encode(["success" => $ok, "id" => $newId]);
    exit();
}

if ($action === "update") {
    $id = intval($payload["id"] ?? 0);
    $ay = trim((string) ($payload["ay"] ?? ""));
    $semester = trim((string) ($payload["semester"] ?? ""));
    $startDate = trim((string) ($payload["start_date"] ?? ""));
    $endDate = trim((string) ($payload["end_date"] ?? ""));
    $startTimeInput = trim((string) ($payload["start_time"] ?? ""));
    $endTimeInput = trim((string) ($payload["end_time"] ?? ""));

    if ($id <= 0 || $ay === "" || $semester === "") {
        echo json_encode([
            "success" => false,
            "message" => "Missing required fields",
        ]);
        exit();
    }

    $archivedStmt = $conn->prepare(
        "SELECT is_archived, ay, semester, start_date, start_time, end_date, end_time
         FROM evaluation_periods WHERE id = ? LIMIT 1",
    );
    $archivedStmt->bind_param("i", $id);
    $archivedStmt->execute();
    $existingPeriod = $archivedStmt->get_result()->fetch_assoc();
    $archivedStmt->close();
    if (!$existingPeriod) {
        echo json_encode(["success" => false, "message" => "Period not found"]);
        exit();
    }
    if (intval($existingPeriod["is_archived"]) === 1) {
        echo json_encode([
            "success" => false,
            "message" => "Restore this academic year period before editing it.",
        ]);
        exit();
    }

    if (!preg_match('/^\d{4}-\d{4}$/', $ay)) {
        echo json_encode([
            "success" => false,
            "message" => "Invalid academic year. Use YYYY-YYYY format.",
        ]);
        exit();
    }
    if (
        !in_array($semester, ["1st Semester", "2nd Semester", "Summer"], true)
    ) {
        echo json_encode(["success" => false, "message" => "Invalid semester"]);
        exit();
    }

    if (academicYearSemesterExists($conn, $ay, $semester, $id)) {
        echo json_encode([
            "success" => false,
            "message" => "This academic year and semester already exists.",
        ]);
        exit();
    }

    // Academic-year edits omit schedule fields, so preserve the saved schedule.
    if ($startDate === "" && $endDate === "") {
        if ($startTimeInput !== "" || $endTimeInput !== "") {
            echo json_encode([
                "success" => false,
                "message" => "Enter both start and end dates with their times.",
            ]);
            exit();
        }
        if (
            empty($existingPeriod["start_date"]) ||
            empty($existingPeriod["end_date"])
        ) {
            $conn->begin_transaction();
            try {
                if (
                    trim((string) $existingPeriod["ay"]) !== $ay ||
                    strcasecmp(trim((string) $existingPeriod["semester"]), $semester) !== 0
                ) {
                    $evaluationStmt = $conn->prepare(
                        "UPDATE evaluations SET academic_year = ?, semester = ? WHERE TRIM(academic_year) = TRIM(?) AND LOWER(TRIM(semester)) = LOWER(TRIM(?))",
                    );
                    $oldAy = (string) $existingPeriod["ay"];
                    $oldSemester = (string) $existingPeriod["semester"];
                    $evaluationStmt->bind_param("ssss", $ay, $semester, $oldAy, $oldSemester);
                    if (!$evaluationStmt->execute()) {
                        throw new RuntimeException("Unable to update evaluations for this period.");
                    }
                    $evaluationStmt->close();
                }
                $stmt = $conn->prepare(
                    "UPDATE evaluation_periods SET ay = ?, semester = ? WHERE id = ?",
                );
                $stmt->bind_param("ssi", $ay, $semester, $id);
                $ok = $stmt->execute();
                $stmt->close();
                if (!$ok) {
                    throw new RuntimeException("Unable to update evaluation period.");
                }
                $conn->commit();
            } catch (Throwable $e) {
                $conn->rollback();
                $ok = false;
            }

            echo json_encode(["success" => $ok]);
            exit();
        }

        $startDate = $existingPeriod["start_date"];
        $endDate = $existingPeriod["end_date"];
        $startTimeInput = $existingPeriod["start_time"];
        $endTimeInput = $existingPeriod["end_time"];
    } elseif ($startDate === "" || $endDate === "") {
        echo json_encode([
            "success" => false,
            "message" => "Enter both start and end dates with their times.",
        ]);
        exit();
    } elseif ($startTimeInput === "" && $endTimeInput === "") {
        // Existing callers that only edit the academic-year label preserve times.
        $startTimeInput = $existingPeriod["start_time"];
        $endTimeInput = $existingPeriod["end_time"];
    } elseif ($startTimeInput === "" || $endTimeInput === "") {
        echo json_encode([
            "success" => false,
            "message" => "Enter both a start time and an end time.",
        ]);
        exit();
    }

    $startTime = normalizePeriodTime($startTimeInput);
    $endTime = normalizePeriodTime($endTimeInput);
    if (
        !validPeriodDate($startDate) ||
        !validPeriodDate($endDate) ||
        $startTime === null ||
        $endTime === null
    ) {
        echo json_encode([
            "success" => false,
            "message" => "Enter valid start and end dates and times.",
        ]);
        exit();
    }
    $start = $startDate;
    $end = $endDate;
    if ("$start $startTime" >= "$end $endTime") {
        echo json_encode([
            "success" => false,
            "message" => "End date and time must be later than the start date and time.",
        ]);
        exit();
    }

    $conflict = findPeriodMonthConflict(
        $conn,
        $ay,
        $semester,
        $start,
        $end,
        $id,
    );
    if ($conflict !== null) {
        echo json_encode(["success" => false, "message" => $conflict]);
        exit();
    }

    // Keep saved evaluations attached to the edited period's new label so
    // reports continue to find them after an academic year or semester change.
    $conn->begin_transaction();
    try {
        if (
            trim((string) $existingPeriod["ay"]) !== $ay ||
            strcasecmp(trim((string) $existingPeriod["semester"]), $semester) !== 0
        ) {
            $evaluationStmt = $conn->prepare(
                "UPDATE evaluations SET academic_year = ?, semester = ? WHERE TRIM(academic_year) = TRIM(?) AND LOWER(TRIM(semester)) = LOWER(TRIM(?))",
            );
            if (!$evaluationStmt) {
                throw new RuntimeException("Unable to prepare evaluation period update.");
            }
            $oldAy = (string) $existingPeriod["ay"];
            $oldSemester = (string) $existingPeriod["semester"];
            $evaluationStmt->bind_param("ssss", $ay, $semester, $oldAy, $oldSemester);
            if (!$evaluationStmt->execute()) {
                $evaluationStmt->close();
                throw new RuntimeException("Unable to update evaluations for this period.");
            }
            $evaluationStmt->close();
        }

        $stmt = $conn->prepare(
            "UPDATE evaluation_periods
             SET ay = ?, semester = ?, start_date = ?, start_time = ?,
                 end_date = ?, end_time = ?
             WHERE id = ?",
        );
        if (!$stmt) {
            throw new RuntimeException("Unable to prepare period update.");
        }
        $stmt->bind_param(
            "ssssssi",
            $ay,
            $semester,
            $start,
            $startTime,
            $end,
            $endTime,
            $id,
        );
        if (!$stmt->execute()) {
            $stmt->close();
            throw new RuntimeException("Unable to update evaluation period.");
        }
        $stmt->close();
        $conn->commit();
        $ok = true;
    } catch (Throwable $e) {
        $conn->rollback();
        echo json_encode([
            "success" => false,
            "message" => "Unable to update this period and its report records. The saved period and evaluations were left unchanged.",
        ]);
        exit();
    }

    echo json_encode(["success" => $ok]);
    exit();
}

if ($action === "archive") {
    $id = intval($payload["id"] ?? 0);
    $archived = intval($payload["archived"] ?? 1) === 1 ? 1 : 0;
    if ($id <= 0) {
        echo json_encode(["success" => false, "message" => "Invalid id"]);
        exit();
    }

    $periodStmt = $conn->prepare(
        "SELECT p.is_active, es.active_period_id
         FROM evaluation_periods p
         LEFT JOIN evaluation_settings es ON es.id = 1
         WHERE p.id = ? LIMIT 1",
    );
    $periodStmt->bind_param("i", $id);
    $periodStmt->execute();
    $period = $periodStmt->get_result()->fetch_assoc();
    $periodStmt->close();
    if (!$period) {
        echo json_encode([
            "success" => false,
            "message" => "Academic year period not found.",
        ]);
        exit();
    }
    if (
        $archived &&
        (intval($period["is_active"]) === 1 ||
            intval($period["active_period_id"] ?? 0) === $id)
    ) {
        echo json_encode([
            "success" => false,
            "message" =>
                "Close the active evaluation period before archiving it.",
        ]);
        exit();
    }

    $archiveStmt = $conn->prepare(
        "UPDATE evaluation_periods SET is_archived = ? WHERE id = ?",
    );
    $archiveStmt->bind_param("ii", $archived, $id);
    $ok = $archiveStmt->execute();
    $archiveStmt->close();
    echo json_encode([
        "success" => $ok,
        "message" => $archived
            ? "Academic year period archived."
            : "Academic year period restored.",
    ]);
    exit();
}

if ($action === "delete") {
    $id = intval($payload["id"] ?? 0);
    if ($id <= 0) {
        echo json_encode(["success" => false, "message" => "Invalid id"]);
        exit();
    }

    $transactionStarted = false;
    try {
        $conn->begin_transaction();
        $transactionStarted = true;
        $periodStmt = $conn->prepare(
            "SELECT id, ay, semester FROM evaluation_periods WHERE id = ? FOR UPDATE",
        );
        $periodStmt->bind_param("i", $id);
        $periodStmt->execute();
        $period = $periodStmt->get_result()->fetch_assoc();
        $periodStmt->close();

        if (!$period) {
            $conn->rollback();
            echo json_encode([
                "success" => false,
                "message" => "Academic year period not found.",
            ]);
            exit();
        }

        $evaluationCount = 0;
        $evaluationStmt = $conn->prepare("SELECT COUNT(*) AS count FROM evaluations e INNER JOIN evaluation_periods ep ON ep.id = ? AND TRIM(e.academic_year) = TRIM(ep.ay) AND LOWER(TRIM(e.semester)) = LOWER(TRIM(ep.semester))");
        $evaluationStmt->bind_param("i", $id);
        $evaluationStmt->execute();
        $evaluationCount = intval($evaluationStmt->get_result()->fetch_assoc()["count"] ?? 0);
        $evaluationStmt->close();

        if ($evaluationCount > 0) {
            $conn->rollback();
            $transactionStarted = false;
            echo json_encode([
                "success" => false,
                "message" =>
                    "This academic year period has evaluation records. Archive it to preserve its history.",
            ]);
            exit();
        }

        $periodAy = (string) $period["ay"];
        $periodSemester = (string) $period["semester"];
        $clearSelectedPeriodStmt = $conn->prepare(
            "UPDATE evaluation_settings
             SET selected_ay = NULL, selected_semester = NULL
             WHERE id = 1
               AND TRIM(selected_ay) = TRIM(?)
               AND LOWER(TRIM(selected_semester)) = LOWER(TRIM(?))",
        );
        $clearSelectedPeriodStmt->bind_param("ss", $periodAy, $periodSemester);
        $clearSelectedPeriodStmt->execute();
        $clearSelectedPeriodStmt->close();

        $clearDisplayedPeriodStmt = $conn->prepare(
            "UPDATE evaluation_settings
             SET display_ay = NULL, display_semester = NULL
             WHERE id = 1
               AND TRIM(display_ay) = TRIM(?)
               AND LOWER(TRIM(display_semester)) = LOWER(TRIM(?))",
        );
        $clearDisplayedPeriodStmt->bind_param("ss", $periodAy, $periodSemester);
        $clearDisplayedPeriodStmt->execute();
        $clearDisplayedPeriodStmt->close();

        $settingsStmt = $conn->prepare(
            "UPDATE evaluation_settings
             SET evaluation_open = 0, active_period_id = NULL
             WHERE id = 1 AND active_period_id = ?",
        );
        $settingsStmt->bind_param("i", $id);
        $settingsStmt->execute();
        $settingsStmt->close();

        $deleteStmt = $conn->prepare(
            "DELETE FROM evaluation_periods WHERE id = ?",
        );
        $deleteStmt->bind_param("i", $id);
        $deleteStmt->execute();
        $deleted = $deleteStmt->affected_rows === 1;
        $deleteStmt->close();

        if (!$deleted) {
            throw new RuntimeException("Academic year period was not deleted.");
        }

        $conn->commit();
        $transactionStarted = false;
        echo json_encode(["success" => true]);
    } catch (Throwable $error) {
        if ($transactionStarted) {
            $conn->rollback();
        }
        error_log("Failed to delete academic year period {$id}: " . $error->getMessage());
        http_response_code(500);
        echo json_encode([
            "success" => false,
            "message" =>
                "Unable to delete this academic year period. Please try again or contact support.",
        ]);
    }
    exit();
}

if ($action === "set_active") {
    $id = intval($payload["id"] ?? 0);
    if ($id <= 0) {
        echo json_encode(["success" => false, "message" => "Invalid id"]);
        exit();
    }

    $periodStmt = $conn->prepare(
        "SELECT ay, semester, start_date, start_time, end_date, end_time, is_archived
         FROM evaluation_periods WHERE id = ? LIMIT 1",
    );
    $periodStmt->bind_param("i", $id);
    $periodStmt->execute();
    $period = $periodStmt->get_result()->fetch_assoc();
    $periodStmt->close();

    if (!$period) {
        echo json_encode(["success" => false, "message" => "Period not found"]);
        exit();
    }
    if (intval($period["is_archived"] ?? 0) === 1) {
        echo json_encode([
            "success" => false,
            "message" => "Archived periods cannot be activated. Restore it first.",
        ]);
        exit();
    }

    // Check if dates are set
    if (
        empty($period["start_date"]) ||
        empty($period["start_time"]) ||
        empty($period["end_date"]) ||
        empty($period["end_time"])
    ) {
        echo json_encode([
            "success" => false,
            "message" =>
                "Cannot activate a period without complete start and end dates and times.",
        ]);
        exit();
    }

    $now = date("Y-m-d H:i:s");
    $startDateTime = ($period["start_date"] ?? "") . " " . ($period["start_time"] ?? "");
    $endDateTime = ($period["end_date"] ?? "") . " " . ($period["end_time"] ?? "");
    if ($startDateTime > $now) {
        echo json_encode([
            "success" => false,
            "message" => "This period cannot be opened before its scheduled start time.",
        ]);
        exit();
    }

    if ($endDateTime <= $now) {
        echo json_encode([
            "success" => false,
            "message" =>
                "This evaluation period has ended and can no longer be activated.",
        ]);
        exit();
    }

    $conn->begin_transaction();
    try {
        $previousActiveStmt = $conn->prepare(
            "UPDATE evaluation_periods
             SET is_completed = 1
             WHERE is_active = 1 AND id <> ?",
        );
        $previousActiveStmt->bind_param("i", $id);
        $previousActiveStmt->execute();
        $previousActiveStmt->close();
        $deactivatePeriodsStmt = $conn->prepare(
            "UPDATE evaluation_periods SET is_active = 0 WHERE id <> ?",
        );
        $deactivatePeriodsStmt->bind_param("i", $id);
        $deactivatePeriodsStmt->execute();
        $deactivatePeriodsStmt->close();
        $stmt = $conn->prepare(
            "UPDATE evaluation_periods SET is_active = 1, is_completed = 0 WHERE id = ?",
        );
        $stmt->bind_param("i", $id);
        $stmt->execute();
        $stmt->close();

        // Activating a period also opens the evaluation for students in that period.
        $stmt2 = $conn->prepare(
            "UPDATE evaluation_settings
             SET evaluation_open = 1, active_period_id = ?,
                 selected_ay = ?, selected_semester = ?,
                 display_ay = ?, display_semester = ?
             WHERE id = 1",
        );
        $periodAy = (string) $period["ay"];
        $periodSemester = (string) $period["semester"];
        $stmt2->bind_param(
            "issss",
            $id,
            $periodAy,
            $periodSemester,
            $periodAy,
            $periodSemester,
        );
        $stmt2->execute();
        $stmt2->close();

        $conn->commit();

        echo json_encode([
            "success" => true,
            "message" => "Period activated and evaluation opened.",
            "notifications_queued" => true,
            "period_id" => $id,
        ]);
    } catch (Exception $e) {
        $conn->rollback();
        echo json_encode(["success" => false, "message" => $e->getMessage()]);
    }
    exit();
}

if ($action === "process_activation") {
    $id = intval($payload["id"] ?? 0);
    if ($id <= 0) {
        echo json_encode(["success" => false, "message" => "Invalid id"]);
        exit();
    }
    $stmt = $conn->prepare(
        "SELECT ay, semester FROM evaluation_periods WHERE id = ? LIMIT 1",
    );
    $stmt->bind_param("i", $id);
    $stmt->execute();
    $period = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$period) {
        echo json_encode(["success" => false, "message" => "Evaluation period not found"]);
        exit();
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    try {
        $notifyResult = sendEvaluationOpenNotifications(
            $conn,
            (string) $period["ay"],
            (string) $period["semester"],
        );
        echo json_encode([
            "success" => true,
            "notify_sent" => $notifyResult["sent"] ?? 0,
            "notify_failed" => $notifyResult["failed"] ?? 0,
            "students_sent" => $notifyResult["students_sent"] ?? 0,
            "students_failed" => $notifyResult["students_failed"] ?? 0,
            "faculty_sent" => $notifyResult["faculty_sent"] ?? 0,
            "faculty_failed" => $notifyResult["faculty_failed"] ?? 0,
            "notify_error" => $notifyResult["errors"][0] ?? "",
        ]);
    } catch (Throwable $error) {
        error_log("Opening email processing failed for period $id: " . $error->getMessage());
        http_response_code(500);
        echo json_encode([
            "success" => false,
            "message" => "Gmail notices could not be sent.",
        ]);
    }
    exit();
}

if ($action === "deactivate") {
    $activePeriod = null;
    // Turn off the active period and close evaluation.
    $conn->begin_transaction();
    try {
        $settingsResult = $conn->query(
            "SELECT active_period_id FROM evaluation_settings WHERE id = 1 FOR UPDATE",
        );
        $settings = $settingsResult ? $settingsResult->fetch_assoc() : null;
        $activePeriodId = intval($settings["active_period_id"] ?? 0);
        if ($activePeriodId > 0) {
            $periodStmt = $conn->prepare(
                "SELECT id, ay, semester FROM evaluation_periods WHERE id = ? LIMIT 1",
            );
            if (!$periodStmt) {
                throw new Exception(
                    "Unable to load the active evaluation period.",
                );
            }
            $periodStmt->bind_param("i", $activePeriodId);
            $periodStmt->execute();
            $activePeriod = $periodStmt->get_result()->fetch_assoc() ?: null;
            $periodStmt->close();
        }

        $conn->query(
            "UPDATE evaluation_periods SET is_active = 0, is_completed = 1 WHERE is_active = 1",
        );
        if ($activePeriod !== null) {
            $periodAy = (string) $activePeriod["ay"];
            $periodSemester = (string) $activePeriod["semester"];
            $settingsStmt = $conn->prepare(
                "UPDATE evaluation_settings
                 SET evaluation_open = 0, active_period_id = NULL,
                     selected_ay = ?, selected_semester = ?,
                     display_ay = ?, display_semester = ?
                 WHERE id = 1",
            );
            if (!$settingsStmt) {
                throw new Exception(
                    "Unable to preserve the closed evaluation period.",
                );
            }
            $settingsStmt->bind_param(
                "ssss",
                $periodAy,
                $periodSemester,
                $periodAy,
                $periodSemester,
            );
            $settingsStmt->execute();
            $settingsStmt->close();
        } else {
            $conn->query(
                "UPDATE evaluation_settings SET evaluation_open = 0, active_period_id = NULL WHERE id = 1",
            );
        }
        $conn->commit();

        // Return immediately; the admin page starts report work as soon as it
        // receives this confirmation.
        echo json_encode([
            "success" => true,
            "reports_queued" => $activePeriod !== null,
            "period_id" => intval($activePeriod["id"] ?? 0),
        ]);
    } catch (Exception $e) {
        $conn->rollback();
        echo json_encode(["success" => false, "message" => $e->getMessage()]);
    }
    exit();
}

if ($action === "process_closing") {
    $id = intval($payload["id"] ?? 0);
    if ($id <= 0) {
        echo json_encode(["success" => false, "message" => "Invalid id"]);
        exit();
    }
    $stmt = $conn->prepare(
        "SELECT ay, semester FROM evaluation_periods WHERE id = ? AND is_active = 0 LIMIT 1",
    );
    $stmt->bind_param("i", $id);
    $stmt->execute();
    $period = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$period) {
        echo json_encode(["success" => false, "message" => "Closed period not found"]);
        exit();
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    try {
        $summary = handleExpiredPeriodClosing(
            $conn,
            $id,
            (string) $period["ay"],
            (string) $period["semester"],
            true,
            false,
        );
        echo json_encode(array_merge(["success" => true], $summary));
    } catch (Throwable $e) {
        error_log("Evaluation period $id is closed, but report processing failed: " . $e->getMessage());
        http_response_code(500);
        echo json_encode(["success" => false, "message" => "Report processing failed"]);
    }
    exit();
}

if ($action === "set_open") {
    $open = intval($payload["open"] ?? 0) === 1 ? 1 : 0;

    // Only allow open if there is an active period.
    if ($open === 1) {
        $res = $conn->query("
            SELECT es.active_period_id, ep.start_date, ep.start_time,
                   ep.end_date, ep.end_time
            FROM evaluation_settings es
            LEFT JOIN evaluation_periods ep ON ep.id = es.active_period_id
            WHERE es.id = 1
            LIMIT 1
        ");
        $row = $res ? $res->fetch_assoc() : null;
        $activePeriodId = $row ? intval($row["active_period_id"] ?? 0) : 0;
        if ($activePeriodId <= 0) {
            echo json_encode([
                "success" => false,
                "message" => "No active period",
            ]);
            exit();
        }
        if (
            empty($row["start_date"]) ||
            empty($row["start_time"]) ||
            empty($row["end_date"]) ||
            empty($row["end_time"])
        ) {
            echo json_encode([
                "success" => false,
                "message" => "Period has no complete schedule.",
            ]);
            exit();
        }
        $now = date("Y-m-d H:i:s");
        $startDateTime = ($row["start_date"] ?? "") . " " . ($row["start_time"] ?? "");
        $endDateTime = ($row["end_date"] ?? "") . " " . ($row["end_time"] ?? "");
        if ($startDateTime > $now) {
            echo json_encode([
                "success" => false,
                "message" => "Period has not reached its scheduled start time.",
            ]);
            exit();
        }
        if ($endDateTime <= $now) {
            echo json_encode([
                "success" => false,
                "message" => "Period has already ended",
            ]);
            exit();
        }
    }

    $stmt = $conn->prepare(
        "UPDATE evaluation_settings SET evaluation_open = ? WHERE id = 1",
    );
    $stmt->bind_param("i", $open);
    $ok = $stmt->execute();
    $stmt->close();

    $notifySent = 0;
    $notifyFailed = 0;
    $notifyResult = [];
    if ($ok && $open === 1) {
        // Fetch the active period's AY and semester for the email
        $settingsRow = $conn
            ->query(
                "
            SELECT ep.ay, ep.semester
            FROM evaluation_settings es
            LEFT JOIN evaluation_periods ep ON ep.id = es.active_period_id
            WHERE es.id = 1 LIMIT 1
        ",
            )
            ->fetch_assoc();
        $notifyAy = $settingsRow["ay"] ?? "";
        $notifySemester = $settingsRow["semester"] ?? "";
        $notifyResult = sendEvaluationOpenNotifications(
            $conn,
            $notifyAy,
            $notifySemester,
        );
        $notifySent = $notifyResult["sent"] ?? 0;
        $notifyFailed = $notifyResult["failed"] ?? 0;
    }

    echo json_encode([
        "success" => $ok,
        "notify_sent" => $notifySent,
        "notify_failed" => $notifyFailed,
        "students_sent" => $notifyResult["students_sent"] ?? 0,
        "students_failed" => $notifyResult["students_failed"] ?? 0,
        "faculty_sent" => $notifyResult["faculty_sent"] ?? 0,
        "faculty_failed" => $notifyResult["faculty_failed"] ?? 0,
    ]);
    exit();
}

echo json_encode(["success" => false, "message" => "Unknown action"]);
?>
