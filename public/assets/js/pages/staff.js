document.addEventListener("DOMContentLoaded", async () => {
  const user = await LumboApp.requireRoleAuth("personnel", "staff");
  if (!user) return;

  let [requests, docTypes, announcements, residents, households] = await Promise.all([
    LumboAPI.getRequests({ status: "all", per_page: 100 }),
    LumboAPI.getDocumentTypes(),
    LumboAPI.getAnnouncements(true),
    LumboAPI.getResidents({ per_page: 100 }),
    LumboAPI.getHouseholds({ per_page: 100 })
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
  const residentModal = new bootstrap.Modal(document.getElementById("residentModal"));
  const walkinModal = new bootstrap.Modal(document.getElementById("walkinModal"));
  const createHhModal = new bootstrap.Modal(document.getElementById("createHouseholdModal"));
  const manageHhModal = new bootstrap.Modal(document.getElementById("manageHouseholdModal"));
  const postAnnModal = new bootstrap.Modal(document.getElementById("postAnnouncementModal"));

  let activeRequest = null;
  let activeResident = null;
  let activeHousehold = null;

  // =========================================================================
  // 1. Request Queue
  // =========================================================================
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

  // =========================================================================
  // 2. Residents & Verification
  // =========================================================================
  function updateUnverifiedBadge() {
    const unverifiedCount = residents.filter((r) => r.verification_status !== "Verified").length;
    const badge = document.getElementById("unverified-count-badge");
    badge.textContent = unverifiedCount;
    badge.classList.toggle("d-none", unverifiedCount === 0);
  }

  async function loadResidents() {
    const filters = {
      q: document.getElementById("res-search").value.trim(),
      purok: document.getElementById("res-purok-filter").value,
      status: document.getElementById("res-status-filter").value,
      per_page: 100
    };
    residents = await LumboAPI.getResidents(filters);
    renderResidents();
  }

  function renderResidents() {
    updateUnverifiedBadge();
    const tbody = document.getElementById("staff-residents-table");
    document.getElementById("res-total-label").textContent = `${residents.length} record(s)`;

    if (!residents.length) {
      tbody.innerHTML = `<tr><td colspan="7" class="text-center text-muted py-4">No resident records match this filter.</td></tr>`;
      return;
    }

    tbody.innerHTML = residents
      .map((r) => {
        const isVerified = r.verification_status === "Verified";
        return `
        <tr>
          <td><code>${r.resident_id}</code></td>
          <td>
            <div class="fw-semibold">${LumboApp.escapeHtml(r.full_name || `${r.first_name} ${r.last_name}`)}</div>
            <div class="small text-muted">${LumboApp.escapeHtml(r.sex || "")} &middot; ${LumboApp.escapeHtml(r.birth_date || "")}</div>
          </td>
          <td>
            <div>${LumboApp.escapeHtml(r.purok || "")}</div>
            <div class="small text-muted">${LumboApp.escapeHtml(r.street_address || "")}</div>
          </td>
          <td class="small">${LumboApp.escapeHtml(r.contact_number || "—")}</td>
          <td class="small">
            <div>${LumboApp.escapeHtml(r.id_type || "—")}</div>
            <div class="text-muted">${LumboApp.escapeHtml(r.id_number || "")}</div>
          </td>
          <td>
            ${
              isVerified
                ? `<span class="badge bg-success">Verified</span>`
                : `<span class="badge bg-warning text-dark">Unverified</span>`
            }
          </td>
          <td class="text-end">
            <button class="btn btn-sm btn-outline-lumbo btn-open-resident" data-id="${r.resident_id}">
              Manage
            </button>
          </td>
        </tr>`;
      })
      .join("");

    tbody.querySelectorAll(".btn-open-resident").forEach((btn) => {
      btn.addEventListener("click", () => openResidentModal(Number(btn.getAttribute("data-id"))));
    });
  }

  function renderDuplicateOptions(container, duplicates, currentId, allowConfirmOverride) {
    if (!duplicates || !duplicates.length) {
      container.innerHTML = `<div class="small text-muted">No possible duplicates found.</div>`;
      return;
    }

    container.innerHTML =
      `<div class="fw-semibold mb-2">Possible duplicate record(s) found:</div>` +
      duplicates
        .map(
          (d) => `
        <div class="border rounded bg-white p-2 mb-2 d-flex flex-wrap justify-content-between align-items-center gap-2">
          <div class="small">
            <strong>#${d.resident_id} ${LumboApp.escapeHtml(d.full_name || `${d.first_name} ${d.last_name}`)}</strong>
            (${LumboApp.escapeHtml(d.birth_date || "")}, ${LumboApp.escapeHtml(d.purok || "")})
            <span class="badge ${d.verification_status === "Verified" ? "bg-success" : "bg-warning text-dark"} ms-1">${LumboApp.escapeHtml(d.verification_status)}</span>
          </div>
          <div class="d-flex gap-1">
            <button type="button" class="btn btn-sm btn-outline-danger btn-merge-keep-current" data-merge-id="${d.resident_id}">
              Keep #${currentId}, Merge #${d.resident_id}
            </button>
            <button type="button" class="btn btn-sm btn-outline-secondary btn-merge-keep-other" data-keep-id="${d.resident_id}">
              Keep #${d.resident_id}, Merge #${currentId}
            </button>
          </div>
        </div>`
        )
        .join("") +
      (allowConfirmOverride
        ? `<button type="button" id="btn-confirm-not-duplicate" class="btn btn-sm btn-success mt-1">
             Not the same person — Verify #${currentId} anyway
           </button>`
        : "");

    container.querySelectorAll(".btn-merge-keep-current").forEach((btn) => {
      btn.addEventListener("click", () => handleMerge(currentId, Number(btn.getAttribute("data-merge-id"))));
    });
    container.querySelectorAll(".btn-merge-keep-other").forEach((btn) => {
      btn.addEventListener("click", () => handleMerge(Number(btn.getAttribute("data-keep-id")), currentId));
    });
    document.getElementById("btn-confirm-not-duplicate")?.addEventListener("click", () =>
      submitVerification("Verified", true)
    );
  }

  async function handleMerge(keepId, mergeId) {
    if (!confirm(`Merge resident #${mergeId} into #${keepId}? All requests, account, and household membership will move to #${keepId}, and #${mergeId} will be deleted.`)) {
      return;
    }
    const alertEl = document.getElementById("res-modal-alert");
    alertEl.classList.add("d-none");
    try {
      await LumboAPI.mergeResidents(keepId, mergeId);
      LumboApp.showToast(`Merged #${mergeId} into #${keepId}.`);
      await loadResidents();
      await openResidentModal(keepId);
    } catch (err) {
      alertEl.className = "alert alert-danger small";
      alertEl.textContent = err.message;
    }
  }

  async function openResidentModal(residentId) {
    try {
      const r = await LumboAPI.getResident(residentId);
      activeResident = r;

      document.getElementById("res-modal-id").textContent = `#${r.resident_id}`;
      document.getElementById("res-modal-alert").classList.add("d-none");
      document.getElementById("res-duplicate-box").classList.add("d-none");
      document.getElementById("res-manual-duplicates").classList.add("d-none");

      const isVerified = r.verification_status === "Verified";
      document.getElementById("res-modal-status-badge").innerHTML = isVerified
        ? `<span class="badge bg-success">Verified</span>`
        : `<span class="badge bg-warning text-dark">Unverified</span>`;

      const accountLabel = r.account ? `Account: @${r.account.username}` : "Walk-in (no online account)";
      document.getElementById("res-modal-meta").textContent = `${accountLabel} • ${r.request_count ?? 0} request(s)`;

      const idLink = document.getElementById("res-view-id-link");
      if (r.has_id_file) {
        idLink.href = `/api/residents/${r.resident_id}/id-file`;
        idLink.classList.remove("disabled");
      } else {
        idLink.href = "#";
        idLink.classList.add("disabled");
      }

      document.getElementById("res-id-checked").checked = false;
      document.getElementById("btn-verify-resident").classList.toggle("d-none", isVerified);
      document.getElementById("btn-unverify-resident").classList.toggle("d-none", !isVerified);

      document.getElementById("er-first").value = r.first_name || "";
      document.getElementById("er-middle").value = r.middle_name || "";
      document.getElementById("er-last").value = r.last_name || "";
      document.getElementById("er-suffix").value = r.suffix || "";
      document.getElementById("er-sex").value = r.sex || "Male";
      document.getElementById("er-birth").value = r.birth_date || "";
      document.getElementById("er-civil").value = r.civil_status || "Single";
      document.getElementById("er-purok").value = r.purok || "Purok 1 - Maligaya";
      document.getElementById("er-address").value = r.street_address || "";
      document.getElementById("er-contact").value = r.contact_number || "";
      document.getElementById("er-email").value = r.email || "";
      document.getElementById("er-id-type").value = r.id_type || "";
      document.getElementById("er-id-number").value = r.id_number || "";

      residentModal.show();
    } catch (err) {
      LumboApp.showToast(err.message, "danger");
    }
  }

  async function submitVerification(result, confirmNotDuplicate = false) {
    if (!activeResident) return;
    const alertEl = document.getElementById("res-modal-alert");
    const dupBox = document.getElementById("res-duplicate-box");
    alertEl.classList.add("d-none");
    dupBox.classList.add("d-none");

    const idChecked = document.getElementById("res-id-checked").checked;
    try {
      await LumboAPI.verifyResident(activeResident.resident_id, {
        result,
        id_checked: result === "Verified" ? idChecked : true,
        confirm_not_duplicate: confirmNotDuplicate
      });
      LumboApp.showToast(result === "Verified" ? "Resident verified!" : "Verification withdrawn.");
      await loadResidents();
      await openResidentModal(activeResident.resident_id);
    } catch (err) {
      if (err.status === 409 && err.code === "possible_duplicate" && Array.isArray(err.body?.duplicates)) {
        dupBox.classList.remove("d-none");
        renderDuplicateOptions(dupBox, err.body.duplicates, activeResident.resident_id, true);
        return;
      }
      alertEl.className = "alert alert-danger small";
      alertEl.textContent = err.message;
    }
  }

  document.getElementById("btn-verify-resident").addEventListener("click", () => submitVerification("Verified"));
  document.getElementById("btn-unverify-resident").addEventListener("click", () => submitVerification("Unverified"));

  document.getElementById("btn-find-duplicates").addEventListener("click", async () => {
    if (!activeResident) return;
    const wrap = document.getElementById("res-manual-duplicates");
    const list = document.getElementById("res-manual-duplicates-list");
    try {
      const res = await LumboAPI.getResidentDuplicates(activeResident.resident_id);
      wrap.classList.remove("d-none");
      renderDuplicateOptions(list, res.items || [], activeResident.resident_id, false);
    } catch (err) {
      LumboApp.showToast(err.message, "danger");
    }
  });

  document.getElementById("edit-resident-form").addEventListener("submit", async (e) => {
    e.preventDefault();
    if (!activeResident) return;
    const alertEl = document.getElementById("res-modal-alert");
    alertEl.classList.add("d-none");

    const payload = {
      first_name: document.getElementById("er-first").value.trim(),
      middle_name: document.getElementById("er-middle").value.trim() || null,
      last_name: document.getElementById("er-last").value.trim(),
      suffix: document.getElementById("er-suffix").value.trim() || null,
      sex: document.getElementById("er-sex").value,
      birth_date: document.getElementById("er-birth").value,
      civil_status: document.getElementById("er-civil").value,
      purok: document.getElementById("er-purok").value,
      street_address: document.getElementById("er-address").value.trim(),
      contact_number: document.getElementById("er-contact").value.trim(),
      email: document.getElementById("er-email").value.trim() || null,
      id_type: document.getElementById("er-id-type").value.trim(),
      id_number: document.getElementById("er-id-number").value.trim()
    };

    try {
      await LumboAPI.updateResident(activeResident.resident_id, payload);
      LumboApp.showToast("Resident record updated.");
      await loadResidents();
      await openResidentModal(activeResident.resident_id);
    } catch (err) {
      alertEl.className = "alert alert-danger small";
      alertEl.textContent = err.message;
    }
  });

  document.getElementById("res-filter-form").addEventListener("submit", (e) => {
    e.preventDefault();
    loadResidents();
  });
  document.getElementById("res-filter-reset").addEventListener("click", () => {
    document.getElementById("res-filter-form").reset();
    loadResidents();
  });

  // Walk-in Resident Creation
  document.getElementById("walkin-form").addEventListener("submit", async (e) => {
    e.preventDefault();
    const errEl = document.getElementById("walkin-error");
    errEl.classList.add("d-none");

    const payload = {
      first_name: document.getElementById("wi-first").value.trim(),
      middle_name: document.getElementById("wi-middle").value.trim() || undefined,
      last_name: document.getElementById("wi-last").value.trim(),
      suffix: document.getElementById("wi-suffix").value.trim() || undefined,
      sex: document.getElementById("wi-sex").value,
      birth_date: document.getElementById("wi-birth").value,
      civil_status: document.getElementById("wi-civil").value,
      purok: document.getElementById("wi-purok").value,
      street_address: document.getElementById("wi-address").value.trim(),
      contact_number: document.getElementById("wi-contact").value.trim(),
      email: document.getElementById("wi-email").value.trim() || undefined,
      id_type: document.getElementById("wi-id-type").value.trim(),
      id_number: document.getElementById("wi-id-number").value.trim()
    };

    try {
      const created = await LumboAPI.createResident(payload);
      e.target.reset();
      walkinModal.hide();
      await loadResidents();
      if (Array.isArray(created.possible_duplicates) && created.possible_duplicates.length > 0) {
        LumboApp.showToast(`Walk-in resident #${created.resident_id} added, but possible duplicate(s) were detected.`, "warning");
      } else {
        LumboApp.showToast(`Walk-in resident #${created.resident_id} added.`);
      }
      await openResidentModal(created.resident_id);
    } catch (err) {
      const fieldMsgs = err.fields && Object.keys(err.fields).length
        ? " " + Object.entries(err.fields).map(([k, v]) => `${k}: ${v}`).join(" ")
        : "";
      errEl.textContent = `${err.message}${fieldMsgs}`;
      errEl.classList.remove("d-none");
    }
  });

  // =========================================================================
  // 3. Households
  // =========================================================================
  async function loadHouseholds() {
    households = await LumboAPI.getHouseholds({
      q: document.getElementById("hh-search").value.trim(),
      purok: document.getElementById("hh-purok-filter").value,
      per_page: 100
    });
    renderHouseholds();
  }

  function renderHouseholds() {
    const tbody = document.getElementById("staff-households-table");
    if (!households.length) {
      tbody.innerHTML = `<tr><td colspan="6" class="text-center text-muted py-4">No households match this filter.</td></tr>`;
      return;
    }

    tbody.innerHTML = households
      .map(
        (h) => `
      <tr>
        <td><code>${LumboApp.escapeHtml(h.household_number)}</code></td>
        <td>${LumboApp.escapeHtml(h.purok)}</td>
        <td>${LumboApp.escapeHtml(h.street_address)}</td>
        <td>${LumboApp.escapeHtml(h.head_name || "—")}</td>
        <td class="text-end">${h.member_count ?? 0}</td>
        <td class="text-end">
          <button class="btn btn-sm btn-outline-lumbo btn-open-hh" data-id="${h.household_id}">Manage</button>
        </td>
      </tr>`
      )
      .join("");

    tbody.querySelectorAll(".btn-open-hh").forEach((btn) => {
      btn.addEventListener("click", () => openHouseholdModal(Number(btn.getAttribute("data-id"))));
    });
  }

  async function openHouseholdModal(householdId) {
    try {
      const h = await LumboAPI.getHousehold(householdId);
      activeHousehold = h;

      document.getElementById("mhh-title-num").textContent = h.household_number;
      document.getElementById("mhh-error").classList.add("d-none");
      document.getElementById("mhh-number").value = h.household_number || "";
      document.getElementById("mhh-purok").value = h.purok || "Purok 1 - Maligaya";
      document.getElementById("mhh-address").value = h.street_address || "";
      document.getElementById("mhh-add-search").value = "";
      document.getElementById("mhh-add-results").innerHTML = "";

      const members = Array.isArray(h.members) ? h.members : [];
      const headSelect = document.getElementById("mhh-head");
      headSelect.innerHTML =
        `<option value="">None selected</option>` +
        members
          .map(
            (m) =>
              `<option value="${m.resident_id}" ${Number(h.head_resident_id) === Number(m.resident_id) ? "selected" : ""}>${LumboApp.escapeHtml(m.full_name || `${m.first_name} ${m.last_name}`)}</option>`
          )
          .join("");

      const membersList = document.getElementById("mhh-members-list");
      membersList.innerHTML = members.length
        ? members
            .map(
              (m) => `
          <div class="border rounded p-2 d-flex justify-content-between align-items-center">
            <div class="small">
              <strong>${LumboApp.escapeHtml(m.full_name || `${m.first_name} ${m.last_name}`)}</strong>
              ${Number(h.head_resident_id) === Number(m.resident_id) ? `<span class="badge bg-success ms-1">Head</span>` : ""}
              <span class="text-muted ms-1">(#${m.resident_id})</span>
            </div>
            <button type="button" class="btn btn-sm btn-outline-danger btn-remove-hh-member" data-res-id="${m.resident_id}">
              Remove
            </button>
          </div>`
            )
            .join("")
        : `<div class="small text-muted">No members assigned to this household yet.</div>`;

      membersList.querySelectorAll(".btn-remove-hh-member").forEach((btn) => {
        btn.addEventListener("click", async () => {
          const resId = Number(btn.getAttribute("data-res-id"));
          try {
            await LumboAPI.removeHouseholdMember(h.household_id, resId);
            LumboApp.showToast("Member removed from household.");
            await loadHouseholds();
            await openHouseholdModal(h.household_id);
          } catch (err) {
            LumboApp.showToast(err.message, "danger");
          }
        });
      });

      manageHhModal.show();
    } catch (err) {
      LumboApp.showToast(err.message, "danger");
    }
  }

  document.getElementById("hh-filter-form").addEventListener("submit", (e) => {
    e.preventDefault();
    loadHouseholds();
  });

  document.getElementById("create-hh-form").addEventListener("submit", async (e) => {
    e.preventDefault();
    const errEl = document.getElementById("create-hh-error");
    errEl.classList.add("d-none");
    try {
      const created = await LumboAPI.createHousehold({
        household_number: document.getElementById("chh-number").value.trim(),
        purok: document.getElementById("chh-purok").value,
        street_address: document.getElementById("chh-address").value.trim()
      });
      e.target.reset();
      createHhModal.hide();
      LumboApp.showToast(`Household ${created.household_number} created.`);
      await loadHouseholds();
      await openHouseholdModal(created.household_id);
    } catch (err) {
      errEl.textContent = err.message;
      errEl.classList.remove("d-none");
    }
  });

  document.getElementById("edit-hh-form").addEventListener("submit", async (e) => {
    e.preventDefault();
    if (!activeHousehold) return;
    const errEl = document.getElementById("mhh-error");
    errEl.classList.add("d-none");
    const headVal = document.getElementById("mhh-head").value;
    try {
      await LumboAPI.updateHousehold(activeHousehold.household_id, {
        household_number: document.getElementById("mhh-number").value.trim(),
        purok: document.getElementById("mhh-purok").value,
        street_address: document.getElementById("mhh-address").value.trim(),
        head_resident_id: headVal ? Number(headVal) : null
      });
      LumboApp.showToast("Household updated.");
      await loadHouseholds();
      await openHouseholdModal(activeHousehold.household_id);
    } catch (err) {
      errEl.textContent = err.message;
      errEl.classList.remove("d-none");
    }
  });

  document.getElementById("mhh-add-search-btn").addEventListener("click", async () => {
    if (!activeHousehold) return;
    const q = document.getElementById("mhh-add-search").value.trim();
    const resultsEl = document.getElementById("mhh-add-results");
    const matches = await LumboAPI.getResidents({ q, per_page: 10 });
    if (!matches.length) {
      resultsEl.innerHTML = `<div class="small text-muted">No matching residents found.</div>`;
      return;
    }
    resultsEl.innerHTML = matches
      .map(
        (r) => `
      <div class="border rounded p-2 d-flex justify-content-between align-items-center small">
        <span><strong>${LumboApp.escapeHtml(r.full_name || `${r.first_name} ${r.last_name}`)}</strong> (#${r.resident_id}, ${LumboApp.escapeHtml(r.purok || "")})</span>
        <button type="button" class="btn btn-sm btn-outline-success btn-add-hh-member" data-res-id="${r.resident_id}">Add</button>
      </div>`
      )
      .join("");

    resultsEl.querySelectorAll(".btn-add-hh-member").forEach((btn) => {
      btn.addEventListener("click", async () => {
        try {
          await LumboAPI.addHouseholdMember(activeHousehold.household_id, Number(btn.getAttribute("data-res-id")));
          LumboApp.showToast("Resident added to household.");
          await loadHouseholds();
          await openHouseholdModal(activeHousehold.household_id);
        } catch (err) {
          LumboApp.showToast(err.message, "danger");
        }
      });
    });
  });

  // =========================================================================
  // 4. Announcements
  // =========================================================================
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
  renderResidents();
  renderHouseholds();
  renderAnnouncements();
});
