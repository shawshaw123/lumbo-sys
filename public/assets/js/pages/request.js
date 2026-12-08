document.addEventListener("DOMContentLoaded", async () => {
  const user = await LumboApp.requireResidentAuth("request");
  if (!user) return;

  const isVerified = user.resident?.verification_status === "Verified";

  const [docTypes, myRequests] = await Promise.all([
    LumboAPI.getDocumentTypes(),
    LumboAPI.getRequests({ per_page: 50 })
  ]);

  const grid = document.getElementById("doc-types-grid");
  const summaryEl = document.getElementById("selected-doc-summary");
  const blockAlert = document.getElementById("request-block-alert");
  const errorAlert = document.getElementById("request-error");
  const attachmentsContainer = document.getElementById("req-dynamic-attachments");
  const submitBtn = document.getElementById("btn-submit-request");

  let selectedDoc = null;
  let selectedFiles = {};

  function findPendingRequest(docTypeId) {
    return myRequests.find(
      (r) => Number(r.document_type_id) === Number(docTypeId) && LumboAPI.PENDING_STATUSES.includes(r.status)
    );
  }

  function renderAttachmentInputs(doc) {
    selectedFiles = {};
    const reqs = Array.isArray(doc.requirements) ? doc.requirements : [];
    if (reqs.length === 0) {
      attachmentsContainer.innerHTML = `<div class="text-muted small">No file uploads required for this document.</div>`;
      return;
    }

    attachmentsContainer.innerHTML = reqs
      .map((req) => {
        const accept = Array.isArray(req.mimes) && req.mimes.length ? req.mimes.join(",") : ".jpg,.jpeg,.png,.pdf";
        return `
        <div>
          <label for="att-${LumboApp.escapeHtml(req.key)}" class="form-label fw-semibold">
            ${LumboApp.escapeHtml(req.label)} *
          </label>
          <input
            type="file"
            class="form-control req-att-input"
            id="att-${LumboApp.escapeHtml(req.key)}"
            data-req-key="${LumboApp.escapeHtml(req.key)}"
            accept="${LumboApp.escapeHtml(accept)}"
            required
          >
          <div id="att-fb-${LumboApp.escapeHtml(req.key)}" class="form-text">
            Accepted: ${LumboApp.escapeHtml((req.mimes || []).join(", ") || "JPG, PNG, PDF")} (max 5 MB)
          </div>
        </div>`;
      })
      .join("");

    attachmentsContainer.querySelectorAll(".req-att-input").forEach((input) => {
      input.addEventListener("change", () => {
        const key = input.getAttribute("data-req-key");
        const reqMeta = reqs.find((r) => r.key === key);
        const fb = document.getElementById(`att-fb-${key}`);
        const file = input.files[0];

        if (!file) {
          delete selectedFiles[key];
          fb.className = "form-text";
          fb.textContent = `Accepted: ${(reqMeta?.mimes || []).join(", ") || "JPG, PNG, PDF"} (max 5 MB)`;
          return;
        }

        const check = LumboApp.validateFile(file, reqMeta?.mimes?.length ? reqMeta.mimes : undefined);
        if (!check.valid) {
          delete selectedFiles[key];
          input.value = "";
          fb.className = "form-text text-danger fw-semibold";
          fb.textContent = check.error;
          return;
        }

        selectedFiles[key] = file;
        fb.className = "form-text text-success fw-semibold";
        fb.textContent = `Ready: ${file.name} (${LumboApp.formatFileSize(file.size)})`;
      });
    });
  }

  function renderDocCards() {
    grid.innerHTML = docTypes
      .map((doc) => {
        const pending = findPendingRequest(doc.document_type_id);
        const disabled = !doc.is_offered || Boolean(pending) || !isVerified;
        const isSelected = selectedDoc && Number(selectedDoc.document_type_id) === Number(doc.document_type_id);
        return `
        <div class="col-md-6">
          <div class="doc-type-card ${isSelected ? "selected" : ""} ${disabled ? "disabled" : ""}" data-doc-id="${doc.document_type_id}">
            <div class="d-flex justify-content-between align-items-start gap-2 mb-1">
              <div class="fw-bold">${LumboApp.escapeHtml(doc.document_name)}</div>
              <span class="badge ${Number(doc.fee) === 0 ? "bg-success" : "bg-light text-dark border"}">
                ${LumboApp.formatPeso(doc.fee)}
              </span>
            </div>
            <div class="small text-muted mb-2">${LumboApp.escapeHtml(doc.description || "")}</div>
            <div class="d-flex justify-content-between align-items-center small">
              <span class="text-secondary"><i class="bi bi-clock me-1"></i>${doc.processing_days} working day(s)</span>
              ${
                !doc.is_offered
                  ? `<span class="badge bg-secondary">Not Offered</span>`
                  : pending
                  ? `<span class="badge bg-warning text-dark">Pending (${LumboApp.escapeHtml(pending.status)})</span>`
                  : `<span class="text-success fw-semibold">Available</span>`
              }
            </div>
          </div>
        </div>`;
      })
      .join("");

    grid.querySelectorAll(".doc-type-card").forEach((card) => {
      card.addEventListener("click", () => {
        const docId = Number(card.getAttribute("data-doc-id"));
        const doc = docTypes.find((d) => Number(d.document_type_id) === docId);
        if (doc) selectDoc(doc);
      });
    });
  }

  function selectDoc(doc) {
    selectedDoc = doc;
    renderDocCards();
    renderAttachmentInputs(doc);
    errorAlert.classList.add("d-none");

    const pending = findPendingRequest(doc.document_type_id);
    if (!isVerified) {
      blockAlert.innerHTML = `<i class="bi bi-shield-exclamation me-2"></i><strong>Verification Required:</strong> Your account is currently <strong>${LumboApp.escapeHtml(user.resident?.verification_status || "Unverified")}</strong>. Barangay Personnel must verify your ID before you can submit a request.`;
      blockAlert.classList.remove("d-none");
      submitBtn.disabled = true;
    } else if (!doc.is_offered) {
      blockAlert.innerHTML = `<i class="bi bi-slash-circle me-2"></i><strong>Unavailable:</strong> ${LumboApp.escapeHtml(doc.document_name)} is no longer offered by Barangay Lumbo.`;
      blockAlert.classList.remove("d-none");
      submitBtn.disabled = true;
    } else if (pending) {
      blockAlert.innerHTML = `<i class="bi bi-exclamation-circle me-2"></i><strong>Request Blocked:</strong> You already have a pending request for <strong>${LumboApp.escapeHtml(doc.document_name)}</strong> (Ref: <code>${LumboApp.escapeHtml(pending.reference_number)}</code> — <strong>${LumboApp.escapeHtml(pending.status)}</strong>). <a href="requests.html" class="alert-link">View in My Requests</a>.`;
      blockAlert.classList.remove("d-none");
      submitBtn.disabled = true;
    } else {
      blockAlert.classList.add("d-none");
      submitBtn.disabled = false;
    }

    const reqs = Array.isArray(doc.requirements) ? doc.requirements : [];
    summaryEl.innerHTML = `
      <div class="mb-3">
        <div class="small text-muted">Selected Document</div>
        <div class="h6 fw-bold text-dark mb-0">${LumboApp.escapeHtml(doc.document_name)}</div>
      </div>
      <div class="row g-2 mb-3">
        <div class="col-6">
          <div class="p-2 bg-light rounded-3">
            <div class="small text-muted">Fee</div>
            <div class="fw-bold text-dark">${LumboApp.formatPeso(doc.fee)}</div>
          </div>
        </div>
        <div class="col-6">
          <div class="p-2 bg-light rounded-3">
            <div class="small text-muted">Processing</div>
            <div class="fw-bold text-dark">${doc.processing_days} day(s)</div>
          </div>
        </div>
      </div>
      <div class="small fw-semibold text-dark mb-1">Required Uploads:</div>
      <ul class="small ps-3 mb-0">
        ${reqs.map((req) => `<li>${LumboApp.escapeHtml(req.label)}</li>`).join("")}
      </ul>
    `;
  }

  document.getElementById("request-form").addEventListener("submit", async (e) => {
    e.preventDefault();
    errorAlert.classList.add("d-none");

    if (!selectedDoc) {
      errorAlert.textContent = "Please select a document type first.";
      errorAlert.classList.remove("d-none");
      return;
    }

    const purpose = document.getElementById("req-purpose").value.trim();
    if (!purpose) {
      errorAlert.textContent = "Please enter the purpose of your request.";
      errorAlert.classList.remove("d-none");
      return;
    }

    const reqs = Array.isArray(selectedDoc.requirements) ? selectedDoc.requirements : [];
    for (const req of reqs) {
      if (!selectedFiles[req.key]) {
        errorAlert.textContent = `Please upload: ${req.label}.`;
        errorAlert.classList.remove("d-none");
        return;
      }
    }

    const form = new FormData();
    form.append("document_type_id", selectedDoc.document_type_id);
    form.append("purpose", purpose);
    for (const req of reqs) {
      form.append(`attachments[${req.key}]`, selectedFiles[req.key]);
    }

    submitBtn.disabled = true;
    try {
      const created = await LumboAPI.createRequest(form);
      document.getElementById("modal-ref-number").textContent = created.reference_number;
      document.getElementById("modal-doc-meta").textContent =
        `${created.document_name} • Fee: ${LumboApp.formatPeso(created.fee)} • Est. Processing: ${created.processing_days} day(s)`;

      const modal = new bootstrap.Modal(document.getElementById("requestSuccessModal"));
      modal.show();
    } catch (err) {
      errorAlert.textContent = err.message;
      errorAlert.classList.remove("d-none");
      submitBtn.disabled = false;
    }
  });

  document.getElementById("btn-another-request").addEventListener("click", () => {
    window.location.reload();
  });

  renderDocCards();
  const firstAvailable = docTypes.find((d) => d.is_offered && !findPendingRequest(d.document_type_id)) || docTypes[0];
  if (firstAvailable) selectDoc(firstAvailable);
});
