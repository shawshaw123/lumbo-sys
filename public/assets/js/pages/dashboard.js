document.addEventListener("DOMContentLoaded", async () => {
  const user = await LumboApp.requireResidentAuth("dashboard");
  if (!user) return;

  const res = user.resident || {};
  const fullName = res.full_name || user.display_name || user.username;
  document.getElementById("resident-name").textContent = fullName;
  document.getElementById("resident-purok").textContent =
    `${res.purok || "Barangay Lumbo"} • Resident ID: ${res.resident_id || user.account_id} (${res.verification_status || "Pending"})`;

  if (res.verification_status && res.verification_status !== "Verified") {
    const banner = document.getElementById("action-needed-banner");
    banner.classList.remove("d-none");
    document.getElementById("action-needed-text").textContent =
      `Your resident account is currently "${res.verification_status}". Barangay Personnel must verify your uploaded ID before you can submit document requests.`;
  }

  const [requests, announcements] = await Promise.all([
    LumboAPI.getRequests({ per_page: 50 }),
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

  if (attentionList.length > 0 && res.verification_status === "Verified") {
    const banner = document.getElementById("action-needed-banner");
    banner.classList.remove("d-none");
    document.getElementById("action-needed-text").textContent =
      `You have ${attentionList.length} request(s) marked Returned or Rejected. Read the remarks and resubmit if needed.`;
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
            <div class="fw-bold">${LumboApp.escapeHtml(r.document_name)}</div>
            <div class="small text-muted">Ref: <code>${LumboApp.escapeHtml(r.reference_number)}</code> &middot; ${LumboApp.formatDate(r.date_submitted)}</div>
          </div>
          ${LumboApp.getStatusBadgeHtml(r.status)}
        </div>
        ${
          r.remarks && ["Returned", "Rejected"].includes(r.status)
            ? `<div class="mt-2 p-2 rounded bg-warning-subtle small text-dark">
                 <strong>Remarks:</strong> ${LumboApp.escapeHtml(r.remarks)}
               </div>`
            : ""
        }
      </div>`
      )
      .join("");
  }

  const annContainer = document.getElementById("dashboard-announcements-list");
  annContainer.innerHTML = announcements.length
    ? announcements
        .slice(0, 3)
        .map(
          (a) => `
          <div class="border rounded-3 p-3">
            <div class="d-flex justify-content-between align-items-center mb-1">
              <span class="badge ${a.is_pinned ? "bg-success" : "bg-secondary-subtle text-dark"}">
                ${a.is_pinned ? "Pinned" : LumboApp.escapeHtml(a.category || "General")}
              </span>
              <span class="small text-muted">${LumboApp.formatDate(a.date_posted)}</span>
            </div>
            <div class="fw-semibold mb-1">${LumboApp.escapeHtml(a.title)}</div>
            <p class="small text-muted mb-0">${LumboApp.escapeHtml(a.summary || a.content)}</p>
          </div>`
        )
        .join("")
    : `<div class="text-muted small">No announcements posted yet.</div>`;
});
