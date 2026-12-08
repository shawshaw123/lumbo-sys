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

  let allRequests = await LumboAPI.getMyRequests();
  const listEl = document.getElementById("requests-list");
  const searchInput = document.getElementById("req-search");
  const statusSelect = document.getElementById("req-status-filter");

  const urlParams = new URLSearchParams(window.location.search);
  const initialStatus = urlParams.get("status");
  if (initialStatus) statusSelect.value = initialStatus;

  let activeResubmitRef = null;
  let newResubmitFileMeta = null;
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
        r.refNumber.toLowerCase().includes(q) ||
        r.docTypeName.toLowerCase().includes(q) ||
        r.purpose.toLowerCase().includes(q);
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
        const needsAction = ["Returned", "Rejected"].includes(r.status);
        return `
        <div class="card-lumbo p-4">
          <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-2">
            <div>
              <div class="d-flex align-items-center gap-2 flex-wrap">
                <h2 class="h5 fw-bold mb-0">${LumboApp.escapeHtml(r.docTypeName)}</h2>
                <code class="bg-light px-2 py-1 rounded border">${LumboApp.escapeHtml(r.refNumber)}</code>
              </div>
              <div class="small text-muted mt-1">
                Submitted: ${LumboApp.formatDateTime(r.submittedAt)} &middot;
                Fee: <strong>${LumboApp.formatPeso(r.fee)}</strong> &middot;
                Est. Processing: ${r.processingDays} day(s)
              </div>
            </div>
            ${LumboApp.getStatusBadgeHtml(r.status)}
          </div>

          <p class="small mb-2"><strong>Purpose:</strong> ${LumboApp.escapeHtml(r.purpose)}</p>
          <div class="small text-muted mb-2">
            <strong>Uploaded Files:</strong>
            ${r.files.map((f) => `<span class="badge bg-light text-dark border me-1">${LumboApp.escapeHtml(f.name)}</span>`).join("")}
          </div>

          ${renderStepper(r.status)}

          ${
            r.staffNote
              ? `<div class="alert ${needsAction ? "alert-warning" : "alert-info"} small mt-3 mb-0 d-flex flex-column flex-sm-row justify-content-between align-items-sm-center gap-2">
                   <div><strong>Staff Note:</strong> ${LumboApp.escapeHtml(r.staffNote)}</div>
                   ${
                     needsAction
                       ? `<button class="btn btn-sm btn-dark text-nowrap btn-open-resubmit" data-ref="${LumboApp.escapeHtml(r.refNumber)}">
                            <i class="bi bi-pencil-square me-1"></i>Fix &amp; Resubmit
                          </button>`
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

  function openResubmitModal(refNumber) {
    const req = allRequests.find((r) => r.refNumber === refNumber);
    if (!req) return;
    activeResubmitRef = refNumber;
    newResubmitFileMeta = null;

    document.getElementById("resubmit-ref").textContent = req.refNumber;
    document.getElementById("resubmit-doc-name").textContent = req.docTypeName;
    document.getElementById("resubmit-staff-note").innerHTML = `<strong>Staff Note:</strong> ${LumboApp.escapeHtml(req.staffNote)}`;
    document.getElementById("resubmit-purpose").value = req.purpose;
    document.getElementById("resubmit-file").value = "";
    document.getElementById("resubmit-file-feedback").className = "form-text";
    document.getElementById("resubmit-file-feedback").textContent =
      "Leave blank to keep existing uploaded files, or attach a corrected file.";
    document.getElementById("resubmit-error").classList.add("d-none");

    resubmitModal.show();
  }

  document.getElementById("resubmit-file").addEventListener("change", (e) => {
    const file = e.target.files[0];
    const fb = document.getElementById("resubmit-file-feedback");
    if (!file) {
      newResubmitFileMeta = null;
      return;
    }
    const check = LumboApp.validateFile(file);
    if (!check.valid) {
      newResubmitFileMeta = null;
      e.target.value = "";
      fb.className = "form-text text-danger fw-semibold";
      fb.textContent = check.error;
      return;
    }
    newResubmitFileMeta = { label: "Corrected Requirement", name: file.name, size: file.size, type: file.type };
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
      const files = newResubmitFileMeta ? [newResubmitFileMeta] : null;
      await LumboAPI.resubmitRequest(activeResubmitRef, { purpose, files });
      allRequests = await LumboAPI.getMyRequests();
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
