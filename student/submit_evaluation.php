<?php
ob_start();
ini_set("display_errors", "0");
require_once __DIR__ . "/../shared/security.php";
requireRole("student");
requireMethod("POST");
include_once __DIR__ . "/../shared/session_config.php";
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
header("Content-Type: application/json");
include __DIR__ . "/../shared/connect.php";
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
require_once __DIR__ . "/../shared/evaluation_schema.php";
require_once __DIR__ . "/../shared/evaluation_period_helper.php";
require_once __DIR__ . "/../shared/class_period_helper.php";
date_default_timezone_set("Asia/Manila");

function submitEvaluationResponse(array $payload, int $status = 200): never
{
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    http_response_code($status);
    header("Content-Type: application/json");
    echo json_encode($payload);
    exit();
}

set_exception_handler(static function (Throwable $e): void {
    error_log("submit_evaluation.php error: " . $e->getMessage());
    submitEvaluationResponse(
        [
            "success" => false,
            "message" => "Submission failed. Please try again.",
        ],
        500,
    );
});

// The role and CSRF checks are complete. Capture the student ID and release
// PHP's session lock before schema checks, database work, and period closing.
$student_id = intval($_SESSION["id"] ?? 0);
if ($student_id <= 0) {
    submitEvaluationResponse(
        ["success" => false, "message" => "Unauthorized"],
        403,
    );
}
session_write_close();

ensureEvaluationPeriodTables($conn);
ensureClassPeriodColumn($conn);
closeExpiredEvaluationPeriod($conn);
activateScheduledEvaluationPeriod($conn);
$settingsRes = $conn->query(
    "SELECT evaluation_open, active_period_id FROM evaluation_settings WHERE id = 1 LIMIT 1",
);
$settings = $settingsRes ? $settingsRes->fetch_assoc() : null;
$evaluationOpen = $settings
    ? intval($settings["evaluation_open"]) === 1
    : false;
$activePeriodId = $settings ? intval($settings["active_period_id"] ?? 0) : 0;
$now = date("Y-m-d H:i:s");
$evaluationUnavailableMessage = "Evaluation is closed";

if ($activePeriodId <= 0) {
    $displayPeriodResult = $conn->query(
        "SELECT display_ay, display_semester, selected_ay, selected_semester
         FROM evaluation_settings WHERE id = 1 LIMIT 1",
    );
    $displayPeriod = $displayPeriodResult
        ? $displayPeriodResult->fetch_assoc()
        : null;
    $displayYear = trim(
        (string) (($displayPeriod["display_ay"] ?? "") ?: ($displayPeriod["selected_ay"] ?? "")),
    );
    $displaySemester = trim(
        (string) (($displayPeriod["display_semester"] ?? "") ?: ($displayPeriod["selected_semester"] ?? "")),
    );
    if ($displayYear !== "" && $displaySemester !== "") {
        $doneStmt = $conn->prepare(
            "SELECT is_completed, end_date, end_time FROM evaluation_periods
             WHERE TRIM(ay) = ? AND LOWER(TRIM(semester)) = LOWER(?)
             ORDER BY id DESC LIMIT 1",
        );
        if ($doneStmt) {
            $doneStmt->bind_param("ss", $displayYear, $displaySemester);
            $doneStmt->execute();
            $displayedPeriod = $doneStmt->get_result()->fetch_assoc();
            $doneStmt->close();
            if (
                $displayedPeriod &&
                (intval($displayedPeriod["is_completed"] ?? 0) === 1 ||
                    (!empty($displayedPeriod["end_date"]) &&
                        !empty($displayedPeriod["end_time"]) &&
                        ($displayedPeriod["end_date"] . " " . $displayedPeriod["end_time"]) <=
                            $now))
            ) {
                $evaluationUnavailableMessage = "Evaluation is done";
            }
        }
    }
}

if ($evaluationOpen && $activePeriodId > 0) {
    $periodStmt = $conn->prepare(
        "SELECT ay, semester, start_date, start_time, end_date, end_time
         FROM evaluation_periods WHERE id = ? LIMIT 1",
    );
    $periodStmt->bind_param("i", $activePeriodId);
    $periodStmt->execute();
    $period = $periodStmt->get_result()->fetch_assoc();
    $periodStmt->close();
    $activeAcademicYear = trim((string) ($period["ay"] ?? ""));
    $activeSemester = trim((string) ($period["semester"] ?? ""));
    $startDateTime = ($period["start_date"] ?? "") . " " . ($period["start_time"] ?? "");
    $endDateTime = ($period["end_date"] ?? "") . " " . ($period["end_time"] ?? "");
    if (
        $period &&
        !empty($period["start_date"]) &&
        !empty($period["start_time"]) &&
        $startDateTime > $now
    ) {
        $evaluationOpen = false;
        $evaluationUnavailableMessage =
            "Evaluation has not started. It will be available starting " .
            $period["start_date"] .
            " at " .
            substr((string) $period["start_time"], 0, 5) .
            ".";
    } elseif (
        !$period ||
        empty($period["start_date"]) ||
        empty($period["start_time"]) ||
        empty($period["end_date"]) ||
        empty($period["end_time"]) ||
        $endDateTime <= $now
    ) {
        $evaluationOpen = false;
    }
}

if (!$evaluationOpen || $activePeriodId <= 0) {
    submitEvaluationResponse(
        ["success" => false, "message" => $evaluationUnavailableMessage],
        409,
    );
}

$payload = json_decode(file_get_contents("php://input"), true);

$studentStatusStmt = $conn->prepare(
    "SELECT status FROM add_students WHERE id = ? LIMIT 1",
);
$studentStatusStmt->bind_param("i", $student_id);
$studentStatusStmt->execute();
$studentStatusRow = $studentStatusStmt->get_result()->fetch_assoc();
$studentStatusStmt->close();

if (
    strtolower((string) ($studentStatusRow["status"] ?? "active")) !== "active"
) {
    submitEvaluationResponse(
        [
            "success" => false,
            "message" =>
                "Your account has been set to inactive by an admin. You cannot evaluate until your account is active again.",
        ],
        403,
    );
}

$faculty_id = intval($payload["faculty_id"] ?? 0);
$subject_id = intval($payload["subject_id"] ?? 0);
$class_id = intval($payload["class_id"] ?? 0);
$answers = $payload["answers"] ?? [];
$feedback = trim($payload["feedback"] ?? "");

if (
    $faculty_id <= 0 ||
    $subject_id <= 0 ||
    !is_array($answers) ||
    empty($answers)
) {
    submitEvaluationResponse(
        ["success" => false, "message" => "Invalid evaluation payload"],
        422,
    );
}

$facultyStatusStmt = $conn->prepare(
    "SELECT status FROM add_faculties WHERE id = ? LIMIT 1",
);
$facultyStatusStmt->bind_param("i", $faculty_id);
$facultyStatusStmt->execute();
$facultyStatusRow = $facultyStatusStmt->get_result()->fetch_assoc();
$facultyStatusStmt->close();

if (
    !$facultyStatusRow ||
    strtolower(trim((string) ($facultyStatusRow["status"] ?? "active"))) !==
        "active"
) {
    submitEvaluationResponse(
        [
            "success" => false,
            "message" =>
                "This faculty account is not active and cannot be evaluated.",
        ],
        403,
    );
}

$submittedQuestionIds = [];
foreach (array_keys($answers) as $answerKey) {
    if (preg_match('/^q_(\d+)$/', (string) $answerKey, $match)) {
        $submittedQuestionIds[] = intval($match[1]);
    }
}
$submittedQuestionIds = array_values(
    array_unique(
        array_filter($submittedQuestionIds, static fn($id) => $id > 0),
    ),
);
if (empty($submittedQuestionIds)) {
    submitEvaluationResponse(
        ["success" => false, "message" => "No valid questions submitted"],
        422,
    );
}

$questionCheck = $conn->query("SELECT id FROM add_questions");
$knownQuestionIds = [];
if ($questionCheck) {
    while ($questionRow = $questionCheck->fetch_assoc()) {
        $knownQuestionIds[] = intval($questionRow["id"]);
    }
}
if (count(array_diff($submittedQuestionIds, $knownQuestionIds)) > 0) {
    submitEvaluationResponse(
        [
            "success" => false,
            "message" => "Invalid evaluation question submitted",
        ],
        422,
    );
}

// Block feedback that contains bad words (server-side enforcement).
if ($feedback !== "") {
    $badWords = [
        "putangina",
        "puta",
        "tangina",
        "tang ina",
        "gago",
        "tanga",
        "bobo",
        "ulol",
        "tarantado",
        "inutil",
        "leche",
        "bwiset",
        "bwisit",
        "punyeta",
        "fuck you",
        "fuck",
        "shit",
        "bitch",
        "asshole",
        "dick",
        "cunt",
        "faggot",
        "nigger",
    ];
    $normalized =
        " " .
        preg_replace(
            "/\s+/",
            " ",
            trim(preg_replace("/[^a-z0-9]+/i", " ", strtolower($feedback))),
        ) .
        " ";
    foreach ($badWords as $w) {
        if (strpos($normalized, " " . $w . " ") !== false) {
            submitEvaluationResponse(
                ["success" => false, "message" => "Bad words is not allowed"],
                422,
            );
        }
    }
}

// Ensure evaluation tables exist.
ensureEvaluationsSchema($conn);

$conn->query("
    CREATE TABLE IF NOT EXISTS evaluation_answers (
        id INT(11) NOT NULL AUTO_INCREMENT PRIMARY KEY,
        evaluation_id INT(11) NOT NULL,
        question_id INT(11) NOT NULL,
        rating TINYINT(1) NOT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uniq_eval_question (evaluation_id, question_id),
        KEY idx_answer_eval (evaluation_id)
    )
");

// Validate and compute overall rating.
$sum = 0;
$count = 0;
$normalizedAnswers = [];
foreach ($answers as $key => $value) {
    if (!preg_match('/^q_(\d+)$/', (string) $key, $m)) {
        continue;
    }
    $question_id = intval($m[1]);
    $rating = intval($value);
    if ($question_id <= 0 || $rating < 1 || $rating > 5) {
        continue;
    }
    $normalizedAnswers[] = ["question_id" => $question_id, "rating" => $rating];
    $sum += $rating;
    $count++;
}

if ($count === 0) {
    submitEvaluationResponse(
        ["success" => false, "message" => "No valid answers found"],
        422,
    );
}

$assignmentValid = false;
if ($class_id > 0) {
    $assignmentStmt = $conn->prepare("
        SELECT cs.class_id
        FROM class_subjects cs
        LEFT JOIN student_subject_classes ssc
            ON ssc.student_id = ?
           AND ssc.subject_id = cs.subject_id
           AND ssc.class_id = cs.class_id
        LEFT JOIN add_students st ON st.id = ?
        LEFT JOIN add_classes ac
            ON ac.id = cs.class_id
           AND (ac.year_level = st.yearlevel OR ac.year_level = CONCAT(st.yearlevel, CASE st.yearlevel WHEN '1' THEN 'st Year' WHEN '2' THEN 'nd Year' WHEN '3' THEN 'rd Year' ELSE 'th Year' END))
           AND TRIM(UPPER(ac.block)) = TRIM(UPPER(st.section))
        LEFT JOIN evaluation_periods ep ON ep.id = ?
        LEFT JOIN add_subjects assigned_subject ON assigned_subject.id = cs.subject_id
        LEFT JOIN add_programs p ON p.id = ac.program_id
        WHERE cs.faculty_id = ?
          AND cs.subject_id = ?
          AND cs.class_id = ?
          AND LOWER(TRIM(ac.semester)) = LOWER(TRIM(ep.semester))
          AND LOWER(TRIM(assigned_subject.semester)) = LOWER(TRIM(ep.semester))
          AND (
              ssc.id IS NOT NULL
              OR (
                  ac.id IS NOT NULL
                  AND (
                      CAST(ac.program_id AS CHAR) = TRIM(st.program)
                      OR TRIM(p.program_code) = TRIM(st.program)
                      OR TRIM(p.program_name) = TRIM(st.program)
                  )
              )
          )
        LIMIT 1
    ");
    if ($assignmentStmt) {
        $assignmentStmt->bind_param(
            "iiiiii",
            $student_id,
            $student_id,
            $activePeriodId,
            $faculty_id,
            $subject_id,
            $class_id,
        );
        $assignmentStmt->execute();
        $assignmentValid = (bool) $assignmentStmt->get_result()->fetch_assoc();
        $assignmentStmt->close();
    }
} else {
    $assignmentStmt = $conn->prepare("
                SELECT cs.faculty_id
                FROM student_subject_classes ssc
                INNER JOIN add_classes ac ON ac.id = ssc.class_id
                INNER JOIN evaluation_periods ep ON ep.id = ?
                INNER JOIN add_subjects s ON s.id = ssc.subject_id
                INNER JOIN class_subjects cs ON cs.class_id = ac.id AND cs.subject_id = ssc.subject_id
                WHERE ssc.student_id = ?
                    AND ssc.subject_id = ?
                    AND cs.faculty_id = ?
                    AND LOWER(TRIM(ac.semester)) = LOWER(TRIM(ep.semester))
                    AND LOWER(TRIM(s.semester)) = LOWER(TRIM(ep.semester))
        LIMIT 1
    ");
    if ($assignmentStmt) {
        $assignmentStmt->bind_param(
            "iiii",
            $activePeriodId,
            $student_id,
            $subject_id,
            $faculty_id,
        );
        $assignmentStmt->execute();
        $assignmentValid = (bool) $assignmentStmt->get_result()->fetch_assoc();
        $assignmentStmt->close();
    }
}

if (!$assignmentValid) {
    submitEvaluationResponse(
        [
            "success" => false,
            "message" =>
                "This faculty-subject assignment is not available for your account",
        ],
        403,
    );
}

// Use weighted category scoring instead of a flat mean.
require_once __DIR__ . "/../shared/weighted_score_helper.php";
$overall = calcWeightedScoreFromAnswers($conn, $normalizedAnswers);
// Fallback to flat mean if weighted calculation returns 0 unexpectedly
if ($overall <= 0 && $count > 0) {
    $overall = round($sum / $count, 2);
}

$conn->begin_transaction();
try {
    // Upsert one response per student/faculty/subject/class.
    $upsert = $conn->prepare("
        INSERT INTO evaluations (student_id, faculty_id, subject_id, class_id, overall_rating, feedback, academic_year, semester)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE overall_rating = VALUES(overall_rating), feedback = VALUES(feedback)
    ");
    if (!$upsert) {
        throw new Exception("Unable to prepare evaluation");
    }
    $upsert->bind_param(
        "iiiidsss",
        $student_id,
        $faculty_id,
        $subject_id,
        $class_id,
        $overall,
        $feedback,
        $activeAcademicYear,
        $activeSemester,
    );
    if (!$upsert->execute()) {
        throw new Exception("Unable to save evaluation");
    }
    $upsert->close();

    $evalStmt = $conn->prepare(
        "SELECT id FROM evaluations WHERE student_id = ? AND faculty_id = ? AND subject_id = ? AND class_id = ? AND academic_year = ? AND semester = ? LIMIT 1",
    );
    $evalStmt->bind_param(
        "iiiiss",
        $student_id,
        $faculty_id,
        $subject_id,
        $class_id,
        $activeAcademicYear,
        $activeSemester,
    );
    $evalStmt->execute();
    $evalRes = $evalStmt->get_result();
    $evalRow = $evalRes->fetch_assoc();
    $evalStmt->close();

    if (!$evalRow) {
        throw new Exception("Failed to resolve evaluation ID");
    }
    $evaluation_id = intval($evalRow["id"]);

    $del = $conn->prepare(
        "DELETE FROM evaluation_answers WHERE evaluation_id = ?",
    );
    if (!$del) {
        throw new Exception("Unable to prepare evaluation answers");
    }
    $del->bind_param("i", $evaluation_id);
    if (!$del->execute()) {
        throw new Exception("Unable to replace evaluation answers");
    }
    $del->close();

    $ins = $conn->prepare(
        "INSERT INTO evaluation_answers (evaluation_id, question_id, rating) VALUES (?, ?, ?)",
    );
    if (!$ins) {
        throw new Exception("Unable to prepare evaluation answers");
    }
    foreach ($normalizedAnswers as $row) {
        $qid = $row["question_id"];
        $rt = $row["rating"];
        $ins->bind_param("iii", $evaluation_id, $qid, $rt);
        if (!$ins->execute()) {
            throw new Exception("Unable to save evaluation answers");
        }
    }
    $ins->close();

    $conn->commit();
    submitEvaluationResponse([
        "success" => true,
        "message" => "Evaluation submitted successfully",
        "overall_rating" => $overall,
    ]);
} catch (Exception $e) {
    $conn->rollback();
    submitEvaluationResponse(
        [
            "success" => false,
            "message" => "Submission failed: " . $e->getMessage(),
        ],
        500,
    );
}
