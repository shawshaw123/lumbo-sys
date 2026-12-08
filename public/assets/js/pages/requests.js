document.addEventListener("DOMContentLoaded", async () => {
  const user = await LumboApp.requireResidentAuth("requests");
  if (!user) return;

  const NORMAL_STEPS = [
    "Submitted",
    "Under Review",
    "Approved",
    "For Printing",
    "Ready for Pickup",
    "Released"
  ];

  let allRequests = await LumboAPI.getRequests({ per_page: 50 });
  const listEl = document.getElementById("requests-list");
  const searchInput = document.getElementById("req-search");
  const statusSelect = document.getElementById("req-status-filter");

  const urlParams = new URLSearchParams(window.location.search);
  const initialStatus = urlParams.get("status");
  if (initialStatus) statusSelect.value = initialStatus;

  let activeResubmitId = null;
  let activeResubmitRef = null;
  let activeResubmitReqs = [];
  let resubmitFiles = {};
  const resubmitModal = new bootstrap.Modal(document.getElementById("resubmitModal"));

  function renderStepper(status) {
    const idx = NORMAL_STEPS.indexOf(status);
    if (idx === -1) return "";
    return `
      <div class="request-stepper">
        ${NORMAL_STEPS.map((step, i) => {
          const cls = i < idx ? "completed" : i === idx ? "current" : "";
          return `
            <div class="stepper-step ${cls}">
              <div class="stepper-dot">${i < idx ? '<i class="bi bi-check"></i>' : i + 1}</div>
              <div>${step}</div>
            </div>`;
        }).join("")}
      </div>`;
  }

  function render() {
    const q = searchInput.value.trim().toLowerCase();
    const st = statusSelect.value;

    const filtered = allRequests.filter((r) => {
      const matchStatus = st === "ALL" || r.status === st;
      const matchSearch =
        !q ||
        (r.reference_number || "").toLowerCase().includes(q) ||
        (r.document_name || "").toLowerCase().includes(q) ||
        (r.purpose || "").toLowerCase().includes(q);
      return matchStatus && matchSearch;
    });

    if (filtered.length === 0) {
      listEl.innerHTML = `
        <div class="card-lumbo p-5 text-center text-muted">
          <i class="bi bi-inbox fs-1 d-block mb-2"></i>
          No document requests found for this filter.
        </div>`;
      return;
    }

    listEl.innerHTML = filtered
      .map((r) => {
        const isReturned = r.status === "Returned";
        const isRejected = r.status === "Rejected";
        return `
        <div class="card-lumbo p-4">
          <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-2">
            <div>
              <div class="d-flex align-items-center gap-2 flex-wrap">
                <h2 class="h5 fw-bold mb-0">${LumboApp.escapeHtml(r.document_name)}</h2>
                <code class="bg-light px-2 py-1 rounded border">${LumboApp.escapeHtml(r.reference_number)}</code>
              </div>
              <div class="small text-muted mt-1">
                Submitted: ${LumboApp.formatDateTime(r.date_submitted)} &middot;
                Fee: <strong>${LumboApp.formatPeso(r.fee)}</strong> &middot;
                Est. Processing: ${r.processing_days} day(s)
              </div>
            </div>
            ${LumboApp.getStatusBadgeHtml(r.status)}
          </div>

          <p class="small mb-2"><strong>Purpose:</strong> ${LumboApp.escapeHtml(r.purpose)}</p>
          ${r.status_description ? `<div class="small text-muted mb-2">${LumboApp.escapeHtml(r.status_description)}</div>` : ""}

          ${renderStepper(r.status)}

          ${
            r.remarks || isReturned || isRejected
              ? `<div class="alert ${isReturned || isRejected ? "alert-warning" : "alert-info"} small mt-3 mb-0 d-flex flex-column flex-sm-row justify-content-between align-items-sm-center gap-2">
                   <div><strong>Remarks:</strong> ${LumboApp.escapeHtml(r.remarks || "See status details.")}</div>
                   ${
                     isReturned
                       ? `<button class="btn btn-sm btn-dark text-nowrap btn-open-resubmit" data-ref="${LumboApp.escapeHtml(r.reference_number)}">
                            <i class="bi bi-pencil-square me-1"></i>Fix &amp; Resubmit
                          </button>`
                       : isRejected
                       ? `<a href="request-document.html" class="btn btn-sm btn-outline-dark text-nowrap">
                            <i class="bi bi-plus-circle me-1"></i>Submit a New Request
                          </a>`
                       : ""
                   }
                 </div>`
              : ""
          }
        </div>`;
      })
      .join("");

    listEl.querySelectorAll(".btn-open-resubmit").forEach((btn) => {
      btn.addEventListener("click", () => openResubmitModal(btn.getAttribute("data-ref")));
    });
  }

  async function openResubmitModal(refNumber) {
    try {
      const details = await LumboAPI.getRequestDetails(refNumber);
      activeResubmitId = details.request_id;
      activeResubmitRef = details.reference_number;
      activeResubmitReqs = Array.isArray(details.requirements) ? details.requirements : [];
      resubmitFiles = {};

      document.getElementById("resubmit-ref").textContent = details.reference_number;
      document.getElementById("resubmit-doc-name").textContent = details.document_name;
      document.getElementById("resubmit-staff-note").innerHTML =
        `<strong>Remarks:</strong> ${LumboApp.escapeHtml(details.remarks || "Please review and resubmit.")}`;
      document.getElementById("resubmit-purpose").value = details.purpose || "";
      document.getElementById("resubmit-error").classList.add("d-none");

      const fileInput = document.getElementById("resubmit-file");
      const fb = document.getElementById("resubmit-file-feedback");
      fileInput.value = "";
      fb.className = "form-text";
      const firstReqKey = activeResubmitReqs[0]?.key || "valid_id";
      fb.textContent = `Leave blank to keep existing files, or attach a replacement for "${activeResubmitReqs[0]?.label || firstReqKey}".`;

      resubmitModal.show();
    } catch (err) {
      LumboApp.showToast(err.message, "danger");
    }
  }

  document.getElementById("resubmit-file").addEventListener("change", (e) => {
    const file = e.target.files[0];
    const fb = document.getElementById("resubmit-file-feedback");
    const firstReq = activeResubmitReqs[0] || { key: "valid_id", mimes: undefined };

    if (!file) {
      delete resubmitFiles[firstReq.key];
      return;
    }
    const check = LumboApp.validateFile(file, firstReq.mimes?.length ? firstReq.mimes : undefined);
    if (!check.valid) {
      delete resubmitFiles[firstReq.key];
      e.target.value = "";
      fb.className = "form-text text-danger fw-semibold";
      fb.textContent = check.error;
      return;
    }
    resubmitFiles[firstReq.key] = file;
    fb.className = "form-text text-success fw-semibold";
    fb.textContent = `Ready: ${file.name} (${LumboApp.formatFileSize(file.size)})`;
  });

  document.getElementById("resubmit-form").addEventListener("submit", async (e) => {
    e.preventDefault();
    const errEl = document.getElementById("resubmit-error");
    errEl.classList.add("d-none");

    const purpose = document.getElementById("resubmit-purpose").value.trim();
    if (!purpose) {
      errEl.textContent = "Please enter the purpose of your request.";
      errEl.classList.remove("d-none");
      return;
    }

    try {
      const form = new FormData();
      form.append("purpose", purpose);
      Object.entries(resubmitFiles).forEach(([key, file]) => {
        form.append(`attachments[${key}]`, file);
      });

      await LumboAPI.resubmitRequest(activeResubmitId, form);
      allRequests = await LumboAPI.getRequests({ per_page: 50 });
      resubmitModal.hide();
      LumboApp.showToast(`Request ${activeResubmitRef} resubmitted! Status is now Submitted.`);
      render();
    } catch (err) {
      errEl.textContent = err.message;
      errEl.classList.remove("d-none");
    }
  });

  searchInput.addEventListener("input", render);
  statusSelect.addEventListener("change", render);
  render();
});
