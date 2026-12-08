document.addEventListener("DOMContentLoaded", async () => {
  const user = await LumboApp.requireRoleAuth("official", "official");
  if (!user) return;

  const [summary, awaiting, pending] = await Promise.all([
    LumboAPI.getReportSummary(),
    LumboAPI.getReportAwaitingSignature(),
    LumboAPI.getRequests({
      status: "Submitted,Under Review,Approved,For Printing,Ready for Pickup,Returned",
      per_page: 100
    })
  ]);

  const awaitingSig = awaiting.awaiting_signature || [];
  const totals = summary.totals || { received: 0, released: 0 };

  document.getElementById("off-total").textContent = totals.received ?? 0;
  document.getElementById("off-signing").textContent = awaitingSig.length;
  document.getElementById("off-pending").textContent = pending.length;
  document.getElementById("off-released").textContent = totals.released ?? 0;

  const sigList = document.getElementById("off-signing-list");
  sigList.innerHTML = awaitingSig.length
    ? awaitingSig
        .map(
          (r) => `
      <div class="border rounded-3 p-3 d-flex justify-content-between align-items-center">
        <div>
          <div class="fw-bold">${LumboApp.escapeHtml(r.document_name)}</div>
          <div class="small text-muted">
            <code>${LumboApp.escapeHtml(r.control_number || r.reference_number)}</code> &middot;
            ${LumboApp.escapeHtml(r.resident_name || "")}
          </div>
        </div>
        ${LumboApp.getStatusBadgeHtml(r.status || "For Printing")}
      </div>`
        )
        .join("")
    : `<div class="text-muted small">No documents currently awaiting signature.</div>`;

  const items = summary.items || [];
  document.getElementById("off-doc-summary").innerHTML = items.length
    ? items
        .map(
          (d) => `
      <tr>
        <td>${LumboApp.escapeHtml(d.document_name)}</td>
        <td class="text-end fw-semibold">${d.received}</td>
        <td class="text-end text-success fw-semibold">${d.released}</td>
        <td class="text-end">${d.allowed_processing_days} d</td>
      </tr>`
        )
        .join("")
    : `<tr><td colspan="4" class="text-muted text-center">No transactions in this period.</td></tr>`;

  document.getElementById("off-pending-table").innerHTML = pending.length
    ? pending
        .map(
          (r) => `
      <tr>
        <td><code>${LumboApp.escapeHtml(r.reference_number)}</code></td>
        <td>${LumboApp.escapeHtml(r.resident_name || `Resident #${r.resident_id}`)}</td>
        <td>${LumboApp.escapeHtml(r.purok || "Lumbo")}</td>
        <td>${LumboApp.escapeHtml(r.document_name)}</td>
        <td>${LumboApp.getStatusBadgeHtml(r.status)}</td>
        <td>${LumboApp.formatDate(r.date_submitted)}</td>
      </tr>`
        )
        .join("")
    : `<tr><td colspan="6" class="text-muted text-center">No pending requests.</td></tr>`;
});
