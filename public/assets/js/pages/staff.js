document.addEventListener("DOMContentLoaded", async () => {
  const user = await LumboApp.requireRoleAuth("personnel", "staff");
  if (!user) return;

  let requests = await LumboAPI.getAllRequests();
  let announcements = await LumboAPI.getAnnouncements();

  const queueEl = document.getElementById("staff-queue-list");
  const annEl = document.getElementById("staff-announcements-list");
  const searchInput = document.getElementById("staff-search");
  const statusSelect = document.getElementById("staff-status-filter");
  const docSelect = document.getElementById("staff-doc-filter");

  const reviewModal = new bootstrap.Modal(document.getElementById("staffReviewModal"));
  const postAnnModal = new bootstrap.Modal(document.getElementById("postAnnouncementModal"));
  let activeRef = null;

  function renderQueue() {
    const q = searchInput.value.trim().toLowerCase();
    const st = statusSelect.value;
    const doc = docSelect.value;

    const filtered = requests.filter((r) => {
      const matchSt = st === "ALL" || r.status === st;
      const matchDoc = doc === "ALL" || r.docTypeId === doc;
      const matchQ =
        !q ||
        r.refNumber.toLowerCase().includes(q) ||
        (r.residentName || "").toLowerCase().includes(q) ||
        r.purpose.toLowerCase().includes(q);
      return matchSt && matchDoc && matchQ;
    });

    if (!filtered.length) {
      queueEl.innerHTML = `<div class="text-center text-muted py-4">No requests match this filter.</div>`;
      return;
    }

    queueEl.innerHTML = filtered
      .map(
        (r) => `
      <div class="border rounded-3 p-3 ${r.urgent ? "border-danger bg-danger-subtle bg-opacity-10" : ""}">
        <div class="d-flex flex-wrap justify-content-between align-items-start gap-2">
          <div>
            <div class="d-flex align-items-center gap-2 flex-wrap">
              ${r.urgent ? `<span class="badge bg-danger"><i class="bi bi-lightning-fill me-1"></i>URGENT</span>` : ""}
              <span class="fw-bold">${LumboApp.escapeHtml(r.docTypeName)}</span>
              <code>${LumboApp.escapeHtml(r.refNumber)}</code>
            </div>
            <div class="small text-muted mt-1">
              <strong>${LumboApp.escapeHtml(r.residentName || r.userId)}</strong> (${LumboApp.escapeHtml(r.purok || "Lumbo")}) &middot;
              Submitted ${LumboApp.formatDate(r.submittedAt)}
            </div>
          </div>
          <div class="d-flex align-items-center gap-2">
            ${LumboApp.getStatusBadgeHtml(r.status)}
            <button class="btn btn-sm btn-outline-lumbo btn-review-req" data-ref="${LumboApp.escapeHtml(r.refNumber)}">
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

  function openReview(ref) {
    const r = requests.find((item) => item.refNumber === ref);
    if (!r) return;
    activeRef = ref;

    document.getElementById("rev-ref").textContent = r.refNumber;
    document.getElementById("rev-resident").textContent = r.residentName || r.userId;
    document.getElementById("rev-purok").textContent = r.purok || "Barangay Lumbo";
    document.getElementById("rev-doc").textContent = `${r.docTypeName} (${LumboApp.formatPeso(r.fee)})`;
    document.getElementById("rev-purpose").textContent = r.purpose;
    document.getElementById("rev-date").textContent = LumboApp.formatDateTime(r.submittedAt);
    document.getElementById("rev-urgent").checked = Boolean(r.urgent);
    document.getElementById("rev-status").value = r.status;
    document.getElementById("rev-note").value = r.staffNote || "";
    document.getElementById("rev-released-to").value = r.releasedTo || r.residentName || "";
    document.getElementById("rev-error").classList.add("d-none");

    document.getElementById("rev-files").innerHTML = r.files
      .map(
        (f) =>
          `<li class="list-group-item px-0 d-flex justify-content-between">
             <span><i class="bi bi-file-earmark-check text-success me-1"></i>${LumboApp.escapeHtml(f.label || "File")}: ${LumboApp.escapeHtml(f.name)}</span>
             <span class="text-muted">${LumboApp.formatFileSize(f.size || 0)}</span>
           </li>`
      )
      .join("");

    reviewModal.show();
  }

  document.getElementById("staff-review-form").addEventListener("submit", async (e) => {
    e.preventDefault();
    const errEl = document.getElementById("rev-error");
    errEl.classList.add("d-none");

    const status = document.getElementById("rev-status").value;
    const staffNote = document.getElementById("rev-note").value;
    const urgent = document.getElementById("rev-urgent").checked;
    const releasedTo = document.getElementById("rev-released-to").value.trim();

    try {
      await LumboAPI.updateRequestByStaff(activeRef, { status, staffNote, urgent, releasedTo });
      requests = await LumboAPI.getAllRequests();
      reviewModal.hide();
      LumboApp.showToast(`Updated ${activeRef} to ${status}.`);
      renderQueue();
    } catch (err) {
      errEl.textContent = err.message;
      errEl.classList.remove("d-none");
    }
  });

  function renderAnnouncements() {
    if (!announcements.length) {
      annEl.innerHTML = `<div class="text-muted small">No active announcements.</div>`;
      return;
    }
    annEl.innerHTML = announcements
      .map(
        (a) => `
      <div class="border rounded-3 p-3 d-flex justify-content-between align-items-center gap-2">
        <div>
          <div class="fw-semibold">${LumboApp.escapeHtml(a.title)}</div>
          <div class="small text-muted">${LumboApp.escapeHtml(a.category)} &middot; ${LumboApp.formatDate(a.publishedAt)}</div>
        </div>
        <button class="btn btn-sm btn-outline-danger btn-withdraw-ann" data-id="${a.id}">Withdraw</button>
      </div>`
      )
      .join("");

    annEl.querySelectorAll(".btn-withdraw-ann").forEach((btn) => {
      btn.addEventListener("click", async () => {
        await LumboAPI.withdrawAnnouncement(btn.getAttribute("data-id"));
        announcements = await LumboAPI.getAnnouncements();
        LumboApp.showToast("Announcement withdrawn.");
        renderAnnouncements();
      });
    });
  }

  document.getElementById("post-ann-form").addEventListener("submit", async (e) => {
    e.preventDefault();
    await LumboAPI.postAnnouncement({
      title: document.getElementById("ann-title").value,
      category: document.getElementById("ann-cat").value,
      summary: document.getElementById("ann-summary").value,
      content: document.getElementById("ann-content").value,
      pinned: document.getElementById("ann-pinned").checked
    });
    e.target.reset();
    postAnnModal.hide();
    announcements = await LumboAPI.getAnnouncements();
    LumboApp.showToast("Announcement published!");
    renderAnnouncements();
  });

  searchInput.addEventListener("input", renderQueue);
  statusSelect.addEventListener("change", renderQueue);
  docSelect.addEventListener("change", renderQueue);
  renderQueue();
  renderAnnouncements();
});
