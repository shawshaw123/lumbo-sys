document.addEventListener("DOMContentLoaded", async () => {
  const user = await LumboApp.requireResidentAuth("request");
  if (!user) return;

  const [docTypes, myRequests] = await Promise.all([
    LumboAPI.getDocumentTypes(),
    LumboAPI.getMyRequests()
  ]);

  const grid = document.getElementById("doc-types-grid");
  const summaryEl = document.getElementById("selected-doc-summary");
  const blockAlert = document.getElementById("request-block-alert");
  const errorAlert = document.getElementById("request-error");
  const photoGroup = document.getElementById("photo-upload-group");
  const submitBtn = document.getElementById("btn-submit-request");

  const fileIdInput = document.getElementById("req-file-id");
  const fileIdFeedback = document.getElementById("req-file-id-feedback");
  const filePhotoInput = document.getElementById("req-file-photo");
  const filePhotoFeedback = document.getElementById("req-file-photo-feedback");

  let selectedDoc = null;
  let validIdMeta = null;
  let photoMeta = null;

  function findPendingRequest(docTypeId) {
    return myRequests.find(
      (r) => r.docTypeId === docTypeId && LumboAPI.PENDING_STATUSES.includes(r.status)
    );
  }

  function renderDocCards() {
    grid.innerHTML = docTypes
      .map((doc) => {
        const pending = findPendingRequest(doc.id);
        const disabled = !doc.isOffered || Boolean(pending);
        const isSelected = selectedDoc && selectedDoc.id === doc.id;
        return `
        <div class="col-md-6">
          <div class="doc-type-card ${isSelected ? "selected" : ""} ${disabled ? "disabled" : ""}" data-doc-id="${doc.id}">
            <div class="d-flex justify-content-between align-items-start gap-2 mb-1">
              <div class="fw-bold">${LumboApp.escapeHtml(doc.name)}</div>
              <span class="badge ${doc.fee === 0 ? "bg-success" : "bg-light text-dark border"}">
                ${LumboApp.formatPeso(doc.fee)}
              </span>
            </div>
            <div class="small text-muted mb-2">${LumboApp.escapeHtml(doc.description)}</div>
            <div class="d-flex justify-content-between align-items-center small">
              <span class="text-secondary"><i class="bi bi-clock me-1"></i>${doc.processingDays} working day(s)</span>
              ${
                !doc.isOffered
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
        const docId = card.getAttribute("data-doc-id");
        const doc = docTypes.find((d) => d.id === docId);
        selectDoc(doc);
      });
    });
  }

  function selectDoc(doc) {
    selectedDoc = doc;
    renderDocCards();
    errorAlert.classList.add("d-none");

    const pending = findPendingRequest(doc.id);
    if (!doc.isOffered) {
      blockAlert.innerHTML = `<i class="bi bi-slash-circle me-2"></i><strong>Unavailable:</strong> ${LumboApp.escapeHtml(doc.name)} is no longer offered by Barangay Lumbo.`;
      blockAlert.classList.remove("d-none");
      submitBtn.disabled = true;
    } else if (pending) {
      blockAlert.innerHTML = `<i class="bi bi-exclamation-circle me-2"></i><strong>Request Blocked:</strong> You already have a pending request for <strong>${LumboApp.escapeHtml(doc.name)}</strong> (Ref: <code>${LumboApp.escapeHtml(pending.refNumber)}</code> — <strong>${LumboApp.escapeHtml(pending.status)}</strong>). <a href="requests.html" class="alert-link">View in My Requests</a>.`;
      blockAlert.classList.remove("d-none");
      submitBtn.disabled = true;
    } else {
      blockAlert.classList.add("d-none");
      submitBtn.disabled = false;
    }

    if (doc.requiresPhoto) {
      photoGroup.classList.remove("d-none");
    } else {
      photoGroup.classList.add("d-none");
      photoMeta = null;
      filePhotoInput.value = "";
    }

    summaryEl.innerHTML = `
      <div class="mb-3">
        <div class="small text-muted">Selected Document</div>
        <div class="h6 fw-bold text-dark mb-0">${LumboApp.escapeHtml(doc.name)}</div>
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
            <div class="fw-bold text-dark">${doc.processingDays} day(s)</div>
          </div>
        </div>
      </div>
      <div class="small fw-semibold text-dark mb-1">Required Uploads:</div>
      <ul class="small ps-3 mb-0">
        ${doc.requirements.map((req) => `<li>${LumboApp.escapeHtml(req)}</li>`).join("")}
      </ul>
    `;
  }

  fileIdInput.addEventListener("change", () => {
    const file = fileIdInput.files[0];
    if (!file) {
      validIdMeta = null;
      return;
    }
    const check = LumboApp.validateFile(file);
    if (!check.valid) {
      validIdMeta = null;
      fileIdInput.value = "";
      fileIdFeedback.className = "form-text text-danger fw-semibold";
      fileIdFeedback.textContent = check.error;
      return;
    }
    validIdMeta = { label: "Valid ID", name: file.name, size: file.size, type: file.type };
    fileIdFeedback.className = "form-text text-success fw-semibold";
    fileIdFeedback.textContent = `Ready: ${file.name} (${LumboApp.formatFileSize(file.size)})`;
  });

  filePhotoInput.addEventListener("change", () => {
    const file = filePhotoInput.files[0];
    if (!file) {
      photoMeta = null;
      return;
    }
    const check = LumboApp.validateFile(file, ["image/jpeg", "image/png"]);
    if (!check.valid) {
      photoMeta = null;
      filePhotoInput.value = "";
      filePhotoFeedback.className = "form-text text-danger fw-semibold";
      filePhotoFeedback.textContent = check.error;
      return;
    }
    photoMeta = { label: "ID Photo", name: file.name, size: file.size, type: file.type };
    filePhotoFeedback.className = "form-text text-success fw-semibold";
    filePhotoFeedback.textContent = `Ready: ${file.name} (${LumboApp.formatFileSize(file.size)})`;
  });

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

    if (!validIdMeta) {
      errorAlert.textContent = "Please upload your valid ID (JPG, PNG, or PDF up to 5 MB).";
      errorAlert.classList.remove("d-none");
      return;
    }

    if (selectedDoc.requiresPhoto && !photoMeta) {
      errorAlert.textContent = "Please upload your 1x1 or 2x2 ID photo (JPG or PNG up to 5 MB).";
      errorAlert.classList.remove("d-none");
      return;
    }

    const files = [validIdMeta];
    if (photoMeta) files.push(photoMeta);

    try {
      const created = await LumboAPI.createRequest({
        docTypeId: selectedDoc.id,
        purpose,
        files
      });

      document.getElementById("modal-ref-number").textContent = created.refNumber;
      document.getElementById("modal-doc-meta").textContent =
        `${created.docTypeName} • Fee: ${LumboApp.formatPeso(created.fee)} • Est. Processing: ${created.processingDays} day(s)`;

      const modal = new bootstrap.Modal(document.getElementById("requestSuccessModal"));
      modal.show();
    } catch (err) {
      errorAlert.textContent = err.message;
      errorAlert.classList.remove("d-none");
    }
  });

  document.getElementById("btn-another-request").addEventListener("click", () => {
    window.location.reload();
  });

  renderDocCards();
  const firstAvailable = docTypes.find((d) => d.isOffered && !findPendingRequest(d.id));
  if (firstAvailable) selectDoc(firstAvailable);
});
