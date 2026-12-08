document.addEventListener("DOMContentLoaded", async () => {
  const user = await LumboApp.requireRoleAuth("official", "official");
  if (!user) return;

  const today = new Date();
  const yyyy = today.getFullYear();
  const mm = String(today.getMonth() + 1).padStart(2, "0");
  const dd = String(today.getDate()).padStart(2, "0");

  const fromInput = document.getElementById("off-date-from");
  const toInput = document.getElementById("off-date-to");
  fromInput.value = `${yyyy}-${mm}-01`;
  toInput.value = `${yyyy}-${mm}-${dd}`;

  function updateCsvLinks(params) {
    const qs = new URLSearchParams({ ...params, format: "csv" }).toString();
    document.getElementById("csv-awaiting").href = `/api/reports/awaiting-signature?${qs}`;
    document.getElementById("csv-summary").href = `/api/reports/summary?${qs}`;
    document.getElementById("csv-transactions").href = `/api/reports/transactions?${qs}`;
    document.getElementById("csv-purok").href = `/api/reports/purok?format=csv`;
  }

  async function loadReports() {
    const errEl = document.getElementById("off-date-error");
    errEl.classList.add("d-none");

    const params = {
      date_from: fromInput.value,
      date_to: toInput.value
    };
    updateCsvLinks(params);

    try {
      const [summary, awaiting, pending, txns, purokReport] = await Promise.all([
        LumboAPI.getReportSummary(params),
        LumboAPI.getReportAwaitingSignature(params),
        LumboAPI.getRequests({
          status: "Submitted,Under Review,Approved,For Printing,Ready for Pickup,Returned",
          per_page: 100
        }),
        LumboAPI.getReportTransactions(params),
        LumboAPI.getReportPurok()
      ]);

      document.getElementById("off-period-label").textContent =
        `Showing period: ${params.date_from || "Start"} to ${params.date_to || "Today"}`;

      const awaitingSig = awaiting.awaiting_signature || [];
      const totals = summary.totals || { received: 0, released: 0, returned: 0, rejected: 0 };

      document.getElementById("off-total").textContent = totals.received ?? 0;
      document.getElementById("off-signing").textContent = awaitingSig.length;
      document.getElementById("off-pending").textContent = pending.length;
      document.getElementById("off-released").textContent = totals.released ?? 0;

      // Awaiting Signature
      const sigList = document.getElementById("off-signing-list");
      sigList.innerHTML = awaitingSig.length
        ? awaitingSig
            .map(
              (r) => `
          <div class="border rounded-3 p-3 d-flex justify-content-between align-items-center gap-2">
            <div>
              <div class="fw-bold">${LumboApp.escapeHtml(r.document_name)}</div>
              <div class="small text-muted">
                <code>${LumboApp.escapeHtml(r.control_number || r.reference_number)}</code> &middot;
                ${LumboApp.escapeHtml(r.resident_name || "")}
              </div>
            </div>
            <div class="d-flex align-items-center gap-2">
              ${LumboApp.getStatusBadgeHtml(r.status || "For Printing")}
              ${
                r.issuance_id
                  ? `<a href="/api/documents/${r.issuance_id}/print" target="_blank" class="btn btn-sm btn-outline-primary">View</a>`
                  : ""
              }
            </div>
          </div>`
            )
            .join("")
        : `<div class="text-muted small">No documents currently awaiting signature.</div>`;

      // Summary by Document Type
      const items = summary.items || [];
      const summaryBody = document.getElementById("off-doc-summary");
      if (!items.length || Number(totals.received) === 0) {
        summaryBody.innerHTML = `<tr><td colspan="6" class="text-muted text-center py-3">No transactions in this period.</td></tr>`;
      } else {
        summaryBody.innerHTML =
          items
            .map(
              (d) => `
          <tr>
            <td>${LumboApp.escapeHtml(d.document_name)}</td>
            <td class="text-end fw-semibold">${d.received}</td>
            <td class="text-end text-success fw-semibold">${d.released}</td>
            <td class="text-end">${d.returned ?? 0}</td>
            <td class="text-end">${d.rejected ?? 0}</td>
            <td class="text-end">${d.avg_processing_days ?? 0} / ${d.allowed_processing_days} d</td>
          </tr>`
            )
            .join("") +
          `<tr class="table-light fw-bold">
            <td>Total</td>
            <td class="text-end">${totals.received ?? 0}</td>
            <td class="text-end text-success">${totals.released ?? 0}</td>
            <td class="text-end">${totals.returned ?? 0}</td>
            <td class="text-end">${totals.rejected ?? 0}</td>
            <td class="text-end">—</td>
          </tr>`;
      }

      // Pending Transactions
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

      // Transaction Log
      const txnItems = txns.items || [];
      document.getElementById("off-transactions-table").innerHTML = txnItems.length
        ? txnItems
            .map(
              (t) => `
          <tr>
            <td><code>${LumboApp.escapeHtml(t.reference_number)}</code></td>
            <td>${LumboApp.escapeHtml(t.document_name)}</td>
            <td>${LumboApp.escapeHtml(t.resident_name || "")}</td>
            <td>${LumboApp.escapeHtml(t.purok || "")}</td>
            <td>${LumboApp.getStatusBadgeHtml(t.status)}</td>
            <td class="small">${LumboApp.formatDate(t.date_submitted)}</td>
            <td><code>${LumboApp.escapeHtml(t.control_number || "—")}</code></td>
            <td class="small">${LumboApp.formatDate(t.date_released)}</td>
            <td class="small">${LumboApp.escapeHtml(t.received_by || "—")}</td>
          </tr>`
            )
            .join("")
        : `<tr><td colspan="9" class="text-muted text-center py-3">No transactions in this period.</td></tr>`;

      // Per-Purok Report
      document.getElementById("off-purok-asof").textContent = purokReport.as_of
        ? `As of ${LumboApp.formatDateTime(purokReport.as_of)}`
        : "";
      const purokItems = purokReport.items || [];
      const pTotals = purokReport.totals || { residents: 0, verified_residents: 0, households: 0 };
      document.getElementById("off-purok-table").innerHTML = purokItems.length
        ? purokItems
            .map(
              (p) => `
          <tr>
            <td class="fw-semibold">${LumboApp.escapeHtml(p.purok)}</td>
            <td class="text-end">${p.residents ?? 0}</td>
            <td class="text-end text-success fw-semibold">${p.verified_residents ?? 0}</td>
            <td class="text-end">${p.households ?? 0}</td>
          </tr>`
            )
            .join("") +
          `<tr class="table-light fw-bold">
            <td>Total</td>
            <td class="text-end">${pTotals.residents ?? 0}</td>
            <td class="text-end text-success">${pTotals.verified_residents ?? 0}</td>
            <td class="text-end">${pTotals.households ?? 0}</td>
          </tr>`
        : `<tr><td colspan="4" class="text-muted text-center py-3">No purok data available.</td></tr>`;
    } catch (err) {
      errEl.textContent = err.message;
      errEl.classList.remove("d-none");
    }
  }

  document.getElementById("off-date-form").addEventListener("submit", (e) => {
    e.preventDefault();
    loadReports();
  });

  loadReports();
});
