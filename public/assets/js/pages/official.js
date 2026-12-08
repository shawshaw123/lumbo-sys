document.addEventListener("DOMContentLoaded", async () => {
  const user = await LumboApp.requireRoleAuth("official", "official");
  if (!user) return;

  const [requests, docTypes] = await Promise.all([
    LumboAPI.getAllRequests(),
    LumboAPI.getDocumentTypes()
  ]);

  const awaitingSig = requests.filter((r) => ["Approved", "For Printing"].includes(r.status));
  const pending = requests.filter((r) => LumboAPI.PENDING_STATUSES.includes(r.status));
  const released = requests.filter((r) => r.status === "Released");

  document.getElementById("off-total").textContent = requests.length;
  document.getElementById("off-signing").textContent = awaitingSig.length;
  document.getElementById("off-pending").textContent = pending.length;
  document.getElementById("off-released").textContent = released.length;

  const sigList = document.getElementById("off-signing-list");
  sigList.innerHTML = awaitingSig.length
    ? awaitingSig
        .map(
          (r) => `
      <div class="border rounded-3 p-3 d-flex justify-content-between align-items-center">
        <div>
          <div class="fw-bold">${LumboApp.escapeHtml(r.docTypeName)}</div>
          <div class="small text-muted"><code>${LumboApp.escapeHtml(r.refNumber)}</code> &middot; ${LumboApp.escapeHtml(r.residentName || r.userId)}</div>
        </div>
        ${LumboApp.getStatusBadgeHtml(r.status)}
      </div>`
        )
        .join("")
    : `<div class="text-muted small">No documents currently awaiting signature.</div>`;

  document.getElementById("off-doc-summary").innerHTML = docTypes
    .map((d) => {
      const rec = requests.filter((r) => r.docTypeId === d.id).length;
      const rel = requests.filter((r) => r.docTypeId === d.id && r.status === "Released").length;
      return `
      <tr>
        <td>${LumboApp.escapeHtml(d.name)}</td>
        <td class="text-end fw-semibold">${rec}</td>
        <td class="text-end text-success fw-semibold">${rel}</td>
        <td class="text-end">${d.processingDays} d</td>
      </tr>`;
    })
    .join("");

  document.getElementById("off-pending-table").innerHTML = pending
    .map(
      (r) => `
      <tr>
        <td><code>${LumboApp.escapeHtml(r.refNumber)}</code></td>
        <td>${LumboApp.escapeHtml(r.residentName || r.userId)}</td>
        <td>${LumboApp.escapeHtml(r.purok || "Lumbo")}</td>
        <td>${LumboApp.escapeHtml(r.docTypeName)}</td>
        <td>${LumboApp.getStatusBadgeHtml(r.status)}</td>
        <td>${LumboApp.formatDate(r.submittedAt)}</td>
      </tr>`
    )
    .join("");
});
