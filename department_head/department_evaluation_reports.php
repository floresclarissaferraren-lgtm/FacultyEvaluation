<?php
require_once __DIR__ . "/../shared/security.php";
requireRole("department_head");
requireMethod("GET");
header("Content-Type: application/json");
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Pragma: no-cache");

require_once __DIR__ . "/../shared/connect.php";
require_once __DIR__ . "/../shared/evaluation_schema.php";
require_once __DIR__ . "/../shared/evaluation_privacy.php";
require_once __DIR__ . "/../shared/weighted_score_helper.php";

function departmentReportRatingLabel(float $score): string
{
    if ($score <= 0) {
        return "N/A";
    }
    if ($score >= 4.5) {
        return "Outstanding";
    }
    if ($score >= 3.5) {
        return "Very Good";
    }
    if ($score >= 2.5) {
        return "Good";
    }
    if ($score >= 1.5) {
        return "Fair";
    }
    return "Poor";
}

function departmentReportRatingClass(float $score): string
{
    if ($score <= 0) {
        return "na";
    }
    if ($score >= 4.5) {
        return "outstanding";
    }
    if ($score >= 3.5) {
        return "very-good";
    }
    if ($score >= 2.5) {
        return "good";
    }
    if ($score >= 1.5) {
        return "fair";
    }
    return "poor";
}

function departmentReportRedactFeedback(string $feedback, array $studentNames): string
{
    static $studentNamePattern = null;
    if ($studentNamePattern === null) {
        $names = array_values(array_unique(array_filter(
            array_map(
                static fn($name): string => trim((string) $name),
                $studentNames,
            ),
            static fn(string $name): bool => strlen($name) >= 3,
        )));
        usort($names, static fn(string $a, string $b): int => strlen($b) <=> strlen($a));
        $studentNamePattern = $names
            ? '/(?<![\p{L}\p{N}])(?:' .
                implode('|', array_map(
                    static fn(string $name): string => preg_quote($name, '/'),
                    $names,
                )) .
                ')(?![\p{L}\p{N}])/iu'
            : false;
    }

    $feedback = preg_replace(
        '/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i',
        "[redacted]",
        $feedback,
    ) ?? $feedback;
    $feedback = preg_replace('/\+?\d[\d\s().-]{7,}\d/', "[redacted]", $feedback) ?? $feedback;
    $feedback = preg_replace('/\b\d{6,}\b/', "[redacted]", $feedback) ?? $feedback;
    if ($studentNamePattern) {
        $feedback = preg_replace($studentNamePattern, "[redacted]", $feedback) ?? $feedback;
    }
    return trim($feedback);
}

function departmentReportSendError(
    mysqli $conn,
    int $status,
    string $message,
): never {
    http_response_code($status);
    echo json_encode(["success" => false, "message" => $message]);
    $conn->close();
    exit();
}

try {
    ensureEvaluationsSchema($conn);

    $departmentHeadId = (int) ($_SESSION["id"] ?? 0);
    $headStmt = $conn->prepare("
        SELECT COALESCE(
            NULLIF(TRIM(f.department), ''),
            NULLIF(TRIM(dh.department), ''),
            ''
        ) AS department
        FROM department_heads dh
        INNER JOIN add_faculties f ON f.id = dh.faculty_id
        WHERE f.id = ?
        LIMIT 1
    ");
    $headStmt->bind_param("i", $departmentHeadId);
    $headStmt->execute();
    $head = $headStmt->get_result()->fetch_assoc();
    $headStmt->close();

    $department = trim((string) ($head["department"] ?? ""));
    if ($department === "") {
        departmentReportSendError(
            $conn,
            403,
            "Department Head assignment or department is unavailable.",
        );
    }

    $action = trim((string) ($_GET["action"] ?? "results"));

    if ($action === "dashboard") {
        $facultyCountStmt = $conn->prepare("
            SELECT COUNT(*) AS total
            FROM add_faculties f
            LEFT JOIN department_heads member_dh ON member_dh.faculty_id = f.id
            WHERE COALESCE(NULLIF(TRIM(f.department), ''), NULLIF(TRIM(member_dh.department), ''), '') = ?
        ");
        $facultyCountStmt->bind_param("s", $department);
        $facultyCountStmt->execute();
        $facultyCount = (int) ($facultyCountStmt->get_result()->fetch_assoc()["total"] ?? 0);
        $facultyCountStmt->close();

        $periodStmt = $conn->prepare("
            SELECT ep.id, ep.ay, ep.semester
            FROM evaluation_periods ep
            WHERE ep.end_date IS NOT NULL
              AND (ep.end_date < CURDATE() OR ep.is_active = 0)
              AND EXISTS (
                  SELECT 1
                  FROM evaluations e
                  INNER JOIN add_faculties f ON f.id = e.faculty_id
                  LEFT JOIN department_heads member_dh ON member_dh.faculty_id = f.id
                  WHERE f.id <> ?
                    AND TRIM(e.academic_year) = TRIM(ep.ay)
                    AND LOWER(TRIM(e.semester)) = LOWER(TRIM(ep.semester))
                    AND COALESCE(NULLIF(TRIM(f.department), ''), NULLIF(TRIM(member_dh.department), ''), '') = ?
              )
            ORDER BY ep.end_date DESC, ep.id DESC
            LIMIT 1
        ");
        $periodStmt->bind_param("is", $departmentHeadId, $department);
        $periodStmt->execute();
        $closedPeriod = $periodStmt->get_result()->fetch_assoc();
        $periodStmt->close();

        $progressPeriodStmt = $conn->prepare("
            SELECT id, ay, semester, is_active, end_date
            FROM evaluation_periods
            WHERE is_active = 1
            ORDER BY id DESC
            LIMIT 1
        ");
        $progressPeriodStmt->execute();
        $progressPeriod = $progressPeriodStmt->get_result()->fetch_assoc();
        $progressPeriodStmt->close();
        if (!$progressPeriod) {
            $progressPeriod = $closedPeriod;
        }

        $reviewableFacultyStmt = $conn->prepare("
            SELECT COUNT(*) AS total
            FROM add_faculties f
            LEFT JOIN department_heads member_dh ON member_dh.faculty_id = f.id
            WHERE f.id <> ?
              AND COALESCE(NULLIF(TRIM(f.department), ''), NULLIF(TRIM(member_dh.department), ''), '') = ?
        ");
        $reviewableFacultyStmt->bind_param("is", $departmentHeadId, $department);
        $reviewableFacultyStmt->execute();
        $reviewableFacultyCount = (int) ($reviewableFacultyStmt->get_result()->fetch_assoc()["total"] ?? 0);
        $reviewableFacultyStmt->close();

        $completedCount = 0;
        $progressTotalResponses = 0;
        if ($progressPeriod) {
            $progressStmt = $conn->prepare("
                SELECT COUNT(DISTINCT e.faculty_id) AS completed,
                       COUNT(DISTINCT e.student_id) AS responses
                FROM evaluations e
                INNER JOIN add_faculties f ON f.id = e.faculty_id
                LEFT JOIN department_heads member_dh ON member_dh.faculty_id = f.id
                WHERE f.id <> ?
                  AND COALESCE(NULLIF(TRIM(f.department), ''), NULLIF(TRIM(member_dh.department), ''), '') = ?
                  AND TRIM(e.academic_year) = TRIM(?)
                  AND LOWER(TRIM(e.semester)) = LOWER(TRIM(?))
            ");
            $progressStmt->bind_param(
                "isss",
                $departmentHeadId,
                $department,
                $progressPeriod["ay"],
                $progressPeriod["semester"],
            );
            $progressStmt->execute();
            $progressRow = $progressStmt->get_result()->fetch_assoc();
            $progressStmt->close();
            $completedCount = (int) ($progressRow["completed"] ?? 0);
            $progressTotalResponses = (int) ($progressRow["responses"] ?? 0);
        }

        $facultyScores = [];
        $responseCount = 0;
        if ($closedPeriod) {
            $periodFacultyStmt = $conn->prepare("
                SELECT f.id, f.firstname, f.lastname, f.suffix,
                       COUNT(DISTINCT e.student_id) AS responses
                FROM evaluations e
                INNER JOIN add_faculties f ON f.id = e.faculty_id
                LEFT JOIN department_heads member_dh ON member_dh.faculty_id = f.id
                WHERE f.id <> ?
                  AND COALESCE(NULLIF(TRIM(f.department), ''), NULLIF(TRIM(member_dh.department), ''), '') = ?
                  AND TRIM(e.academic_year) = TRIM(?)
                  AND LOWER(TRIM(e.semester)) = LOWER(TRIM(?))
                GROUP BY f.id, f.firstname, f.lastname, f.suffix
                HAVING COUNT(DISTINCT e.student_id) >= " . EVALUATION_PRIVACY_MIN_RESPONDENTS . "
                ORDER BY f.lastname ASC, f.firstname ASC
            ");
            $periodFacultyStmt->bind_param(
                "isss",
                $departmentHeadId,
                $department,
                $closedPeriod["ay"],
                $closedPeriod["semester"],
            );
            $periodFacultyStmt->execute();
            $facultyResult = $periodFacultyStmt->get_result();
            while ($faculty = $facultyResult->fetch_assoc()) {
                $facultyId = (int) $faculty["id"];
                $responses = (int) $faculty["responses"];
                $score = $responses > 0
                    ? calcWeightedScore($conn, $facultyId, null, null, (int) $closedPeriod["id"])
                    : 0.0;
                if ($score <= 0) {
                    continue;
                }
                $name = trim(implode(" ", array_filter([
                    trim((string) ($faculty["firstname"] ?? "")),
                    trim((string) ($faculty["lastname"] ?? "")),
                    trim((string) ($faculty["suffix"] ?? "")),
                ])));
                $facultyScores[] = [
                    "id" => $facultyId,
                    "name" => $name,
                    "score" => $score,
                    "rating" => departmentReportRatingLabel($score),
                    "rating_class" => departmentReportRatingClass($score),
                    "responses" => $responses,
                ];
                $responseCount += $responses;
            }
            $periodFacultyStmt->close();
        }

        $overallScore = count($facultyScores) > 0
            ? round(array_sum(array_column($facultyScores, "score")) / count($facultyScores), 2)
            : 0.0;
        $ratingDistribution = array_fill_keys(
            ["Outstanding", "Very Good", "Good", "Fair", "Poor"],
            0,
        );
        $privacySuppressed = false;
        if ($closedPeriod) {
            $distributionStmt = $conn->prepare("
                SELECT
                    COUNT(DISTINCT e.student_id) AS respondents,
                    COUNT(*) AS total_submissions,
                    SUM(CASE WHEN e.overall_rating >= 4.5 THEN 1 ELSE 0 END) AS outstanding,
                    SUM(CASE WHEN e.overall_rating >= 3.5 AND e.overall_rating < 4.5 THEN 1 ELSE 0 END) AS very_good,
                    SUM(CASE WHEN e.overall_rating >= 2.5 AND e.overall_rating < 3.5 THEN 1 ELSE 0 END) AS good,
                    SUM(CASE WHEN e.overall_rating >= 1.5 AND e.overall_rating < 2.5 THEN 1 ELSE 0 END) AS fair,
                    SUM(CASE WHEN e.overall_rating > 0 AND e.overall_rating < 1.5 THEN 1 ELSE 0 END) AS poor
                FROM evaluations e
                INNER JOIN add_faculties f ON f.id = e.faculty_id
                LEFT JOIN department_heads member_dh ON member_dh.faculty_id = f.id
                WHERE f.id <> ?
                  AND COALESCE(NULLIF(TRIM(f.department), ''), NULLIF(TRIM(member_dh.department), ''), '') = ?
                  AND TRIM(e.academic_year) = TRIM(?)
                  AND LOWER(TRIM(e.semester)) = LOWER(TRIM(?))
                  AND e.overall_rating > 0
            ");
            $distributionStmt->bind_param(
                "isss",
                $departmentHeadId,
                $department,
                $closedPeriod["ay"],
                $closedPeriod["semester"],
            );
            $distributionStmt->execute();
            $distributionResult = $distributionStmt->get_result()->fetch_assoc();
            $privacySuppressed = !evaluationMeetsPrivacyThreshold(
                (int) ($distributionResult["respondents"] ?? 0),
            );
            if (!$privacySuppressed) {
                $responseCount = (int) ($distributionResult["total_submissions"] ?? 0);
                $ratingDistribution = [
                    "Outstanding" => (int) ($distributionResult["outstanding"] ?? 0),
                    "Very Good" => (int) ($distributionResult["very_good"] ?? 0),
                    "Good" => (int) ($distributionResult["good"] ?? 0),
                    "Fair" => (int) ($distributionResult["fair"] ?? 0),
                    "Poor" => (int) ($distributionResult["poor"] ?? 0),
                ];
            }
            $distributionStmt->close();
        }
        usort($facultyScores, static fn(array $a, array $b): int => $b["score"] <=> $a["score"]);

        echo json_encode([
            "success" => true,
            "data" => [
                "faculty_count" => $facultyCount,
                "overall_rating" => $overallScore,
                "period" => $closedPeriod
                    ? ["academic_year" => (string) $closedPeriod["ay"], "semester" => (string) $closedPeriod["semester"]]
                    : null,
                "response_count" => $responseCount,
                "privacy_suppressed" => $privacySuppressed,
                "progress" => [
                    "completed" => $completedCount,
                    "total" => $reviewableFacultyCount,
                    "responses" => $progressTotalResponses,
                    "period" => $progressPeriod
                        ? (string) $progressPeriod["ay"] . " · " . (string) $progressPeriod["semester"]
                        : null,
                ],
                "rating_distribution" => $ratingDistribution,
                "faculty_performance" => $facultyScores,
            ],
        ]);
        $conn->close();
        exit();
    }

    if ($action === "filters") {
        $filtersStmt = $conn->prepare("
            SELECT DISTINCT f.id, f.firstname, f.lastname, f.suffix,
                   s.id AS subject_id, s.subject_code, s.subject_desc,
                   ep.ay, ep.semester
            FROM evaluations e
            INNER JOIN add_faculties f ON f.id = e.faculty_id
            LEFT JOIN department_heads member_dh ON member_dh.faculty_id = f.id
            LEFT JOIN add_subjects s ON s.id = e.subject_id
            INNER JOIN evaluation_periods ep
                ON TRIM(ep.ay) = TRIM(e.academic_year)
               AND LOWER(TRIM(ep.semester)) = LOWER(TRIM(e.semester))
            WHERE f.id <> ?
              AND COALESCE(NULLIF(TRIM(f.department), ''), NULLIF(TRIM(member_dh.department), ''), '') = ?
              AND ep.end_date IS NOT NULL
              AND (ep.end_date < CURDATE() OR ep.is_active = 0)
            ORDER BY ep.ay DESC, ep.semester ASC, f.lastname ASC, s.subject_code ASC
        ");
        $filtersStmt->bind_param("is", $departmentHeadId, $department);
        $filtersStmt->execute();
        $filterRows = $filtersStmt->get_result();
        $facultyOptions = [];
        $subjectOptions = [];
        $years = [];
        $semesters = [];
        while ($row = $filterRows->fetch_assoc()) {
            $facultyId = (int) $row["id"];
            $facultyOptions[$facultyId] = [
                "id" => $facultyId,
                "name" => trim(implode(" ", array_filter([
                    trim((string) ($row["firstname"] ?? "")),
                    trim((string) ($row["lastname"] ?? "")),
                    trim((string) ($row["suffix"] ?? "")),
                ]))),
            ];
            if ($row["subject_id"] !== null) {
                $subjectId = (int) $row["subject_id"];
                $subjectOptions[$subjectId] = [
                    "id" => $subjectId,
                    "name" => trim((string) $row["subject_code"]) . " · " . trim((string) $row["subject_desc"]),
                ];
            }
            $years[(string) $row["ay"]] = (string) $row["ay"];
            $semesters[(string) $row["semester"]] = (string) $row["semester"];
        }
        $filtersStmt->close();

        $categoryStmt = $conn->prepare("
            SELECT DISTINCT c.id, c.category_name, c.section_number
            FROM add_categories c
            INNER JOIN add_questions q ON q.category_id = c.id
            INNER JOIN evaluation_answers ea ON ea.question_id = q.id
            INNER JOIN evaluations e ON e.id = ea.evaluation_id
            INNER JOIN add_faculties f ON f.id = e.faculty_id
            LEFT JOIN department_heads member_dh ON member_dh.faculty_id = f.id
            INNER JOIN evaluation_periods ep
                ON TRIM(ep.ay) = TRIM(e.academic_year)
               AND LOWER(TRIM(ep.semester)) = LOWER(TRIM(e.semester))
            WHERE f.id <> ?
              AND COALESCE(NULLIF(TRIM(f.department), ''), NULLIF(TRIM(member_dh.department), ''), '') = ?
              AND ep.end_date IS NOT NULL
              AND (ep.end_date < CURDATE() OR ep.is_active = 0)
            ORDER BY c.section_number ASC
        ");
        $categoryStmt->bind_param("is", $departmentHeadId, $department);
        $categoryStmt->execute();
        $categoryResult = $categoryStmt->get_result();
        $categories = [];
        while ($row = $categoryResult->fetch_assoc()) {
            $categories[] = ["id" => (int) $row["id"], "name" => (string) $row["category_name"]];
        }
        $categoryStmt->close();

        echo json_encode([
            "success" => true,
            "data" => [
                "faculty" => array_values($facultyOptions),
                "subjects" => array_values($subjectOptions),
                "categories" => $categories,
                "years" => array_values($years),
                "semesters" => array_values($semesters),
            ],
        ]);
        $conn->close();
        exit();
    }

    if ($action === "periods") {
        $periodStmt = $conn->prepare("
            SELECT ep.id, ep.ay, ep.semester
            FROM evaluation_periods ep
            WHERE ep.end_date IS NOT NULL
              AND (ep.end_date < CURDATE() OR ep.is_active = 0)
              AND EXISTS (
                  SELECT 1
                  FROM evaluations e
                  INNER JOIN add_faculties f ON f.id = e.faculty_id
                  LEFT JOIN department_heads member_dh
                    ON member_dh.faculty_id = f.id
                  WHERE TRIM(e.academic_year) = TRIM(ep.ay)
                    AND f.id <> ?
                    AND LOWER(TRIM(e.semester)) = LOWER(TRIM(ep.semester))
                    AND COALESCE(
                        NULLIF(TRIM(f.department), ''),
                        NULLIF(TRIM(member_dh.department), ''),
                        ''
                    ) = ?
              )
            ORDER BY ep.ay DESC, ep.semester ASC, ep.id DESC
        ");
        $periodStmt->bind_param("is", $departmentHeadId, $department);
        $periodStmt->execute();
        $periodResult = $periodStmt->get_result();
        $periods = [];
        while ($period = $periodResult->fetch_assoc()) {
            $periods[] = [
                "id" => (int) $period["id"],
                "academic_year" => (string) $period["ay"],
                "semester" => (string) $period["semester"],
            ];
        }
        $periodStmt->close();

        echo json_encode(["success" => true, "periods" => $periods]);
        $conn->close();
        exit();
    }

    if ($action === "results") {
        $academicYear = trim((string) ($_GET["academic_year"] ?? ""));
        $semester = trim((string) ($_GET["semester"] ?? ""));
        $facultyFilter = filter_var($_GET["faculty_id"] ?? 0, FILTER_VALIDATE_INT);
        $subjectFilter = filter_var($_GET["subject_id"] ?? 0, FILTER_VALIDATE_INT);
        $categoryFilter = filter_var($_GET["category_id"] ?? 0, FILTER_VALIDATE_INT);
        $ratingFilter = trim((string) ($_GET["rating"] ?? ""));
        $where = [
            "ep.end_date IS NOT NULL",
            "(ep.end_date < CURDATE() OR ep.is_active = 0)",
            "f.id <> ?",
            "COALESCE(
                NULLIF(TRIM(f.department), ''),
                NULLIF(TRIM(member_dh.department), ''),
                ''
            ) = ?",
        ];
        $params = [$departmentHeadId, $department];
        $types = "is";

        if ($academicYear !== "") {
            $where[] = "TRIM(ep.ay) = ?";
            $params[] = $academicYear;
            $types .= "s";
        }
        if ($semester !== "") {
            $where[] = "LOWER(TRIM(ep.semester)) = LOWER(?)";
            $params[] = $semester;
            $types .= "s";
        }
        if ($facultyFilter && $facultyFilter > 0) {
            $where[] = "f.id = ?";
            $params[] = $facultyFilter;
            $types .= "i";
        }
        if ($subjectFilter && $subjectFilter > 0) {
            $where[] = "e.subject_id = ?";
            $params[] = $subjectFilter;
            $types .= "i";
        }
        if ($categoryFilter && $categoryFilter > 0) {
            $where[] = "EXISTS (
                SELECT 1
                FROM evaluation_answers category_answer
                INNER JOIN add_questions category_question
                    ON category_question.id = category_answer.question_id
                WHERE category_answer.evaluation_id = e.id
                  AND category_question.category_id = ?
            )";
            $params[] = $categoryFilter;
            $types .= "i";
        }

        $query = "
            SELECT
                f.id,
                f.faculty_id,
                f.firstname,
                f.lastname,
                f.suffix,
                ep.id AS period_id,
                ep.ay AS academic_year,
                ep.semester,
                GROUP_CONCAT(DISTINCT CONCAT(s.subject_code, ' · ', s.subject_desc) SEPARATOR ', ') AS subjects,
                COUNT(DISTINCT e.student_id) AS total_responses
            FROM evaluations e
            INNER JOIN add_faculties f ON f.id = e.faculty_id
            LEFT JOIN add_subjects s ON s.id = e.subject_id
            LEFT JOIN department_heads member_dh
                ON member_dh.faculty_id = f.id
            INNER JOIN evaluation_periods ep
                ON TRIM(ep.ay) = TRIM(e.academic_year)
               AND LOWER(TRIM(ep.semester)) = LOWER(TRIM(e.semester))
            WHERE " .
            implode(" AND ", $where) .
            "
            GROUP BY
                f.id, f.faculty_id, f.firstname, f.lastname, f.suffix,
                ep.id, ep.ay, ep.semester
            HAVING COUNT(DISTINCT e.student_id) >= " . EVALUATION_PRIVACY_MIN_RESPONDENTS . "
            ORDER BY ep.ay DESC, ep.semester ASC, f.lastname ASC, f.firstname ASC
        ";
        $stmt = $conn->prepare($query);
        bindDynamicParams($stmt, $types, $params);
        $stmt->execute();
        $result = $stmt->get_result();
        $reports = [];
        $selectedCategoryName = "";
        if ($categoryFilter && $categoryFilter > 0) {
            $categoryNameStmt = $conn->prepare("SELECT category_name FROM add_categories WHERE id = ? LIMIT 1");
            $categoryNameStmt->bind_param("i", $categoryFilter);
            $categoryNameStmt->execute();
            $selectedCategoryName = (string) ($categoryNameStmt->get_result()->fetch_assoc()["category_name"] ?? "");
            $categoryNameStmt->close();
        }

        while ($row = $result->fetch_assoc()) {
            $facultyId = (int) $row["id"];
            $periodId = (int) $row["period_id"];
            $responses = (int) $row["total_responses"];
            $score = 0.0;
            if ($responses > 0) {
                if ($categoryFilter && $categoryFilter > 0) {
                    $categories = getCategoryStats(
                        $conn,
                        $facultyId,
                        $subjectFilter && $subjectFilter > 0 ? $subjectFilter : null,
                        null,
                        $periodId,
                    );
                    foreach ($categories as $category) {
                        if ((int) $category["cat_id"] === $categoryFilter) {
                            $score = (float) $category["avg_rating"];
                            break;
                        }
                    }
                } else {
                    $score = calcWeightedScore(
                        $conn,
                        $facultyId,
                        $subjectFilter && $subjectFilter > 0 ? $subjectFilter : null,
                        null,
                        $periodId,
                    );
                }
            }
            $ratingClass = departmentReportRatingClass($score);
            if ($ratingFilter !== "" && $ratingFilter !== $ratingClass) {
                continue;
            }
            $name = trim(
                implode(
                    " ",
                    array_filter([
                        trim((string) ($row["firstname"] ?? "")),
                        trim((string) ($row["lastname"] ?? "")),
                        trim((string) ($row["suffix"] ?? "")),
                    ]),
                ),
            );

            $reports[] = [
                "id" => $facultyId,
                "faculty_id" => (string) ($row["faculty_id"] ?? ""),
                "name" => $name,
                "period_id" => $periodId,
                "academic_year" => (string) $row["academic_year"],
                "semester" => (string) $row["semester"],
                "subject" => (string) ($row["subjects"] ?? ""),
                "category" => $selectedCategoryName,
                "average_score" => $score,
                "percentage_score" => round(($score / 5) * 100, 2),
                "total_responses" => $responses,
                "rating" => departmentReportRatingLabel($score),
                "rating_class" => departmentReportRatingClass($score),
            ];
        }
        $stmt->close();

        usort(
            $reports,
            static fn(array $a, array $b): int =>
                $b["average_score"] <=> $a["average_score"],
        );

        echo json_encode(["success" => true, "data" => $reports]);
        $conn->close();
        exit();
    }

    if ($action === "feedback") {
        $facultyFilter = filter_var($_GET["faculty_id"] ?? 0, FILTER_VALIDATE_INT);
        $subjectFilter = filter_var($_GET["subject_id"] ?? 0, FILTER_VALIDATE_INT);
        $academicYear = trim((string) ($_GET["academic_year"] ?? ""));
        $semester = trim((string) ($_GET["semester"] ?? ""));
        $where = [
            "f.id <> ?",
            "COALESCE(NULLIF(TRIM(f.department), ''), NULLIF(TRIM(member_dh.department), ''), '') = ?",
            "ep.end_date IS NOT NULL",
            "(ep.end_date < CURDATE() OR ep.is_active = 0)",
            "e.feedback IS NOT NULL",
            "TRIM(e.feedback) <> ''",
            "(
                SELECT COUNT(DISTINCT threshold_e.student_id)
                FROM evaluations threshold_e
                WHERE threshold_e.faculty_id = e.faculty_id
                  AND threshold_e.subject_id = e.subject_id
                  AND TRIM(threshold_e.academic_year) = TRIM(e.academic_year)
                  AND LOWER(TRIM(threshold_e.semester)) = LOWER(TRIM(e.semester))
            ) >= " . EVALUATION_PRIVACY_MIN_RESPONDENTS,
        ];
        $params = [$departmentHeadId, $department];
        $types = "is";
        if ($facultyFilter && $facultyFilter > 0) {
            $where[] = "f.id = ?";
            $params[] = $facultyFilter;
            $types .= "i";
        }
        if ($subjectFilter && $subjectFilter > 0) {
            $where[] = "e.subject_id = ?";
            $params[] = $subjectFilter;
            $types .= "i";
        }
        if ($academicYear !== "") {
            $where[] = "TRIM(ep.ay) = ?";
            $params[] = $academicYear;
            $types .= "s";
        }
        if ($semester !== "") {
            $where[] = "LOWER(TRIM(ep.semester)) = LOWER(?)";
            $params[] = $semester;
            $types .= "s";
        }

        $feedbackQuery = "
            SELECT e.feedback, e.overall_rating, f.firstname, f.lastname, f.suffix,
                   s.subject_code, s.subject_desc, ep.ay, ep.semester
            FROM evaluations e
            INNER JOIN add_faculties f ON f.id = e.faculty_id
            LEFT JOIN department_heads member_dh ON member_dh.faculty_id = f.id
            LEFT JOIN add_subjects s ON s.id = e.subject_id
            INNER JOIN evaluation_periods ep
                ON TRIM(ep.ay) = TRIM(e.academic_year)
               AND LOWER(TRIM(ep.semester)) = LOWER(TRIM(e.semester))
            WHERE " . implode(" AND ", $where) . "
            ORDER BY ep.ay DESC, ep.semester DESC, e.id DESC
            LIMIT 300
        ";
        $feedbackStmt = $conn->prepare($feedbackQuery);
        bindDynamicParams($feedbackStmt, $types, $params);
        $feedbackStmt->execute();
        $feedbackResult = $feedbackStmt->get_result();

        $studentNameResult = $conn->query("
            SELECT firstname, lastname, suffix
            FROM add_students
        ");
        $studentNames = [];
        while ($student = $studentNameResult->fetch_assoc()) {
            foreach (["firstname", "lastname", "suffix"] as $field) {
                $studentPart = trim((string) ($student[$field] ?? ""));
                if ($studentPart !== "") {
                    $studentNames[] = $studentPart;
                }
            }
            $fullName = trim(implode(" ", array_filter(array_map(
                static fn($field): string => trim((string) ($student[$field] ?? "")),
                ["firstname", "lastname", "suffix"],
            ))));
            if ($fullName !== "") $studentNames[] = $fullName;
        }

        $comments = [];
        while ($row = $feedbackResult->fetch_assoc()) {
            $comment = departmentReportRedactFeedback(
                (string) $row["feedback"],
                $studentNames,
            );
            if ($comment === "") {
                continue;
            }
            $name = trim(implode(" ", array_filter([
                trim((string) ($row["firstname"] ?? "")),
                trim((string) ($row["lastname"] ?? "")),
                trim((string) ($row["suffix"] ?? "")),
            ])));
            $score = (float) ($row["overall_rating"] ?? 0);
            $comments[] = [
                "comment" => $comment,
                "faculty" => $name,
                "subject" => trim((string) ($row["subject_code"] ?? "") . " · " . (string) ($row["subject_desc"] ?? ""), " ·"),
                "academic_year" => (string) $row["ay"],
                "semester" => (string) $row["semester"],
                "rating" => $score,
                "sentiment" => $score >= 4 ? "positive" : ($score <= 3 ? "improvement" : "neutral"),
            ];
        }
        $feedbackStmt->close();

        echo json_encode(["success" => true, "data" => $comments]);
        $conn->close();
        exit();
    }

    if ($action === "details") {
        $facultyId = filter_var(
            $_GET["faculty_id"] ?? 0,
            FILTER_VALIDATE_INT,
        );
        $periodId = filter_var(
            $_GET["period_id"] ?? 0,
            FILTER_VALIDATE_INT,
        );
        $subjectFilter = filter_var($_GET["subject_id"] ?? 0, FILTER_VALIDATE_INT);
        $categoryFilter = filter_var($_GET["category_id"] ?? 0, FILTER_VALIDATE_INT);
        if (!$facultyId || $facultyId < 1 || $facultyId === $departmentHeadId || !$periodId || $periodId < 1) {
            departmentReportSendError(
                $conn,
                400,
                "A valid faculty member and evaluation period are required.",
            );
        }

        $facultyStmt = $conn->prepare("
            SELECT
                f.id,
                f.faculty_id,
                f.firstname,
                f.lastname,
                f.suffix,
                COALESCE(
                    NULLIF(TRIM(f.department), ''),
                    NULLIF(TRIM(member_dh.department), ''),
                    ''
                ) AS department
            FROM add_faculties f
            LEFT JOIN department_heads member_dh
                ON member_dh.faculty_id = f.id
            WHERE f.id = ?
              AND f.id <> ?
              AND COALESCE(
                    NULLIF(TRIM(f.department), ''),
                    NULLIF(TRIM(member_dh.department), ''),
                    ''
                  ) = ?
            LIMIT 1
        ");
        $facultyStmt->bind_param("iis", $facultyId, $departmentHeadId, $department);
        $facultyStmt->execute();
        $faculty = $facultyStmt->get_result()->fetch_assoc();
        $facultyStmt->close();
        if (!$faculty) {
            departmentReportSendError(
                $conn,
                404,
                "No department evaluation report was found for this faculty member.",
            );
        }

        $periodStmt = $conn->prepare("
            SELECT ep.id, ep.ay, ep.semester
            FROM evaluation_periods ep
            WHERE ep.id = ?
              AND ep.end_date IS NOT NULL
              AND (ep.end_date < CURDATE() OR ep.is_active = 0)
              AND EXISTS (
                  SELECT 1
                  FROM evaluations e
                  WHERE e.faculty_id = ?
                    AND TRIM(e.academic_year) = TRIM(ep.ay)
                    AND LOWER(TRIM(e.semester)) = LOWER(TRIM(ep.semester))
              )
            LIMIT 1
        ");
        $periodStmt->bind_param("ii", $periodId, $facultyId);
        $periodStmt->execute();
        $period = $periodStmt->get_result()->fetch_assoc();
        $periodStmt->close();
        if (!$period) {
            departmentReportSendError(
                $conn,
                404,
                "No closed evaluation results were found for this period.",
            );
        }

        $responseStmt = $conn->prepare("
            SELECT COUNT(DISTINCT e.student_id) AS total_responses
            FROM evaluations e
            WHERE e.faculty_id = ?
              AND TRIM(e.academic_year) = TRIM(?)
              AND LOWER(TRIM(e.semester)) = LOWER(TRIM(?))
              " . ($subjectFilter && $subjectFilter > 0 ? "AND e.subject_id = ?" : "") . "
              " . ($categoryFilter && $categoryFilter > 0 ? "AND EXISTS (
                  SELECT 1
                  FROM evaluation_answers category_answer
                  INNER JOIN add_questions category_question
                      ON category_question.id = category_answer.question_id
                  WHERE category_answer.evaluation_id = e.id
                    AND category_question.category_id = ?
              )" : "") . "
        ");
        $responseTypes = "iss";
        $responseParams = [$facultyId, $period["ay"], $period["semester"]];
        if ($subjectFilter && $subjectFilter > 0) {
            $responseTypes .= "i";
            $responseParams[] = $subjectFilter;
        }
        if ($categoryFilter && $categoryFilter > 0) {
            $responseTypes .= "i";
            $responseParams[] = $categoryFilter;
        }
        bindDynamicParams($responseStmt, $responseTypes, $responseParams);
        $responseStmt->execute();
        $responseRow = $responseStmt->get_result()->fetch_assoc();
        $responseStmt->close();

        $responses = (int) ($responseRow["total_responses"] ?? 0);
        if (!evaluationMeetsPrivacyThreshold($responses)) {
            departmentReportSendError(
                $conn,
                404,
                "This evaluation report is not available until it meets the response privacy threshold.",
            );
        }
        $score = 0.0;
        if ($responses > 0) {
            if ($categoryFilter && $categoryFilter > 0) {
                $categoryStats = getCategoryStats(
                    $conn,
                    (int) $facultyId,
                    $subjectFilter && $subjectFilter > 0 ? $subjectFilter : null,
                    null,
                    (int) $periodId,
                );
                foreach ($categoryStats as $categoryStat) {
                    if ((int) $categoryStat["cat_id"] === $categoryFilter) {
                        $score = (float) $categoryStat["avg_rating"];
                        break;
                    }
                }
            } else {
                $score = calcWeightedScore(
                    $conn,
                    (int) $facultyId,
                    $subjectFilter && $subjectFilter > 0 ? $subjectFilter : null,
                    null,
                    (int) $periodId,
                );
            }
        }
        $categories = getCategoryStats(
            $conn,
            (int) $facultyId,
            $subjectFilter && $subjectFilter > 0 ? $subjectFilter : null,
            null,
            (int) $periodId,
        );
        if ($categoryFilter && $categoryFilter > 0) {
            $categories = array_values(array_filter(
                $categories,
                static fn(array $category): bool => (int) $category["cat_id"] === $categoryFilter,
            ));
        }

        foreach ($categories as &$category) {
            $categoryScore = (float) ($category["avg_rating"] ?? 0);
            $category["rating"] = departmentReportRatingLabel($categoryScore);
            $category["rating_class"] = departmentReportRatingClass(
                $categoryScore,
            );
        }
        unset($category);

        $name = trim(
            implode(
                " ",
                array_filter([
                    trim((string) ($faculty["firstname"] ?? "")),
                    trim((string) ($faculty["lastname"] ?? "")),
                    trim((string) ($faculty["suffix"] ?? "")),
                ]),
            ),
        );

        echo json_encode([
            "success" => true,
            "data" => [
                "id" => (int) $faculty["id"],
                "name" => $name,
                "faculty_id" => (string) ($faculty["faculty_id"] ?? ""),
                "academic_year" => (string) $period["ay"],
                "semester" => (string) $period["semester"],
                "overall_rating" => number_format($score, 2),
                "percentage_score" => number_format(($score / 5) * 100, 2),
                "total_responses" => $responses,
                "overall_status" => departmentReportRatingLabel($score),
                "overall_status_class" => departmentReportRatingClass($score),
                "categories" => $categories,
            ],
        ]);
        $conn->close();
        exit();
    }

    departmentReportSendError($conn, 400, "Invalid report action.");
} catch (Throwable $exception) {
    error_log(
        "Department evaluation report request failed: " .
            $exception->getMessage(),
    );
    http_response_code(500);
    echo json_encode([
        "success" => false,
        "message" => "Unable to load department evaluation reports.",
    ]);
    if (isset($conn) && $conn instanceof mysqli) {
        $conn->close();
    }
}
?>
