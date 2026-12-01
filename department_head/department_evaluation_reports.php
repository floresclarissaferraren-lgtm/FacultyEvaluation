<?php
require_once __DIR__ . "/../shared/security.php";
requireRole("department_head");
requireMethod("GET");
header("Content-Type: application/json");
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Pragma: no-cache");

require_once __DIR__ . "/../shared/connect.php";
require_once __DIR__ . "/../shared/evaluation_schema.php";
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
                    AND LOWER(TRIM(e.semester)) = LOWER(TRIM(ep.semester))
                    AND COALESCE(
                        NULLIF(TRIM(f.department), ''),
                        NULLIF(TRIM(member_dh.department), ''),
                        ''
                    ) = ?
              )
            ORDER BY ep.ay DESC, ep.semester ASC, ep.id DESC
        ");
        $periodStmt->bind_param("s", $department);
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
        $where = [
            "ep.end_date IS NOT NULL",
            "(ep.end_date < CURDATE() OR ep.is_active = 0)",
            "COALESCE(
                NULLIF(TRIM(f.department), ''),
                NULLIF(TRIM(member_dh.department), ''),
                ''
            ) = ?",
        ];
        $params = [$department];
        $types = "s";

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
                COUNT(DISTINCT e.student_id) AS total_responses
            FROM evaluations e
            INNER JOIN add_faculties f ON f.id = e.faculty_id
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
            ORDER BY ep.ay DESC, ep.semester ASC, f.lastname ASC, f.firstname ASC
        ";
        $stmt = $conn->prepare($query);
        bindDynamicParams($stmt, $types, $params);
        $stmt->execute();
        $result = $stmt->get_result();
        $reports = [];

        while ($row = $result->fetch_assoc()) {
            $facultyId = (int) $row["id"];
            $periodId = (int) $row["period_id"];
            $responses = (int) $row["total_responses"];
            $score =
                $responses > 0
                    ? calcWeightedScore(
                        $conn,
                        $facultyId,
                        null,
                        null,
                        $periodId,
                    )
                    : 0.0;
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

    if ($action === "details") {
        $facultyId = filter_var(
            $_GET["faculty_id"] ?? 0,
            FILTER_VALIDATE_INT,
        );
        $periodId = filter_var(
            $_GET["period_id"] ?? 0,
            FILTER_VALIDATE_INT,
        );
        if (!$facultyId || $facultyId < 1 || !$periodId || $periodId < 1) {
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
              AND COALESCE(
                    NULLIF(TRIM(f.department), ''),
                    NULLIF(TRIM(member_dh.department), ''),
                    ''
                  ) = ?
            LIMIT 1
        ");
        $facultyStmt->bind_param("is", $facultyId, $department);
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
        ");
        $responseStmt->bind_param(
            "iss",
            $facultyId,
            $period["ay"],
            $period["semester"],
        );
        $responseStmt->execute();
        $responseRow = $responseStmt->get_result()->fetch_assoc();
        $responseStmt->close();

        $responses = (int) ($responseRow["total_responses"] ?? 0);
        $score =
            $responses > 0
                ? calcWeightedScore(
                    $conn,
                    (int) $facultyId,
                    null,
                    null,
                    (int) $periodId,
                )
                : 0.0;
        $categories = getCategoryStats(
            $conn,
            (int) $facultyId,
            null,
            null,
            (int) $periodId,
        );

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
