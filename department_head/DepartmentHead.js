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
const departmentReportFaculty = document.getElementById("departmentReportFaculty");
const departmentReportSubject = document.getElementById("departmentReportSubject");
const departmentReportCategory = document.getElementById("departmentReportCategory");
const departmentReportRating = document.getElementById("departmentReportRating");
const departmentFeedbackList = document.getElementById("departmentFeedbackList");
const departmentFeedbackNotice = document.getElementById("departmentFeedbackNotice");
const departmentFeedbackFaculty = document.getElementById("departmentFeedbackFaculty");
const departmentFeedbackSubject = document.getElementById("departmentFeedbackSubject");
const departmentFeedbackYear = document.getElementById("departmentFeedbackYear");
const departmentFeedbackSemester = document.getElementById("departmentFeedbackSemester");
let departmentFeedbackLoaded = false;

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
    <tr><td colspan="7" class="department-report-empty">${escapeReportText(message)}</td></tr>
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

async function loadDepartmentReportFilters() {
  try {
    const result = await fetchDepartmentReport(
      new URLSearchParams({ action: "filters" }),
    );
    const data = result.data || {};
    (data.faculty || []).forEach((faculty) => {
      departmentReportFaculty.add(new Option(faculty.name, faculty.id));
      departmentFeedbackFaculty.add(new Option(faculty.name, faculty.id));
    });
    (data.subjects || []).forEach((subject) => {
      departmentReportSubject.add(new Option(subject.name, subject.id));
      departmentFeedbackSubject.add(new Option(subject.name, subject.id));
    });
    (data.years || []).forEach((year) => {
      departmentReportYear.add(new Option(year, year));
      departmentFeedbackYear.add(new Option(year, year));
    });
    (data.semesters || []).forEach((semester) => {
      departmentReportSemester.add(new Option(semester, semester));
      departmentFeedbackSemester.add(new Option(semester, semester));
    });
    (data.categories || []).forEach((category) => {
      departmentReportCategory.add(new Option(category.name, category.id));
    });

    if (!(data.years || []).length) {
      departmentReportNotice.textContent =
        "No finalized department reports are available yet. Scores require at least 5 student respondents.";
      departmentReportTableBody.innerHTML = `
        <tr><td colspan="7" class="department-report-empty">No finalized department reports are available yet. Scores require at least 5 student respondents.</td></tr>
      `;
    } else {
      departmentReportNotice.textContent =
        "Showing finalized reports for your assigned department. Scores require at least 5 student respondents.";
      await loadDepartmentReportResults();
    }
    await loadDepartmentDashboard();
    await loadDepartmentFeedback();
  } catch (error) {
    console.error("Unable to load Department Head workspace data:", error);
    showDepartmentReportError(
      error.message || "Unable to load Department Head workspace data.",
    );
  }
}

async function loadDepartmentReportResults() {
  departmentReportTableBody.innerHTML = `
    <tr><td colspan="7" class="department-report-empty">Loading department results...</td></tr>
  `;
  const params = new URLSearchParams({ action: "results" });
  if (departmentReportFaculty.value) {
    params.set("faculty_id", departmentReportFaculty.value);
  }
  if (departmentReportSubject.value) {
    params.set("subject_id", departmentReportSubject.value);
  }
  if (departmentReportCategory.value) {
    params.set("category_id", departmentReportCategory.value);
  }
  if (departmentReportRating.value) {
    params.set("rating", departmentReportRating.value);
  }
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
        <tr><td colspan="7" class="department-report-empty">No finalized report is available for these filters. Scores require at least 5 student respondents.</td></tr>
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
        const subjectText = escapeReportText(report.subject || "All subjects");
        const categoryText = escapeReportText(report.category || "All categories");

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
            <td><span class="department-report-period"><strong>${subjectText}</strong><small>${categoryText}</small></span></td>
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
                data-subject-id="${escapeReportText(departmentReportSubject.value)}"
                data-category-id="${escapeReportText(departmentReportCategory.value)}"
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

async function showDepartmentReportDetails(facultyId, periodId, subjectId = "", categoryId = "") {
  departmentReportModal.hidden = false;
  setReportDetailLoading("Loading evaluation categories...");

  const params = new URLSearchParams({
    action: "details",
    faculty_id: String(facultyId),
    period_id: String(periodId),
  });
  if (subjectId) params.set("subject_id", subjectId);
  if (categoryId) params.set("category_id", categoryId);

  try {
    const result = await fetchDepartmentReport(params);
    const report = result.data;
    document.getElementById("departmentReportFacultyInitials").textContent =
      reportInitials(report.name) || "FA";
    document.getElementById("departmentReportFacultyName").textContent =
      report.name || "Faculty";
    document.getElementById("departmentReportFacultyMeta").textContent =
      `Faculty ID: ${report.faculty_id || "-"}`;
    const reportContext = [`${report.academic_year} · ${report.semester}`];
    if (subjectId && departmentReportSubject.selectedOptions[0]) {
      reportContext.push(departmentReportSubject.selectedOptions[0].textContent);
    }
    if (categoryId && departmentReportCategory.selectedOptions[0]) {
      reportContext.push(departmentReportCategory.selectedOptions[0].textContent);
    }
    document.getElementById("departmentReportFacultyPeriod").textContent =
      reportContext.join(" · ");

    document.getElementById("departmentDetailRatingLabel").textContent =
      categoryId ? "Category rating" : subjectId ? "Subject rating" : "Overall rating";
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

async function loadDepartmentDashboard() {
  const params = new URLSearchParams({ action: "dashboard" });
  try {
    const result = await fetchDepartmentReport(params);
    const data = result.data || {};
    document.getElementById("departmentFacultyCount").textContent =
      Number(data.faculty_count || 0).toLocaleString();
    document.getElementById("departmentOverallRating").textContent =
      data.period && (data.faculty_performance || []).length
        ? Number(data.overall_rating || 0).toFixed(2)
        : "—";
    document.getElementById("departmentResponseCount").textContent =
      !data.period || data.privacy_suppressed
        ? "—"
        : Number(data.response_count || 0).toLocaleString();
    document.querySelector(".department-overview-stat:nth-child(4) small").textContent =
      !data.period
        ? "No finalized period available"
        : data.privacy_suppressed
          ? "Hidden until at least 5 students respond"
          : "In the selected finalized period";

    const progress = data.progress || {};
    const progressPercent = Number(progress.total) > 0
      ? Math.min(100, (Number(progress.completed || 0) / Number(progress.total)) * 100)
      : 0;
    document.getElementById("departmentProgressCount").textContent =
      `${Number(progress.completed || 0).toLocaleString()} / ${Number(progress.total || 0).toLocaleString()}`;
    document.getElementById("departmentProgressBar").style.width =
      `${progressPercent}%`;
    document.querySelector(".department-progress-track").setAttribute(
      "aria-valuenow",
      String(Math.round(progressPercent)),
    );
    document.getElementById("departmentProgressLabel").textContent =
      progress.period
        ? `Faculty with evaluations · ${progress.period}`
        : "No active evaluation period";
    document.getElementById("departmentOverviewPeriod").textContent =
      data.period
        ? `Finalized period: ${data.period.academic_year} · ${data.period.semester}`
        : "No finalized department results yet";

    const distribution = data.rating_distribution || {};
    const distributionEntries = [
      ["Outstanding", "outstanding"],
      ["Very Good", "very-good"],
      ["Good", "good"],
      ["Fair", "fair"],
      ["Poor", "poor"],
    ];
    const maxRatingCount = Math.max(
      1,
      ...distributionEntries.map(([label]) => Number(distribution[label] || 0)),
    );
    const hasRatingDistribution = distributionEntries.some(
      ([label]) => Number(distribution[label] || 0) > 0,
    );
    document.getElementById("departmentRatingDistribution").innerHTML =
      data.period && hasRatingDistribution
        ? distributionEntries.map(([label, className]) => {
            const count = Number(distribution[label] || 0);
            const width = Math.max(0, Math.min(100, (count / maxRatingCount) * 100));
            return `<div class="department-rating-row"><span>${label}</span><div class="department-rating-track"><span class="${className}" style="width:${width}%"></span></div><strong>${count}</strong></div>`;
          }).join("")
        : `<p class="department-chart-empty">${data.privacy_suppressed ? "Ratings are hidden until at least 5 students respond." : "No finalized student ratings are available."}</p>`;

    const faculty = Array.isArray(data.faculty_performance)
      ? data.faculty_performance
      : [];
    document.getElementById("departmentPerformanceComparison").innerHTML =
      faculty.length
        ? faculty.slice(0, 8).map((member) => {
            const score = Math.max(0, Math.min(5, Number(member.score) || 0));
            const rating = normalizeReportRating(member.rating, member.rating_class);
            return `<div class="department-performance-row"><div class="department-performance-name">${escapeReportText(member.name)}</div><div class="department-performance-track"><span class="${escapeReportText(rating.className)}" style="width:${(score / 5) * 100}%"></span></div><strong>${score.toFixed(2)}</strong></div>`;
          }).join("")
        : '<p class="department-chart-empty">No finalized faculty ratings are available.</p>';

    document.getElementById("departmentPerformanceTableBody").innerHTML =
      faculty.length
        ? faculty.map((member) => {
            const score = Number(member.score) || 0;
            const rating = normalizeReportRating(member.rating, member.rating_class);
            return `<tr><td><div class="department-report-faculty"><span class="department-report-avatar" aria-hidden="true">${escapeReportText(reportInitials(member.name))}</span><span class="department-report-faculty-details"><strong>${escapeReportText(member.name)}</strong><small>${Number(member.responses || 0).toLocaleString()} responses</small></span></div></td><td><span class="department-report-rating">${score.toFixed(2)} / 5.00</span></td><td><span class="department-report-badge ${escapeReportText(rating.className)}">${escapeReportText(rating.label)}</span></td><td>${escapeReportText(`${data.period.academic_year} · ${data.period.semester}`)}</td></tr>`;
          }).join("")
        : `<tr><td colspan="4" class="department-report-empty">${data.period ? "No finalized ratings are available." : "No finalized department results are available yet."}</td></tr>`;
  } catch (error) {
    console.error("Unable to load Department Head dashboard:", error);
    document.getElementById("departmentOverviewPeriod").textContent =
      error.message || "Unable to load department overview.";
    document.getElementById("departmentRatingDistribution").innerHTML =
      '<p class="department-chart-empty">Unable to load rating distribution.</p>';
    document.getElementById("departmentPerformanceComparison").innerHTML =
      '<p class="department-chart-empty">Unable to load faculty performance.</p>';
    document.getElementById("departmentPerformanceTableBody").innerHTML =
      '<tr><td colspan="4" class="department-report-empty">Unable to load faculty performance.</td></tr>';
  }
}

function feedbackFilterParams() {
  const params = new URLSearchParams({ action: "feedback" });
  if (departmentFeedbackFaculty.value) params.set("faculty_id", departmentFeedbackFaculty.value);
  if (departmentFeedbackSubject.value) params.set("subject_id", departmentFeedbackSubject.value);
  if (departmentFeedbackYear.value) params.set("academic_year", departmentFeedbackYear.value);
  if (departmentFeedbackSemester.value) params.set("semester", departmentFeedbackSemester.value);
  return params;
}

async function loadDepartmentFeedback() {
  departmentFeedbackNotice.textContent = "Loading anonymous feedback...";
  try {
    const result = await fetchDepartmentReport(feedbackFilterParams());
    const comments = Array.isArray(result.data) ? result.data : [];
    const positiveCount = comments.filter((item) => item.sentiment === "positive").length;
    const improvementCount = comments.filter((item) => item.sentiment === "improvement").length;
    const repeats = new Map();
    comments.forEach((item) => {
      const key = String(item.comment || "").toLowerCase().replace(/[^\p{L}\p{N}\s]/gu, "").replace(/\s+/g, " ").trim();
      if (!key) return;
      const existing = repeats.get(key);
      if (existing) existing.count += 1;
      else repeats.set(key, { comment: item.comment, count: 1 });
    });
    const recurring = [...repeats.values()]
      .filter((item) => item.count > 1)
      .sort((a, b) => b.count - a.count)
      .slice(0, 5);

    document.getElementById("departmentPositiveCount").textContent =
      positiveCount.toLocaleString();
    document.getElementById("departmentImprovementCount").textContent =
      improvementCount.toLocaleString();
    document.getElementById("departmentRecurringCount").textContent =
      recurring.length.toLocaleString();
    document.getElementById("departmentRecurringList").innerHTML =
      recurring.length
        ? recurring.map((item) => `<article class="department-recurring-item"><p>${escapeReportText(item.comment)}</p><span>Repeated ${item.count} times</span></article>`).join("")
        : '<p class="department-feedback-empty">No repeated comments found for these filters.</p>';
    departmentFeedbackNotice.textContent = comments.length
      ? `${comments.length.toLocaleString()} anonymous comments available. Student details are not shown.`
      : "No anonymous feedback is available for these filters.";
    departmentFeedbackList.innerHTML = comments.length
      ? comments.map((item) => {
          const sentiment = ["positive", "improvement", "neutral"].includes(item.sentiment)
            ? item.sentiment
            : "neutral";
          const sentimentLabel = sentiment === "positive"
            ? "Positive feedback"
            : sentiment === "improvement"
              ? "Area to improve"
              : "Feedback";
          return `<article class="department-feedback-item"><div class="department-feedback-item-top"><span class="department-feedback-sentiment ${sentiment}">${sentimentLabel}</span><span class="department-feedback-period">${escapeReportText(`${item.academic_year} · ${item.semester}`)}</span></div><p>${escapeReportText(item.comment)}</p><div class="department-feedback-meta"><span>${escapeReportText(item.faculty)}</span><span>${escapeReportText(item.subject || "Subject unavailable")}</span></div></article>`;
        }).join("")
      : '<p class="department-feedback-empty">No feedback is available for this period and filter.</p>';
    departmentFeedbackLoaded = true;
  } catch (error) {
    console.error("Unable to load anonymous Department Head feedback:", error);
    departmentFeedbackNotice.textContent =
      error.message || "Unable to load anonymous feedback.";
    departmentFeedbackNotice.classList.add("is-error");
    departmentFeedbackList.innerHTML =
      '<p class="department-feedback-empty">Unable to load feedback.</p>';
  }
}

function showDepartmentView(view) {
  const views = {
    overview: document.getElementById("departmentOverviewView"),
    reports: document.getElementById("departmentReportsView"),
    feedback: document.getElementById("departmentFeedbackView"),
  };
  Object.entries(views).forEach(([name, element]) => {
    element.hidden = name !== view;
  });
  document.querySelectorAll("[data-department-view]").forEach((button) => {
    const active = button.dataset.departmentView === view;
    button.classList.toggle("is-active", active);
    if (active) button.setAttribute("aria-current", "page");
    else button.removeAttribute("aria-current");
  });
  if (view === "feedback" && departmentFeedbackLoaded) {
    loadDepartmentFeedback();
  }
}

document.querySelectorAll("[data-department-view]").forEach((button) => {
  button.addEventListener("click", () => showDepartmentView(button.dataset.departmentView));
});
document.querySelectorAll("[data-open-department-view]").forEach((button) => {
  button.addEventListener("click", () => showDepartmentView(button.dataset.openDepartmentView));
});
[
  departmentFeedbackFaculty,
  departmentFeedbackSubject,
  departmentFeedbackYear,
  departmentFeedbackSemester,
].forEach((filter) => {
  filter.addEventListener("change", () => {
    departmentFeedbackLoaded = false;
    loadDepartmentFeedback();
  });
});

departmentReportYear.addEventListener("change", loadDepartmentReportResults);
departmentReportSemester.addEventListener(
  "change",
  loadDepartmentReportResults,
);
[
  departmentReportFaculty,
  departmentReportSubject,
  departmentReportCategory,
  departmentReportRating,
].forEach((filter) => filter.addEventListener("change", loadDepartmentReportResults));
departmentReportTableBody.addEventListener("click", (event) => {
  const button = event.target.closest("[data-view-department-report]");
  if (!button) return;
  showDepartmentReportDetails(
    button.dataset.facultyId,
    button.dataset.periodId,
    button.dataset.subjectId,
    button.dataset.categoryId,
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

loadDepartmentReportFilters();
