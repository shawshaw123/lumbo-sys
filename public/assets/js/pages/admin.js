document.addEventListener("DOMContentLoaded", async () => {
  const user = await LumboApp.requireRoleAuth("admin", "admin");
  if (!user) return;

  const createModal = new bootstrap.Modal(document.getElementById("createUserModal"));

  async function renderAll() {
    const [users, docTypes, logs] = await Promise.all([
      LumboAPI.getUsers({ per_page: 100 }),
      LumboAPI.getDocumentTypes(true),
      LumboAPI.getAuditLogs({ per_page: 50 })
    ]);

    document.getElementById("admin-users-table").innerHTML = users
      .map((u) => {
        const isActive = u.account_status === "Active";
        return `
      <tr>
        <td><code>${LumboApp.escapeHtml(u.account_id)}</code></td>
        <td>${LumboApp.escapeHtml(u.display_name || u.username)}</td>
        <td><code>${LumboApp.escapeHtml(u.username)}</code></td>
        <td><span class="badge bg-light text-dark border">${LumboApp.escapeHtml(u.role)}</span></td>
        <td>
          ${u.is_locked ? `<span class="badge bg-danger">Locked</span>` : isActive ? `<span class="badge bg-success">Active</span>` : `<span class="badge bg-secondary">Inactive</span>`}
        </td>
        <td class="text-end">
          <button class="btn btn-sm btn-outline-secondary me-1 btn-user-reset" data-id="${u.account_id}">
            ${u.is_locked ? "Unlock &amp; Reset PW" : "Reset PW"}
          </button>
          <button class="btn btn-sm btn-outline-danger btn-user-toggle" data-id="${u.account_id}" data-next="${isActive ? "Inactive" : "Active"}">
            ${isActive ? "Deactivate" : "Activate"}
          </button>
        </td>
      </tr>`;
      })
      .join("");

    document.querySelectorAll(".btn-user-reset").forEach((btn) => {
      btn.addEventListener("click", async () => {
        try {
          await LumboAPI.resetUserPassword(btn.getAttribute("data-id"), "Password123!");
          LumboApp.showToast("Password reset to Password123! (and account unlocked).");
          renderAll();
        } catch (err) {
          LumboApp.showToast(err.message, "danger");
        }
      });
    });

    document.querySelectorAll(".btn-user-toggle").forEach((btn) => {
      btn.addEventListener("click", async () => {
        try {
          await LumboAPI.updateUser(btn.getAttribute("data-id"), {
            account_status: btn.getAttribute("data-next")
          });
          LumboApp.showToast("Account status updated.");
          renderAll();
        } catch (err) {
          LumboApp.showToast(err.message, "danger");
        }
      });
    });

    document.getElementById("admin-doctypes-list").innerHTML = docTypes
      .map(
        (d) => `
      <div class="border rounded-3 p-3 d-flex justify-content-between align-items-center">
        <div>
          <div class="fw-bold">${LumboApp.escapeHtml(d.document_name)}</div>
          <div class="small text-muted">Fee: ${LumboApp.formatPeso(d.fee)} &middot; ${d.processing_days} day(s)</div>
        </div>
        <button class="btn btn-sm ${d.is_offered ? "btn-outline-danger" : "btn-outline-success"} btn-toggle-doc" data-id="${d.document_type_id}">
          ${d.is_offered ? "Retire" : "Re-offer"}
        </button>
      </div>`
      )
      .join("");

    document.querySelectorAll(".btn-toggle-doc").forEach((btn) => {
      btn.addEventListener("click", async () => {
        const id = Number(btn.getAttribute("data-id"));
        const doc = docTypes.find((d) => Number(d.document_type_id) === id);
        if (!doc) return;
        try {
          await LumboAPI.updateDocumentType(id, { is_offered: !doc.is_offered });
          LumboApp.showToast(`${doc.document_name} is now ${!doc.is_offered ? "offered" : "retired"}.`);
          renderAll();
        } catch (err) {
          LumboApp.showToast(err.message, "danger");
        }
      });
    });

    document.getElementById("admin-audit-list").innerHTML = logs.length
      ? logs
          .map(
            (l) => `
      <div class="border rounded-3 p-2 small">
        <div class="d-flex justify-content-between">
          <strong>${LumboApp.escapeHtml(l.action)}</strong>
          <span class="text-muted">${LumboApp.formatDateTime(l.date_time)}</span>
        </div>
        <div>${LumboApp.escapeHtml(l.actor)} &rarr; <code>${LumboApp.escapeHtml(l.reference_number || l.table_affected || "-")}</code></div>
        <div class="text-muted">${LumboApp.escapeHtml(l.details || "")}</div>
      </div>`
          )
          .join("")
      : `<div class="text-muted small">No audit entries found.</div>`;
  }

  document.getElementById("create-user-form").addEventListener("submit", async (e) => {
    e.preventDefault();
    try {
      await LumboAPI.createUser({
        display_name: document.getElementById("cu-display-name").value.trim(),
        username: document.getElementById("cu-username").value.trim(),
        role: document.getElementById("cu-role").value,
        temporary_password: document.getElementById("cu-password").value
      });
      e.target.reset();
      document.getElementById("cu-password").value = "Password123!";
      createModal.hide();
      LumboApp.showToast("Account created.");
      renderAll();
    } catch (err) {
      LumboApp.showToast(err.message, "danger");
    }
  });

  const backupBtn = document.getElementById("btn-backup-db");
  backupBtn.addEventListener("click", async () => {
    backupBtn.disabled = true;
    try {
      const backup = await LumboAPI.createBackup();
      LumboApp.showToast(`Backup created: ${backup.name}`);
      if (backup.download_url) {
        const a = document.createElement("a");
        a.href = backup.download_url;
        a.download = backup.name;
        document.body.appendChild(a);
        a.click();
        a.remove();
      }
    } catch (err) {
      LumboApp.showToast(err.message, "danger");
    } finally {
      backupBtn.disabled = false;
    }
  });

  renderAll();
});
