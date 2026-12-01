<?php
require_once __DIR__ . "/../shared/security.php";
requireDashboardRole("department_head");
require_once __DIR__ . "/../shared/connect.php";

$facultyId = (int) $_SESSION["id"];
$assignmentStmt = $conn->prepare("
    SELECT
        f.id,
        f.faculty_id,
        f.firstname,
        f.lastname,
        f.suffix,
        f.email,
        COALESCE(NULLIF(TRIM(f.department), ''), dh.department) AS department
    FROM department_heads dh
    INNER JOIN add_faculties f ON f.id = dh.faculty_id
    WHERE f.id = ?
    LIMIT 1
");
$assignmentStmt->bind_param("i", $facultyId);
$assignmentStmt->execute();
$departmentHead = $assignmentStmt->get_result()->fetch_assoc();
$assignmentStmt->close();

if (!$departmentHead) {
    $_SESSION["role"] = "faculty";
    rotateSessionSecurityState();
    header("Location: ../instructor/FacultyInstructor.php");
    exit();
}

$department = trim((string) ($departmentHead["department"] ?? ""));
$headName = trim(
    implode(
        " ",
        array_filter([
            trim((string) ($departmentHead["firstname"] ?? "")),
            trim((string) ($departmentHead["lastname"] ?? "")),
            trim((string) ($departmentHead["suffix"] ?? "")),
        ]),
    ),
);
$headEmail = (string) ($departmentHead["email"] ?? "");

function departmentHeadInitials(array $person): string
{
    $first = trim((string) ($person["firstname"] ?? ""));
    $last = trim((string) ($person["lastname"] ?? ""));
    return strtoupper(
        substr($first, 0, 1) . substr($last, 0, 1),
    );
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="csrf-token" content="<?= htmlspecialchars(csrfToken(), ENT_QUOTES, "UTF-8") ?>">
  <title>Department Head | Faculty Evaluation System</title>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600;700;800;900&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="../instructor/FacultyInstructor.css">
  <link rel="stylesheet" href="DepartmentHead.css?v=<?= filemtime(__DIR__ . '/DepartmentHead.css') ?>">
  <link rel="stylesheet" href="https://unpkg.com/@phosphor-icons/web@2.1.1/src/regular/style.css">
</head>
<body>
<header class="navbar">
  <div class="brand">
    <img src="../assets/images/schoollogo.png" alt="Logo" class="navbar-logo">
    <div class="brand-text">
      <span class="logo-text main-title">Faculty Evaluation System</span>
      <span class="logo-subtitle">INSTRUCTOR PORTAL</span>
    </div>
  </div>
  <div class="user-menu">
    <button type="button" class="instructor-box" aria-controls="dropdownMenu" aria-expanded="false" onclick="toggleDropdown()">
      <span class="instructor-account-icon" aria-hidden="true">
        <svg viewBox="0 0 24 24" focusable="false">
          <circle cx="12" cy="7" r="4" />
          <path d="M4 21a8 8 0 0 1 16 0v1H4z" />
        </svg>
      </span>
      <i class="ph ph-caret-down"></i>
    </button>
    <div class="dropdown-menu" id="dropdownMenu">
      <div class="dropdown-user-info">
        <div class="dropdown-avatar">
          <span class="dropdown-avatar-initials"><?= htmlspecialchars(
              departmentHeadInitials($departmentHead),
              ENT_QUOTES,
              "UTF-8",
          ) ?></span>
        </div>
        <div class="dropdown-user-details">
          <div class="dropdown-user-name"><?= htmlspecialchars($headName, ENT_QUOTES, "UTF-8") ?></div>
          <div class="dropdown-user-email"><?= htmlspecialchars($headEmail, ENT_QUOTES, "UTF-8") ?></div>
        </div>
      </div>
      <hr class="dropdown-divider">
      <section class="role-switcher" aria-label="Switch role">
        <div class="role-switcher-heading">
          <span>SWITCH ROLE</span>
          <span class="role-count">2 roles</span>
        </div>
        <div class="role-switcher-options">
          <form method="post" action="../shared/switch_dashboard_role.php">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrfToken(), ENT_QUOTES, "UTF-8") ?>">
            <input type="hidden" name="role" value="faculty">
            <button type="submit" class="role-switcher-option">
              <span class="role-switcher-icon"><i class="ph ph-user"></i></span>
              <span class="role-switcher-copy">
                <strong>Faculty</strong>
                <small>Teaching workspace</small>
              </span>
            </button>
          </form>
          <div class="role-switcher-option is-active" aria-current="page">
            <span class="role-switcher-icon"><i class="ph ph-buildings"></i></span>
            <span class="role-switcher-copy">
              <strong>Department Head</strong>
              <small>Management workspace</small>
            </span>
            <i class="ph ph-check-circle role-switcher-check" aria-hidden="true"></i>
          </div>
        </div>
      </section>
      <hr class="dropdown-divider">
      <a class="logout-link" href="../shared/logout.php">
        <i class="ph ph-sign-out"></i> Logout
      </a>
    </div>
  </div>
</header>

<main class="content-container department-head-content">
  <section class="department-report-hero" aria-labelledby="departmentHeadPortalTitle">
    <p class="department-report-hero-label">Department Head Portal</p>
    <h1 id="departmentHeadPortalTitle"><?= htmlspecialchars(
        $department !== "" ? $department : "Not assigned",
        ENT_QUOTES,
        "UTF-8",
    ) ?></h1>
    <p class="department-report-hero-description">View department evaluation results.</p>
  </section>

  <section class="department-report-card" aria-labelledby="departmentReportTitle">
    <div class="department-report-header">
      <div>
        <h1 id="departmentReportTitle">Department Evaluation Results</h1>
      </div>
      <div class="department-report-filters">
        <label class="sr-only" for="departmentReportYear">Academic year</label>
        <select id="departmentReportYear">
          <option value="">Select academic year</option>
        </select>
        <label class="sr-only" for="departmentReportSemester">Semester</label>
        <select id="departmentReportSemester">
          <option value="">Select semester</option>
        </select>
      </div>
    </div>
    <div id="departmentReportNotice" class="department-report-notice" role="status" aria-live="polite">
      Loading closed evaluation periods...
    </div>

    <div class="department-report-table-wrap">
      <table class="department-report-table">
        <thead>
          <tr>
            <th>Faculty Name</th>
            <th>Academic Year / Semester</th>
            <th>Overall Rating</th>
            <th>Responses</th>
            <th>Status</th>
            <th>Action</th>
          </tr>
        </thead>
        <tbody id="departmentReportTableBody">
          <tr>
            <td colspan="6" class="department-report-empty">Loading department results...</td>
          </tr>
        </tbody>
      </table>
    </div>
  </section>
</main>

<div id="departmentReportDetailsModal" class="department-report-modal" hidden>
  <div class="department-report-modal-backdrop" data-close-department-report></div>
  <section class="department-report-modal-panel" role="dialog" aria-modal="true" aria-labelledby="departmentReportModalTitle">
    <header class="department-report-modal-header">
      <h2 id="departmentReportModalTitle">Evaluation Details</h2>
      <button type="button" class="department-report-modal-close" data-close-department-report aria-label="Close report details">
        <i class="ph ph-x" aria-hidden="true"></i>
      </button>
    </header>
    <div class="department-report-modal-content">
      <div class="department-report-faculty-info">
        <div id="departmentReportFacultyInitials" class="department-report-faculty-avatar" aria-hidden="true">FA</div>
        <div class="department-report-faculty-copy">
          <h3 id="departmentReportFacultyName">Loading...</h3>
          <p id="departmentReportFacultyMeta">Faculty ID: -</p>
          <p id="departmentReportFacultyPeriod"></p>
        </div>
      </div>
      <div class="department-report-summary">
        <div class="department-report-summary-card">
          <span class="department-report-summary-label">Overall Rating</span>
          <strong id="departmentDetailRating" class="department-report-summary-value">-</strong>
          <small>out of 5.00</small>
          <span id="departmentDetailPercentage" class="department-report-summary-percent">0%</span>
        </div>
        <div class="department-report-summary-card">
          <span class="department-report-summary-label">Student Respondents</span>
          <strong id="departmentDetailResponses" class="department-report-summary-value">-</strong>
          <small>students responded</small>
        </div>
        <div class="department-report-summary-card status-card">
          <span class="department-report-summary-label">Report Status</span>
          <strong id="departmentDetailStatus" class="department-report-summary-value department-report-status-pill na">-</strong>
          <small>performance indicator</small>
        </div>
      </div>

      <section class="department-report-category-section">
        <div class="department-report-category-heading">
          <div>
            <h3>Evaluation Categories</h3>
            <p>Category scores shown as percentages.</p>
          </div>
          <span id="departmentDetailCategoryCount" class="department-report-category-count">0 categories</span>
        </div>
        <div id="departmentDetailCategoryList" class="department-report-category-list">
          <span class="department-report-category-empty">Loading categories...</span>
        </div>
      </section>
    </div>
  </section>
</div>
<script src="DepartmentHead.js?v=<?= filemtime(__DIR__ . '/DepartmentHead.js') ?>"></script>
</body>
</html>
