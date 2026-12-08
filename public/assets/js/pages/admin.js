document.addEventListener("DOMContentLoaded", async () => {
  const user = await LumboApp.requireRoleAuth("admin", "admin");
  if (!user) return;

  const createModal = new bootstrap.Modal(document.getElementById("createUserModal"));
  const restoreModal = new bootstrap.Modal(document.getElementById("restoreModal"));

  function getAuditFilters() {
    return {
      account_id: document.getElementById("audit-filter-user").value,
      action: document.getElementById("audit-filter-action").value,
      reference: document.getElementById("audit-filter-ref").value.trim(),
      date_from: document.getElementById("audit-filter-from").value,
      date_to: document.getElementById("audit-filter-to").value,
      per_page: 100
    };
  }

  function updateAuditCsvHref(filters) {
    const qs = new URLSearchParams();
    Object.entries(filters).forEach(([k, v]) => {
      if (v && k !== "per_page") qs.set(k, v);
    });
    qs.set("format", "csv");
    document.getElementById("btn-audit-csv").href = `/api/audit?${qs.toString()}`;
  }

  async function renderAuditOnly() {
    const filters = getAuditFilters();
    updateAuditCsvHref(filters);
    const logs = await LumboAPI.getAuditLogs(filters);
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
      : `<div class="text-muted small">No audit entries match these filters.</div>`;
  }

  async function renderBackupsOnly() {
    const backups = await LumboAPI.getBackups();
    const tbody = document.getElementById("admin-backups-table");
    const select = document.getElementById("restore-server-select");

    select.innerHTML =
      `<option value="">-- Or upload a .sql file below --</option>` +
      backups.map((b) => `<option value="${LumboApp.escapeHtml(b.name)}">${LumboApp.escapeHtml(b.name)} (${LumboApp.escapeHtml(b.label || "manual")})</option>`).join("");

    tbody.innerHTML = backups.length
      ? backups
          .map(
            (b) => `
      <tr>
        <td><code>${LumboApp.escapeHtml(b.name)}</code></td>
        <td><span class="badge bg-light text-dark border">${LumboApp.escapeHtml(b.label || "manual")}</span></td>
        <td class="small">${LumboApp.formatFileSize(b.size_bytes || 0)}</td>
        <td class="small">${LumboApp.formatDateTime(b.created_at)}</td>
        <td class="text-end">
          <a href="${LumboApp.escapeHtml(b.download_url)}" class="btn btn-sm btn-outline-secondary me-1">
            <i class="bi bi-download me-1"></i>Download
          </a>
          <button type="button" class="btn btn-sm btn-outline-danger btn-row-restore" data-name="${LumboApp.escapeHtml(b.name)}">
            Restore
          </button>
        </td>
      </tr>`
          )
          .join("")
      : `<tr><td colspan="5" class="text-center text-muted py-3">No backups found yet.</td></tr>`;

    tbody.querySelectorAll(".btn-row-restore").forEach((btn) => {
      btn.addEventListener("click", () => openRestoreModal(btn.getAttribute("data-name")));
    });
  }

  function openRestoreModal(preselectName = "") {
    document.getElementById("restore-error").classList.add("d-none");
    document.getElementById("restore-form").reset();
    if (preselectName) {
      document.getElementById("restore-server-select").value = preselectName;
    }
    restoreModal.show();
  }

  async function renderAll() {
    const [users, docTypes, auditActions] = await Promise.all([
      LumboAPI.getUsers({ per_page: 100 }),
      LumboAPI.getDocumentTypes(true),
      LumboAPI.getAuditActions()
    ]);

    const userSelect = document.getElementById("audit-filter-user");
    const prevUser = userSelect.value;
    userSelect.innerHTML =
      `<option value="">All Users</option>` +
      users
        .map((u) => `<option value="${u.account_id}">${LumboApp.escapeHtml(u.display_name || u.username)} (@${LumboApp.escapeHtml(u.username)})</option>`)
        .join("");
    userSelect.value = prevUser;

    const actionSelect = document.getElementById("audit-filter-action");
    const prevAction = actionSelect.value;
    actionSelect.innerHTML =
      `<option value="">All Actions</option>` +
      auditActions.map((a) => `<option value="${LumboApp.escapeHtml(a)}">${LumboApp.escapeHtml(a)}</option>`).join("");
    actionSelect.value = prevAction;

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

    await Promise.all([renderAuditOnly(), renderBackupsOnly()]);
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

  document.getElementById("audit-filter-form").addEventListener("submit", (e) => {
    e.preventDefault();
    renderAuditOnly().catch((err) => LumboApp.showToast(err.message, "danger"));
  });

  document.getElementById("audit-filter-reset").addEventListener("click", () => {
    document.getElementById("audit-filter-form").reset();
    renderAuditOnly().catch((err) => LumboApp.showToast(err.message, "danger"));
  });

  const backupBtn = document.getElementById("btn-backup-db");
  backupBtn.addEventListener("click", async () => {
    backupBtn.disabled = true;
    const origHtml = backupBtn.innerHTML;
    backupBtn.innerHTML = `<span class="spinner-border spinner-border-sm me-1"></span>Backing up...`;
    try {
      const backup = await LumboAPI.createBackup();
      LumboApp.showToast(`Backup created: ${backup.name}`);
      await renderBackupsOnly();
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
      backupBtn.innerHTML = origHtml;
    }
  });

  document.getElementById("btn-open-restore").addEventListener("click", () => openRestoreModal());

  document.getElementById("restore-form").addEventListener("submit", async (e) => {
    e.preventDefault();
    const errEl = document.getElementById("restore-error");
    errEl.classList.add("d-none");

    const serverBackup = document.getElementById("restore-server-select").value;
    const file = document.getElementById("restore-file-input").files[0];
    const confirmText = document.getElementById("restore-confirm-input").value.trim();

    if (!serverBackup && !file) {
      errEl.textContent = "Select a server backup or upload a .sql file.";
      errEl.classList.remove("d-none");
      return;
    }
    if (confirmText !== "RESTORE") {
      errEl.textContent = 'You must type RESTORE exactly to confirm.';
      errEl.classList.remove("d-none");
      return;
    }

    const submitBtn = document.getElementById("btn-confirm-restore");
    submitBtn.disabled = true;
    try {
      let res;
      if (file) {
        const form = new FormData();
        form.append("backup_file", file);
        form.append("confirm", confirmText);
        res = await LumboAPI.restoreBackup(form);
      } else {
        res = await LumboAPI.restoreBackup({ backup: serverBackup, confirm: confirmText });
      }
      restoreModal.hide();
      if (res.logged_out) {
        window.location.href = "index.html";
        return;
      }
      LumboApp.showToast(`Restored from ${res.restored_from}. Safety copy: ${res.safety_backup}`);
      await renderAll();
    } catch (err) {
      errEl.textContent = err.message;
      errEl.classList.remove("d-none");
    } finally {
      submitBtn.disabled = false;
    }
  });

  renderAll();
});
