document.addEventListener("DOMContentLoaded", async () => {
  const user = await LumboApp.requireRoleAuth("admin", "admin");
  if (!user) return;

  const createModal = new bootstrap.Modal(document.getElementById("createUserModal"));

  async function renderAll() {
    const [users, docTypes, logs] = await Promise.all([
      LumboAPI.getAllUsers(),
      LumboAPI.getDocumentTypes(),
      LumboAPI.getAuditLogs()
    ]);

    document.getElementById("admin-users-table").innerHTML = users
      .map(
        (u) => `
      <tr>
        <td><code>${LumboApp.escapeHtml(u.id)}</code></td>
        <td>${LumboApp.escapeHtml(u.firstName)} ${LumboApp.escapeHtml(u.lastName)}</td>
        <td>${LumboApp.escapeHtml(u.email)}</td>
        <td><span class="badge bg-light text-dark border text-capitalize">${LumboApp.escapeHtml(u.role)}</span></td>
        <td>
          ${u.locked ? `<span class="badge bg-danger">Locked</span>` : u.active ? `<span class="badge bg-success">Active</span>` : `<span class="badge bg-secondary">Inactive</span>`}
        </td>
        <td class="text-end">
          ${u.locked ? `<button class="btn btn-sm btn-warning me-1 btn-user-act" data-id="${u.id}" data-act="unlock">Unlock</button>` : ""}
          <button class="btn btn-sm btn-outline-secondary me-1 btn-user-act" data-id="${u.id}" data-act="resetPassword">Reset PW</button>
          <button class="btn btn-sm btn-outline-danger btn-user-act" data-id="${u.id}" data-act="toggleActive">${u.active ? "Deactivate" : "Activate"}</button>
        </td>
      </tr>`
      )
      .join("");

    document.querySelectorAll(".btn-user-act").forEach((btn) => {
      btn.addEventListener("click", async () => {
        await LumboAPI.toggleUserLockOrActive(btn.getAttribute("data-id"), btn.getAttribute("data-act"));
        LumboApp.showToast("Account updated.");
        renderAll();
      });
    });

    document.getElementById("admin-doctypes-list").innerHTML = docTypes
      .map(
        (d) => `
      <div class="border rounded-3 p-3 d-flex justify-content-between align-items-center">
        <div>
          <div class="fw-bold">${LumboApp.escapeHtml(d.name)}</div>
          <div class="small text-muted">Fee: ${LumboApp.formatPeso(d.fee)} &middot; ${d.processingDays} day(s)</div>
        </div>
        <button class="btn btn-sm ${d.isOffered ? "btn-outline-danger" : "btn-outline-success"} btn-toggle-doc" data-id="${d.id}">
          ${d.isOffered ? "Retire" : "Re-offer"}
        </button>
      </div>`
      )
      .join("");

    document.querySelectorAll(".btn-toggle-doc").forEach((btn) => {
      btn.addEventListener("click", async () => {
        const doc = docTypes.find((d) => d.id === btn.getAttribute("data-id"));
        if (!doc) return;
        await LumboAPI.saveDocumentType({ ...doc, isOffered: !doc.isOffered });
        LumboApp.showToast(`${doc.name} is now ${!doc.isOffered ? "offered" : "retired"}.`);
        renderAll();
      });
    });

    document.getElementById("admin-audit-list").innerHTML = logs
      .map(
        (l) => `
      <div class="border rounded-3 p-2 small">
        <div class="d-flex justify-content-between">
          <strong>${LumboApp.escapeHtml(l.action)}</strong>
          <span class="text-muted">${LumboApp.formatDateTime(l.timestamp)}</span>
        </div>
        <div>${LumboApp.escapeHtml(l.actor)} &rarr; <code>${LumboApp.escapeHtml(l.target)}</code></div>
        <div class="text-muted">${LumboApp.escapeHtml(l.details)}</div>
      </div>`
      )
      .join("");
  }

  document.getElementById("create-user-form").addEventListener("submit", async (e) => {
    e.preventDefault();
    try {
      await LumboAPI.createStaffOrUser({
        firstName: document.getElementById("cu-first").value,
        lastName: document.getElementById("cu-last").value,
        email: document.getElementById("cu-email").value,
        role: document.getElementById("cu-role").value
      });
      e.target.reset();
      createModal.hide();
      LumboApp.showToast("Account created.");
      renderAll();
    } catch (err) {
      LumboApp.showToast(err.message, "danger");
    }
  });

  document.getElementById("btn-backup-db").addEventListener("click", async () => {
    const [users, requests, docTypes, announcements, logs] = await Promise.all([
      LumboAPI.getAllUsers(),
      LumboAPI.getAllRequests(),
      LumboAPI.getDocumentTypes(),
      LumboAPI.getAnnouncements(true),
      LumboAPI.getAuditLogs()
    ]);
    const blob = new Blob([JSON.stringify({ users, requests, docTypes, announcements, logs }, null, 2)], {
      type: "application/json"
    });
    const url = URL.createObjectURL(blob);
    const a = document.createElement("a");
    a.href = url;
    a.download = `lumbo_backup_${new Date().toISOString().slice(0, 10)}.json`;
    a.click();
    URL.revokeObjectURL(url);
    LumboApp.showToast("Database backup downloaded.");
  });

  renderAll();
});
