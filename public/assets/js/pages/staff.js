document.addEventListener("DOMContentLoaded", async () => {
  const user = await LumboApp.requireRoleAuth("personnel", "staff");
  if (!user) return;

  let [requests, docTypes, announcements] = await Promise.all([
    LumboAPI.getRequests({ status: "all", per_page: 100 }),
    LumboAPI.getDocumentTypes(),
    LumboAPI.getAnnouncements(true)
  ]);

  const queueEl = document.getElementById("staff-queue-list");
  const annEl = document.getElementById("staff-announcements-list");
  const searchInput = document.getElementById("staff-search");
  const statusSelect = document.getElementById("staff-status-filter");
  const docSelect = document.getElementById("staff-doc-filter");

  docSelect.innerHTML =
    `<option value="ALL">All Document Types</option>` +
    docTypes
      .map((d) => `<option value="${d.document_type_id}">${LumboApp.escapeHtml(d.document_name)}</option>`)
      .join("");

  const reviewModal = new bootstrap.Modal(document.getElementById("staffReviewModal"));
  const postAnnModal = new bootstrap.Modal(document.getElementById("postAnnouncementModal"));
  let activeRequest = null;

  function renderQueue() {
    const q = searchInput.value.trim().toLowerCase();
    const st = statusSelect.value;
    const doc = docSelect.value;

    const filtered = requests.filter((r) => {
      const matchSt = st === "ALL" || r.status === st;
      const matchDoc = doc === "ALL" || String(r.document_type_id) === doc;
      const matchQ =
        !q ||
        (r.reference_number || "").toLowerCase().includes(q) ||
        (r.resident_name || "").toLowerCase().includes(q) ||
        (r.purpose || "").toLowerCase().includes(q);
      return matchSt && matchDoc && matchQ;
    });

    if (!filtered.length) {
      queueEl.innerHTML = `<div class="text-center text-muted py-4">No requests match this filter.</div>`;
      return;
    }

    queueEl.innerHTML = filtered
      .map(
        (r) => `
      <div class="border rounded-3 p-3 ${r.is_urgent ? "border-danger bg-danger-subtle bg-opacity-10" : r.is_overdue ? "border-warning" : ""}">
        <div class="d-flex flex-wrap justify-content-between align-items-start gap-2">
          <div>
            <div class="d-flex align-items-center gap-2 flex-wrap">
              ${r.is_urgent ? `<span class="badge bg-danger"><i class="bi bi-lightning-fill me-1"></i>URGENT</span>` : ""}
              ${r.is_overdue ? `<span class="badge bg-warning text-dark">Overdue</span>` : r.is_near_due ? `<span class="badge bg-info text-dark">Due Soon</span>` : ""}
              <span class="fw-bold">${LumboApp.escapeHtml(r.document_name)}</span>
              <code>${LumboApp.escapeHtml(r.reference_number)}</code>
            </div>
            <div class="small text-muted mt-1">
              <strong>${LumboApp.escapeHtml(r.resident_name || `Resident #${r.resident_id}`)}</strong> (${LumboApp.escapeHtml(r.purok || "Lumbo")}) &middot;
              Submitted ${LumboApp.formatDate(r.date_submitted)}
              ${r.verification_status && r.verification_status !== "Verified" ? `&middot; <span class="text-warning fw-semibold">${LumboApp.escapeHtml(r.verification_status)}</span>` : ""}
            </div>
          </div>
          <div class="d-flex align-items-center gap-2">
            ${LumboApp.getStatusBadgeHtml(r.status)}
            <button class="btn btn-sm btn-outline-lumbo btn-review-req" data-ref="${LumboApp.escapeHtml(r.reference_number)}">
              Open
            </button>
          </div>
        </div>
      </div>`
      )
      .join("");

    queueEl.querySelectorAll(".btn-review-req").forEach((btn) => {
      btn.addEventListener("click", () => openReview(btn.getAttribute("data-ref")));
    });
  }

  function renderActionButtons(r) {
    const container = document.getElementById("rev-action-buttons");
    const reqCheckGroup = document.getElementById("rev-req-check-group");
    const releaseGroup = document.getElementById("rev-release-group");

    reqCheckGroup.classList.toggle("d-none", r.status !== "Under Review");
    releaseGroup.classList.toggle("d-none", r.status !== "Ready for Pickup");

    if (r.status === "Submitted") {
      container.innerHTML = `
        <button type="button" class="btn btn-primary btn-sm" id="btn-act-start-review">
          <i class="bi bi-search me-1"></i>Start Review
        </button>`;
      document.getElementById("btn-act-start-review").addEventListener("click", () =>
        runStatusChange("Under Review")
      );
    } else if (r.status === "Under Review") {
      container.innerHTML = `
        <button type="button" class="btn btn-success btn-sm" id="btn-act-approve">
          <i class="bi bi-check-circle me-1"></i>Approve
        </button>
        <button type="button" class="btn btn-warning btn-sm" id="btn-act-return">
          <i class="bi bi-arrow-return-left me-1"></i>Return
        </button>
        <button type="button" class="btn btn-danger btn-sm" id="btn-act-reject">
          <i class="bi bi-x-circle me-1"></i>Reject
        </button>`;
      document.getElementById("btn-act-approve").addEventListener("click", () => {
        const checked = document.getElementById("rev-req-checked").checked;
        runStatusChange("Approved", { requirements_checked: checked });
      });
      document.getElementById("btn-act-return").addEventListener("click", () => runStatusChange("Returned"));
      document.getElementById("btn-act-reject").addEventListener("click", () => runStatusChange("Rejected"));
    } else if (r.status === "Approved") {
      container.innerHTML = `
        <button type="button" class="btn btn-lumbo btn-sm" id="btn-act-generate">
          <i class="bi bi-file-earmark-text me-1"></i>Generate Document
        </button>`;
      document.getElementById("btn-act-generate").addEventListener("click", handleGenerate);
    } else if (r.status === "For Printing") {
      container.innerHTML = `
        ${
          r.issuance_id
            ? `<button type="button" class="btn btn-outline-primary btn-sm" id="btn-act-print">
                 <i class="bi bi-printer me-1"></i>Print Document
               </button>`
            : ""
        }
        <button type="button" class="btn btn-success btn-sm" id="btn-act-pickup">
          <i class="bi bi-bag-check me-1"></i>Mark Ready for Pickup
        </button>`;
      document.getElementById("btn-act-print")?.addEventListener("click", () => {
        window.open(`/api/documents/${r.issuance_id}/print`, "_blank");
      });
      document.getElementById("btn-act-pickup").addEventListener("click", () =>
        runStatusChange("Ready for Pickup")
      );
    } else if (r.status === "Ready for Pickup") {
      container.innerHTML = `
        ${
          r.issuance_id
            ? `<button type="button" class="btn btn-outline-primary btn-sm" id="btn-act-print">
                 <i class="bi bi-printer me-1"></i>Reprint
               </button>`
            : ""
        }
        <button type="button" class="btn btn-success btn-sm" id="btn-act-release">
          <i class="bi bi-patch-check me-1"></i>Record Release
        </button>`;
      document.getElementById("btn-act-print")?.addEventListener("click", () => {
        window.open(`/api/documents/${r.issuance_id}/print`, "_blank");
      });
      document.getElementById("btn-act-release").addEventListener("click", handleRelease);
    } else {
      container.innerHTML = `<span class="text-muted small">Status: <strong>${LumboApp.escapeHtml(r.status)}</strong> (no further staff action)</span>`;
    }
  }

  async function openReview(ref) {
    try {
      const r = await LumboAPI.getRequestDetails(ref);
      activeRequest = r;

      document.getElementById("rev-ref").textContent = r.reference_number;
      document.getElementById("rev-resident").textContent = r.resident_name || `Resident #${r.resident_id}`;
      document.getElementById("rev-purok").textContent = r.purok || "Barangay Lumbo";
      document.getElementById("rev-doc").textContent = `${r.document_name} (${LumboApp.formatPeso(r.fee)})`;
      document.getElementById("rev-purpose").textContent = r.purpose;
      document.getElementById("rev-date").textContent = LumboApp.formatDateTime(r.date_submitted);
      document.getElementById("rev-urgent").checked = Boolean(r.is_urgent);
      document.getElementById("rev-urgency-reason").value = r.urgency_reason || "";
      document.getElementById("rev-req-checked").checked = false;
      document.getElementById("rev-note").value = r.remarks || "";
      document.getElementById("rev-released-to").value = r.received_by || r.resident_name || "";
      document.getElementById("rev-error").classList.add("d-none");

      const attachments = Array.isArray(r.attachments) ? r.attachments : [];
      document.getElementById("rev-files").innerHTML = attachments.length
        ? attachments
            .map(
              (f) => `
            <li class="list-group-item px-0 d-flex justify-content-between align-items-center">
              <span><i class="bi bi-file-earmark-check text-success me-1"></i>${LumboApp.escapeHtml(f.requirement || "File")}: ${LumboApp.escapeHtml(f.original_filename)}</span>
              <a href="${LumboApp.escapeHtml(f.url)}" target="_blank" class="btn btn-sm btn-link p-0">View</a>
            </li>`
            )
            .join("")
        : `<li class="list-group-item px-0 text-muted">No attachments uploaded.</li>`;

      renderActionButtons(r);
      reviewModal.show();
    } catch (err) {
      LumboApp.showToast(err.message, "danger");
    }
  }

  async function refreshQueueAndKeepOrClose(closeModal = true) {
    requests = await LumboAPI.getRequests({ status: "all", per_page: 100 });
    renderQueue();
    if (closeModal) reviewModal.hide();
  }

  async function runStatusChange(newStatus, extra = {}) {
    const errEl = document.getElementById("rev-error");
    errEl.classList.add("d-none");

    const remarks = document.getElementById("rev-note").value.trim();
    if (["Returned", "Rejected"].includes(newStatus) && !remarks) {
      errEl.textContent = "Remarks are required when returning or rejecting a request.";
      errEl.classList.remove("d-none");
      return;
    }

    try {
      await LumboAPI.updateRequestStatus(activeRequest.request_id, {
        status: newStatus,
        remarks: remarks || undefined,
        ...extra
      });
      await refreshQueueAndKeepOrClose(true);
      LumboApp.showToast(`Updated ${activeRequest.reference_number} to ${newStatus}.`);
    } catch (err) {
      errEl.textContent = err.message;
      errEl.classList.remove("d-none");
    }
  }

  async function handleGenerate() {
    const errEl = document.getElementById("rev-error");
    errEl.classList.add("d-none");
    try {
      const doc = await LumboAPI.generateDocument(activeRequest.request_id);
      await refreshQueueAndKeepOrClose(true);
      LumboApp.showToast(`Generated ${doc.control_number} (${doc.status}).`);
      if (doc.print_url) window.open(doc.print_url, "_blank");
    } catch (err) {
      errEl.textContent = err.message;
      errEl.classList.remove("d-none");
    }
  }

  async function handleRelease() {
    const errEl = document.getElementById("rev-error");
    errEl.classList.add("d-none");
    const receivedBy = document.getElementById("rev-released-to").value.trim();
    if (!receivedBy) {
      errEl.textContent = "Please enter who received the document.";
      errEl.classList.remove("d-none");
      return;
    }
    try {
      await LumboAPI.releaseDocument(activeRequest.issuance_id, receivedBy);
      await refreshQueueAndKeepOrClose(true);
      LumboApp.showToast(`Released ${activeRequest.reference_number} to ${receivedBy}.`);
    } catch (err) {
      errEl.textContent = err.message;
      errEl.classList.remove("d-none");
    }
  }

  document.getElementById("btn-save-urgent").addEventListener("click", async () => {
    if (!activeRequest) return;
    const errEl = document.getElementById("rev-error");
    errEl.classList.add("d-none");
    const isUrgent = document.getElementById("rev-urgent").checked;
    const reason = document.getElementById("rev-urgency-reason").value.trim();
    try {
      await LumboAPI.updateRequestUrgent(activeRequest.request_id, isUrgent, reason);
      await refreshQueueAndKeepOrClose(false);
      LumboApp.showToast(isUrgent ? "Marked as urgent." : "Urgent flag cleared.");
    } catch (err) {
      errEl.textContent = err.message;
      errEl.classList.remove("d-none");
    }
  });

  function renderAnnouncements() {
    if (!announcements.length) {
      annEl.innerHTML = `<div class="text-muted small">No announcements yet.</div>`;
      return;
    }
    annEl.innerHTML = announcements
      .map(
        (a) => `
      <div class="border rounded-3 p-3 d-flex justify-content-between align-items-center gap-2">
        <div>
          <div class="fw-semibold">
            ${LumboApp.escapeHtml(a.title)}
            ${a.is_published === false ? `<span class="badge bg-secondary ms-1">Withdrawn</span>` : ""}
          </div>
          <div class="small text-muted">${LumboApp.escapeHtml(a.category || "General")} &middot; ${LumboApp.formatDate(a.date_posted)}</div>
        </div>
        ${
          a.is_published !== false
            ? `<button class="btn btn-sm btn-outline-danger btn-withdraw-ann" data-id="${a.announcement_id}">Withdraw</button>`
            : `<button class="btn btn-sm btn-outline-success btn-republish-ann" data-id="${a.announcement_id}">Republish</button>`
        }
      </div>`
      )
      .join("");

    annEl.querySelectorAll(".btn-withdraw-ann").forEach((btn) => {
      btn.addEventListener("click", async () => {
        await LumboAPI.withdrawAnnouncement(btn.getAttribute("data-id"));
        announcements = await LumboAPI.getAnnouncements(true);
        LumboApp.showToast("Announcement withdrawn.");
        renderAnnouncements();
      });
    });

    annEl.querySelectorAll(".btn-republish-ann").forEach((btn) => {
      btn.addEventListener("click", async () => {
        await LumboAPI.updateAnnouncement(btn.getAttribute("data-id"), { is_published: true });
        announcements = await LumboAPI.getAnnouncements(true);
        LumboApp.showToast("Announcement republished.");
        renderAnnouncements();
      });
    });
  }

  document.getElementById("post-ann-form").addEventListener("submit", async (e) => {
    e.preventDefault();
    try {
      await LumboAPI.postAnnouncement({
        title: document.getElementById("ann-title").value.trim(),
        category: document.getElementById("ann-cat").value,
        summary: document.getElementById("ann-summary").value.trim(),
        content: document.getElementById("ann-content").value.trim(),
        is_pinned: document.getElementById("ann-pinned").checked
      });
      e.target.reset();
      postAnnModal.hide();
      announcements = await LumboAPI.getAnnouncements(true);
      LumboApp.showToast("Announcement published!");
      renderAnnouncements();
    } catch (err) {
      LumboApp.showToast(err.message, "danger");
    }
  });

  searchInput.addEventListener("input", renderQueue);
  statusSelect.addEventListener("change", renderQueue);
  docSelect.addEventListener("change", renderQueue);
  renderQueue();
  renderAnnouncements();
});
