document.addEventListener("DOMContentLoaded", async () => {
  const user = await LumboApp.requireResidentAuth("dashboard");
  if (!user) return;

  document.getElementById("resident-name").textContent = `${user.firstName} ${user.lastName}`;
  document.getElementById("resident-purok").textContent = `${user.purok} • ID: ${user.id}`;

  const [requests, announcements] = await Promise.all([
    LumboAPI.getMyRequests(),
    LumboAPI.getAnnouncements()
  ]);

  const activeCount = requests.filter((r) =>
    ["Submitted", "Under Review", "Approved", "For Printing"].includes(r.status)
  ).length;
  const pickupCount = requests.filter((r) => r.status === "Ready for Pickup").length;
  const attentionList = requests.filter((r) => ["Returned", "Rejected"].includes(r.status));
  const releasedCount = requests.filter((r) => r.status === "Released").length;

  document.getElementById("stat-active").textContent = activeCount;
  document.getElementById("stat-pickup").textContent = pickupCount;
  document.getElementById("stat-attention").textContent = attentionList.length;
  document.getElementById("stat-released").textContent = releasedCount;

  if (attentionList.length > 0) {
    const banner = document.getElementById("action-needed-banner");
    banner.classList.remove("d-none");
    document.getElementById("action-needed-text").textContent =
      `You have ${attentionList.length} request(s) marked Returned or Rejected. Read the staff note and resubmit.`;
  }

  const reqContainer = document.getElementById("recent-requests-list");
  const recent = requests.slice(0, 4);
  if (recent.length === 0) {
    reqContainer.innerHTML = `
      <div class="text-center py-4 text-muted">
        <i class="bi bi-file-earmark-text fs-2 d-block mb-2"></i>
        No document requests yet. <a href="request-document.html">Submit your first request</a>.
      </div>`;
  } else {
    reqContainer.innerHTML = recent
      .map(
        (r) => `
      <div class="border rounded-3 p-3">
        <div class="d-flex flex-wrap justify-content-between align-items-start gap-2">
          <div>
            <div class="fw-bold">${LumboApp.escapeHtml(r.docTypeName)}</div>
            <div class="small text-muted">Ref: <code>${LumboApp.escapeHtml(r.refNumber)}</code> &middot; ${LumboApp.formatDate(r.submittedAt)}</div>
          </div>
          ${LumboApp.getStatusBadgeHtml(r.status)}
        </div>
        ${
          r.staffNote && ["Returned", "Rejected"].includes(r.status)
            ? `<div class="mt-2 p-2 rounded bg-warning-subtle small text-dark">
                 <strong>Staff Note:</strong> ${LumboApp.escapeHtml(r.staffNote)}
               </div>`
            : ""
        }
      </div>`
      )
      .join("");
  }

  const annContainer = document.getElementById("dashboard-announcements-list");
  annContainer.innerHTML = announcements
    .slice(0, 3)
    .map(
      (a) => `
      <div class="border rounded-3 p-3">
        <div class="d-flex justify-content-between align-items-center mb-1">
          <span class="badge ${a.pinned ? "bg-success" : "bg-secondary-subtle text-dark"}">
            ${a.pinned ? "Pinned" : LumboApp.escapeHtml(a.category)}
          </span>
          <span class="small text-muted">${LumboApp.formatDate(a.publishedAt)}</span>
        </div>
        <div class="fw-semibold mb-1">${LumboApp.escapeHtml(a.title)}</div>
        <p class="small text-muted mb-0">${LumboApp.escapeHtml(a.summary)}</p>
      </div>`
    )
    .join("");
});
