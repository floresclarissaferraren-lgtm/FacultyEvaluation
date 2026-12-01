function toggleDropdown() {
  const menu = document.getElementById("dropdownMenu");
  const button = document.querySelector(".instructor-box");
  const isOpen = menu.classList.toggle("show");
  button.setAttribute("aria-expanded", String(isOpen));
}

document.addEventListener("click", (event) => {
  const menu = document.getElementById("dropdownMenu");
  const button = document.querySelector(".instructor-box");
  if (!menu.contains(event.target) && !button.contains(event.target)) {
    menu.classList.remove("show");
    button.setAttribute("aria-expanded", "false");
  }
});

const departmentReportApi = "department_evaluation_reports.php";
const departmentReportTableBody = document.getElementById(
  "departmentReportTableBody",
);
const departmentReportNotice = document.getElementById(
  "departmentReportNotice",
);
const departmentReportYear = document.getElementById("departmentReportYear");
const departmentReportSemester = document.getElementById(
  "departmentReportSemester",
);
const departmentReportModal = document.getElementById(
  "departmentReportDetailsModal",
);

function escapeReportText(value) {
  return String(value ?? "").replace(/[&<>"']/g, (character) => {
    const entities = {
      "&": "&amp;",
      "<": "&lt;",
      ">": "&gt;",
      '"': "&quot;",
      "'": "&#39;",
    };
    return entities[character];
  });
}

function isWithheldReportValue(value) {
  return /^(withheld|privacy protected)$/i.test(String(value ?? "").trim());
}

function normalizeReportRating(label, ratingClass) {
  const normalizedLabel = String(label ?? "").trim();
  const normalizedClass = String(ratingClass ?? "na")
    .trim()
    .toLowerCase();
  const validClasses = [
    "outstanding",
    "very-good",
    "good",
    "fair",
    "poor",
    "na",
  ];

  if (isWithheldReportValue(normalizedLabel)) {
    return { label: "N/A", className: "na" };
  }

  return {
    label: normalizedLabel || "N/A",
    className: validClasses.includes(normalizedClass)
      ? normalizedClass
      : "na",
  };
}

function reportInitials(name) {
  return String(name ?? "")
    .trim()
    .split(/\s+/)
    .filter(Boolean)
    .slice(0, 2)
    .map((part) => part.charAt(0).toUpperCase())
    .join("");
}

function showDepartmentReportError(message) {
  departmentReportNotice.textContent = message;
  departmentReportNotice.classList.add("is-error");
  departmentReportTableBody.innerHTML = `
    <tr><td colspan="6" class="department-report-empty">${escapeReportText(message)}</td></tr>
  `;
}

async function fetchDepartmentReport(params) {
  const response = await fetch(
    `${departmentReportApi}?${params.toString()}`,
    {
      cache: "no-store",
      credentials: "same-origin",
    },
  );
  const result = await response.json();
  if (!response.ok || !result.success) {
    throw new Error(result.message || "Unable to load department reports.");
  }
  return result;
}

async function loadDepartmentReportPeriods() {
  try {
    const result = await fetchDepartmentReport(
      new URLSearchParams({ action: "periods" }),
    );
    const periods = Array.isArray(result.periods) ? result.periods : [];
    const years = [...new Set(periods.map((period) => period.academic_year))];
    const semesters = [
      ...new Set(periods.map((period) => period.semester).filter(Boolean)),
    ];

    years.forEach((year) => {
      departmentReportYear.add(new Option(year, year));
    });
    semesters.forEach((semester) => {
      departmentReportSemester.add(new Option(semester, semester));
    });

    if (periods.length === 0) {
      departmentReportNotice.textContent =
        "No closed evaluation periods with department results are available.";
      departmentReportTableBody.innerHTML = `
        <tr><td colspan="6" class="department-report-empty">No department evaluation results are available for this period and filter.</td></tr>
      `;
      departmentReportYear.disabled = true;
      departmentReportSemester.disabled = true;
      return;
    }

    departmentReportNotice.textContent =
      "Showing closed evaluation results for your assigned department.";
    await loadDepartmentReportResults();
  } catch (error) {
    console.error("Unable to load department evaluation periods:", error);
    showDepartmentReportError(
      error.message || "Unable to load department evaluation periods.",
    );
  }
}

async function loadDepartmentReportResults() {
  departmentReportTableBody.innerHTML = `
    <tr><td colspan="6" class="department-report-empty">Loading department results...</td></tr>
  `;
  const params = new URLSearchParams({ action: "results" });
  if (departmentReportYear.value) {
    params.set("academic_year", departmentReportYear.value);
  }
  if (departmentReportSemester.value) {
    params.set("semester", departmentReportSemester.value);
  }

  try {
    const result = await fetchDepartmentReport(params);
    const reports = Array.isArray(result.data) ? result.data : [];
    if (reports.length === 0) {
      departmentReportTableBody.innerHTML = `
        <tr><td colspan="6" class="department-report-empty">No department evaluation results are available for this period and filter.</td></tr>
      `;
      return;
    }

    departmentReportTableBody.innerHTML = reports
      .map((report) => {
        const name = escapeReportText(report.name);
        const facultyCode = escapeReportText(report.faculty_id || "Faculty");
        const score = Number(report.average_score);
        const percentage = Number(report.percentage_score);
        const scoreText = Number.isFinite(score) && Number.isFinite(percentage)
          ? `${score.toFixed(2)} / 5.00 (${percentage.toFixed(1)}%)`
          : "0.00 / 5.00 (0.0%)";
        const rating = normalizeReportRating(report.rating, report.rating_class);
        const badgeClass = escapeReportText(rating.className);
        const badgeText = escapeReportText(rating.label);
        const responseText = isWithheldReportValue(report.total_responses)
          ? "0"
          : escapeReportText(report.total_responses ?? 0);

        return `
          <tr>
            <td>
              <div class="department-report-faculty">
                <span class="department-report-avatar" aria-hidden="true">${escapeReportText(reportInitials(report.name))}</span>
                <span class="department-report-faculty-details">
                  <strong>${name}</strong>
                  <small>${facultyCode}</small>
                </span>
              </div>
            </td>
            <td>
              <span class="department-report-period">
                <strong>${escapeReportText(report.academic_year)}</strong>
                <small>${escapeReportText(report.semester)}</small>
              </span>
            </td>
            <td><span class="department-report-rating">${scoreText}</span></td>
            <td>${responseText}</td>
            <td><span class="department-report-badge ${badgeClass}">${badgeText}</span></td>
            <td>
              <button
                type="button"
                class="department-report-action"
                data-view-department-report
                data-faculty-id="${escapeReportText(report.id)}"
                data-period-id="${escapeReportText(report.period_id)}"
                aria-label="View evaluation report for ${name}"
                title="View evaluation details"
              >
                <i class="ph ph-eye" aria-hidden="true"></i>
              </button>
            </td>
          </tr>
        `;
      })
      .join("");
  } catch (error) {
    console.error("Unable to load department evaluation results:", error);
    showDepartmentReportError(
      error.message || "Unable to load department evaluation results.",
    );
  }
}

function setReportDetailLoading(message) {
  document.getElementById("departmentReportFacultyInitials").textContent = "FA";
  document.getElementById("departmentReportFacultyName").textContent =
    "Loading...";
  document.getElementById("departmentReportFacultyMeta").textContent =
    "Faculty ID: -";
  document.getElementById("departmentReportFacultyPeriod").textContent = "";
  document.getElementById("departmentDetailRating").textContent = "-";
  document.getElementById("departmentDetailPercentage").textContent = "0%";
  document.getElementById("departmentDetailResponses").textContent = "-";
  document.getElementById("departmentDetailStatus").textContent = "-";
  document.getElementById("departmentDetailCategoryCount").textContent =
    "Loading...";
  document.getElementById("departmentDetailCategoryList").innerHTML = `
    <span class="department-report-category-empty">${escapeReportText(message)}</span>
  `;
}

async function showDepartmentReportDetails(facultyId, periodId) {
  departmentReportModal.hidden = false;
  setReportDetailLoading("Loading evaluation categories...");

  const params = new URLSearchParams({
    action: "details",
    faculty_id: String(facultyId),
    period_id: String(periodId),
  });

  try {
    const result = await fetchDepartmentReport(params);
    const report = result.data;
    document.getElementById("departmentReportFacultyInitials").textContent =
      reportInitials(report.name) || "FA";
    document.getElementById("departmentReportFacultyName").textContent =
      report.name || "Faculty";
    document.getElementById("departmentReportFacultyMeta").textContent =
      `Faculty ID: ${report.faculty_id || "-"}`;
    document.getElementById("departmentReportFacultyPeriod").textContent =
      `${report.academic_year} · ${report.semester}`;

    document.getElementById("departmentDetailRating").textContent =
      isWithheldReportValue(report.overall_rating)
        ? "0.00"
        : report.overall_rating || "0.00";
    const overallPercentage = Number(report.percentage_score) || 0;
    document.getElementById("departmentDetailPercentage").textContent =
      `${overallPercentage.toFixed(1)}%`;
    document.getElementById("departmentDetailResponses").textContent =
      isWithheldReportValue(report.total_responses)
        ? "0"
        : String(report.total_responses ?? 0);
    const overallStatus = normalizeReportRating(
      report.overall_status,
      report.overall_status_class,
    );
    const overallStatusElement = document.getElementById(
      "departmentDetailStatus",
    );
    overallStatusElement.textContent = overallStatus.label;
    overallStatusElement.className =
      `department-report-summary-value department-report-status-pill ${overallStatus.className}`;

    const categories = Array.isArray(report.categories)
      ? report.categories
      : [];
    document.getElementById("departmentDetailCategoryCount").textContent =
      `${categories.length} ${categories.length === 1 ? "category" : "categories"}`;

    if (categories.length === 0) {
      document.getElementById("departmentDetailCategoryList").innerHTML = `
        <span class="department-report-category-empty">No categories available</span>
      `;
      return;
    }

    const normalizedCategories = categories.map((category) => {
      const score = Number(category.avg_rating) || 0;
      const percentage = Math.min(100, Math.max(0, score * 20));
      const normalizedRating = normalizeReportRating(
        category.rating,
        category.rating_class,
      );
      const rating = escapeReportText(normalizedRating.label);
      const ratingClass = escapeReportText(normalizedRating.className);
      const name = escapeReportText(category.category_name);
      return {
        name,
        score,
        percentage,
        rating,
        ratingClass,
      };
    });

    document.getElementById("departmentDetailCategoryList").innerHTML =
      normalizedCategories
        .map(
          (category) => `
            <div class="department-report-category-pill ${category.ratingClass}">
              <span class="department-report-category-name">${category.name}</span>
              <span class="department-report-category-percent">${category.percentage.toFixed(0)}%</span>
              <span class="department-report-category-rating">${category.score.toFixed(2)} / 5.00</span>
              <span class="department-report-category-status">${category.rating}</span>
            </div>
          `,
        )
        .join("");
  } catch (error) {
    console.error("Unable to load department report details:", error);
    document.getElementById("departmentReportFacultyName").textContent =
      "Unable to load report";
    document.getElementById("departmentReportFacultyPeriod").textContent =
      error.message || "Unable to load report details.";
    document.getElementById("departmentDetailCategoryCount").textContent =
      "Unable to load";
    document.getElementById("departmentDetailCategoryList").innerHTML = `
      <span class="department-report-category-empty">${escapeReportText(error.message || "Unable to load report details.")}</span>
    `;
  }
}

function closeDepartmentReportDetails() {
  departmentReportModal.hidden = true;
}

departmentReportYear.addEventListener("change", loadDepartmentReportResults);
departmentReportSemester.addEventListener(
  "change",
  loadDepartmentReportResults,
);
departmentReportTableBody.addEventListener("click", (event) => {
  const button = event.target.closest("[data-view-department-report]");
  if (!button) return;
  showDepartmentReportDetails(
    button.dataset.facultyId,
    button.dataset.periodId,
  );
});
departmentReportModal
  .querySelectorAll("[data-close-department-report]")
  .forEach((element) => {
    element.addEventListener("click", closeDepartmentReportDetails);
  });
document.addEventListener("keydown", (event) => {
  if (event.key === "Escape" && !departmentReportModal.hidden) {
    closeDepartmentReportDetails();
  }
});

loadDepartmentReportPeriods();
