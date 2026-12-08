/**
 * Barangay Lumbo System — Shared UI, Role Auth Guard, File Validation & 20-Min Session Timeout
 */

const LumboApp = (() => {
  const SESSION_TIMEOUT_MS = 20 * 60 * 1000;
  const WARNING_BEFORE_MS = 2 * 60 * 1000;
  const MAX_FILE_BYTES = 5 * 1024 * 1024;
  const ALLOWED_MIME_TYPES = ["image/jpeg", "image/png", "application/pdf"];
  const ALLOWED_EXTENSIONS = [".jpg", ".jpeg", ".png", ".pdf"];

  let inactivityCheckTimer = null;
  let lastActivityAt = Date.now();
  let warningShown = false;

  function formatPeso(amount) {
    if (Number(amount) === 0) return "Free";
    return `₱${Number(amount).toLocaleString("en-PH", { minimumFractionDigits: 2 })}`;
  }

  function formatDate(isoStr) {
    if (!isoStr) return "—";
    return new Date(isoStr).toLocaleDateString("en-PH", { year: "numeric", month: "short", day: "numeric" });
  }

  function formatDateTime(isoStr) {
    if (!isoStr) return "—";
    return new Date(isoStr).toLocaleString("en-PH", {
      year: "numeric", month: "short", day: "numeric", hour: "numeric", minute: "2-digit"
    });
  }

  function formatFileSize(bytes) {
    if (bytes < 1024) return `${bytes} B`;
    if (bytes < 1024 * 1024) return `${(bytes / 1024).toFixed(1)} KB`;
    return `${(bytes / (1024 * 1024)).toFixed(2)} MB`;
  }

  function escapeHtml(str) {
    if (str === null || str === undefined) return "";
    return String(str)
      .replace(/&/g, "&amp;")
      .replace(/</g, "&lt;")
      .replace(/>/g, "&gt;")
      .replace(/"/g, "&quot;")
      .replace(/'/g, "&#039;");
  }

  function validateFile(file, allowedTypes = ALLOWED_MIME_TYPES) {
    if (!file) return { valid: false, error: "Please select a file." };
    const ext = "." + file.name.split(".").pop().toLowerCase();
    const typeOk = allowedTypes.includes(file.type) || ALLOWED_EXTENSIONS.includes(ext);
    if (!typeOk) {
      return { valid: false, error: `"${file.name}" is not supported. Only JPG, PNG, or PDF files are allowed.` };
    }
    if (file.size > MAX_FILE_BYTES) {
      return { valid: false, error: `"${file.name}" exceeds the 5 MB limit (${formatFileSize(file.size)}).` };
    }
    return { valid: true };
  }

  function getStatusBadgeHtml(status) {
    const map = {
      "Submitted": { cls: "status-submitted", icon: "bi-send-check" },
      "Under Review": { cls: "status-under-review", icon: "bi-hourglass-split" },
      "Approved": { cls: "status-approved", icon: "bi-check-circle" },
      "For Printing": { cls: "status-for-printing", icon: "bi-printer" },
      "Ready for Pickup": { cls: "status-ready-for-pickup", icon: "bi-bag-check" },
      "Released": { cls: "status-released", icon: "bi-patch-check" },
      "Returned": { cls: "status-returned", icon: "bi-arrow-return-left" },
      "Rejected": { cls: "status-rejected", icon: "bi-x-circle" }
    };
    const meta = map[status] || { cls: "status-released", icon: "bi-info-circle" };
    return `<span class="status-badge ${meta.cls}"><i class="bi ${meta.icon}"></i>${escapeHtml(status)}</span>`;
  }

  function getNavLinksForRole(role, activePage) {
    if (role === "resident") {
      return [
        { key: "dashboard", href: "dashboard.html", icon: "bi-house-door", label: "Dashboard" },
        { key: "request", href: "request-document.html", icon: "bi-file-earmark-plus", label: "Request Document" },
        { key: "requests", href: "requests.html", icon: "bi-clock-history", label: "My Requests" },
        { key: "announcements", href: "announcements.html", icon: "bi-megaphone", label: "Announcements" },
        { key: "profile", href: "profile.html", icon: "bi-person-circle", label: "Profile" }
      ];
    }
    if (role === "personnel") {
      return [{ key: "staff", href: "staff.html", icon: "bi-inboxes", label: "Staff Console" }];
    }
    if (role === "official") {
      return [{ key: "official", href: "official.html", icon: "bi-bar-chart-line", label: "Official Overview (View-Only)" }];
    }
    if (role === "admin") {
      return [{ key: "admin", href: "admin.html", icon: "bi-gear", label: "System Admin" }];
    }
    return [];
  }

  function renderNavbar(activePage, user) {
    const navMount = document.getElementById("navbar-mount");
    if (!navMount) return;

    const fullName = user
      ? user.display_name || user.resident?.full_name || user.username || "User"
      : "User";
    const roleKey = user?.roleKey;
    const roleLabel = {
      resident: "Resident",
      personnel: "Barangay Personnel",
      official: "Barangay Official",
      admin: "System Admin"
    }[roleKey] || "Portal";

    const links = getNavLinksForRole(roleKey, activePage);
    const homeHref = LumboAPI.ROLE_HOME[roleKey] || "index.html";

    navMount.innerHTML = `
      <nav class="navbar navbar-expand-lg navbar-dark navbar-lumbo sticky-top">
        <div class="container">
          <a class="navbar-brand d-flex align-items-center gap-2" href="${homeHref}">
            <span class="brand-seal"><i class="bi bi-shield-check"></i></span>
            <span>Barangay Lumbo</span>
          </a>
          <button class="navbar-toggler border-0" type="button" data-bs-toggle="collapse" data-bs-target="#lumboNav">
            <span class="navbar-toggler-icon"></span>
          </button>
          <div class="collapse navbar-collapse" id="lumboNav">
            <ul class="navbar-nav me-auto mb-2 mb-lg-0 gap-lg-1">
              ${links
                .map(
                  (l) => `
                <li class="nav-item">
                  <a class="nav-link ${activePage === l.key ? "active" : ""}" href="${l.href}">
                    <i class="bi ${l.icon} me-1"></i>${l.label}
                  </a>
                </li>`
                )
                .join("")}
            </ul>
            <div class="d-flex align-items-center gap-2 flex-wrap">
              <span class="badge bg-warning text-dark">${roleLabel}</span>
              <span class="session-pill" title="Session expires after 20 minutes of inactivity">
                <i class="bi bi-clock"></i>
                <span id="session-countdown">20:00</span>
              </span>
              <span class="text-white-50 small d-none d-xl-inline">${escapeHtml(fullName)}</span>
              <button id="btn-logout" class="btn btn-sm btn-outline-light">
                <i class="bi bi-box-arrow-right me-1"></i>Sign Out
              </button>
            </div>
          </div>
        </div>
      </nav>
    `;

    document.getElementById("btn-logout")?.addEventListener("click", async () => {
      await LumboAPI.logout();
      window.location.href = "index.html";
    });
  }

  function renderFooter() {
    const footerMount = document.getElementById("footer-mount");
    if (!footerMount) return;
    footerMount.innerHTML = `
      <footer class="footer-lumbo py-3 mt-5">
        <div class="container d-flex flex-column flex-md-row justify-content-between align-items-center gap-2">
          <div>
            <strong>Barangay Lumbo System</strong> &middot; Office Hours: Mon–Fri, 8:00 AM – 5:00 PM
          </div>
          <div class="small">
            Session auto-locks after 20 minutes of inactivity &middot; Role-protected access
          </div>
        </div>
      </footer>
    `;
  }

  function ensureToastContainer() {
    let container = document.getElementById("lumbo-toast-container");
    if (!container) {
      container = document.createElement("div");
      container.id = "lumbo-toast-container";
      container.className = "toast-container position-fixed bottom-0 end-0 p-3";
      container.style.zIndex = "1085";
      document.body.appendChild(container);
    }
    return container;
  }

  function showToast(message, variant = "success") {
    const container = ensureToastContainer();
    const bgMap = {
      success: "text-bg-success",
      danger: "text-bg-danger",
      warning: "text-bg-warning",
      info: "text-bg-primary"
    };
    const el = document.createElement("div");
    el.className = `toast align-items-center ${bgMap[variant] || "text-bg-dark"} border-0`;
    el.setAttribute("role", "alert");
    el.innerHTML = `
      <div class="d-flex">
        <div class="toast-body">${escapeHtml(message)}</div>
        <button type="button" class="btn-close btn-close-white me-2 m-auto" data-bs-dismiss="toast"></button>
      </div>
    `;
    container.appendChild(el);
    const toast = new bootstrap.Toast(el, { delay: 4000 });
    toast.show();
    el.addEventListener("hidden.bs.toast", () => el.remove());
  }

  function ensureTimeoutModal() {
    if (document.getElementById("sessionTimeoutModal")) return;
    const wrapper = document.createElement("div");
    wrapper.innerHTML = `
      <div class="modal fade" id="sessionTimeoutModal" tabindex="-1" data-bs-backdrop="static">
        <div class="modal-dialog modal-dialog-centered">
          <div class="modal-content">
            <div class="modal-header bg-warning-subtle">
              <h5 class="modal-title"><i class="bi bi-exclamation-triangle me-2"></i>Session Expiring Soon</h5>
            </div>
            <div class="modal-body">
              <p class="mb-0">For your security, your Barangay Lumbo session will automatically end after 20 minutes of inactivity. Click <strong>Stay Signed In</strong> to continue.</p>
            </div>
            <div class="modal-footer">
              <button type="button" class="btn btn-outline-secondary" id="btn-timeout-logout">Sign Out</button>
              <button type="button" class="btn btn-lumbo" id="btn-timeout-stay">Stay Signed In</button>
            </div>
          </div>
        </div>
      </div>
    `;
    document.body.appendChild(wrapper.firstElementChild);

    document.getElementById("btn-timeout-stay").addEventListener("click", async () => {
      lastActivityAt = Date.now();
      warningShown = false;
      bootstrap.Modal.getInstance(document.getElementById("sessionTimeoutModal"))?.hide();
      try {
        await LumboAPI.getMe({ redirectOn401: true });
      } catch {
        // 401 handler redirects if session already expired on server
      }
    });

    document.getElementById("btn-timeout-logout").addEventListener("click", async () => {
      await LumboAPI.logout();
      window.location.href = "index.html?reason=timeout";
    });
  }

  function startInactivityWatcher() {
    ensureTimeoutModal();
    lastActivityAt = Date.now();
    const events = ["click", "keydown", "mousemove", "scroll", "touchstart"];
    const onActivity = () => {
      if (!warningShown) lastActivityAt = Date.now();
    };
    events.forEach((evt) => window.addEventListener(evt, onActivity, { passive: true }));

    if (inactivityCheckTimer) clearInterval(inactivityCheckTimer);
    inactivityCheckTimer = setInterval(async () => {
      const elapsed = Date.now() - lastActivityAt;
      const remaining = Math.max(0, SESSION_TIMEOUT_MS - elapsed);

      const countdownEl = document.getElementById("session-countdown");
      if (countdownEl) {
        const mins = Math.floor(remaining / 60000);
        const secs = Math.floor((remaining % 60000) / 1000);
        countdownEl.textContent = `${String(mins).padStart(2, "0")}:${String(secs).padStart(2, "0")}`;
      }

      if (remaining === 0) {
        clearInterval(inactivityCheckTimer);
        await LumboAPI.logout();
        window.location.href = "index.html?reason=timeout";
      } else if (remaining <= WARNING_BEFORE_MS && !warningShown) {
        warningShown = true;
        new bootstrap.Modal(document.getElementById("sessionTimeoutModal")).show();
      }
    }, 1000);
  }

  async function requireRoleAuth(allowedRole, activePage) {
    const user = await LumboAPI.getMe({ redirectOn401: true });
    if (!user) {
      window.location.href = "index.html";
      return null;
    }
    if (user.roleKey !== allowedRole) {
      window.location.href = LumboAPI.ROLE_HOME[user.roleKey] || "index.html?reason=denied";
      return null;
    }

    renderNavbar(activePage, user);
    renderFooter();
    startInactivityWatcher();
    return user;
  }

  function renderPublicNavbar(activePage) {
    const navMount = document.getElementById("navbar-mount");
    if (!navMount) return;
    navMount.innerHTML = `
      <nav class="navbar navbar-expand-lg navbar-dark navbar-lumbo sticky-top">
        <div class="container">
          <a class="navbar-brand d-flex align-items-center gap-2" href="index.html">
            <span class="brand-seal"><i class="bi bi-shield-check"></i></span>
            <span>Barangay Lumbo</span>
          </a>
          <button class="navbar-toggler border-0" type="button" data-bs-toggle="collapse" data-bs-target="#lumboNav">
            <span class="navbar-toggler-icon"></span>
          </button>
          <div class="collapse navbar-collapse" id="lumboNav">
            <ul class="navbar-nav me-auto mb-2 mb-lg-0 gap-lg-1">
              <li class="nav-item">
                <a class="nav-link ${activePage === "announcements" ? "active" : ""}" href="announcements.html">
                  <i class="bi bi-megaphone me-1"></i>Announcements
                </a>
              </li>
            </ul>
            <div class="d-flex align-items-center gap-2">
              <a href="index.html" class="btn btn-sm btn-outline-light">
                <i class="bi bi-box-arrow-in-right me-1"></i>Sign In / Register
              </a>
            </div>
          </div>
        </div>
      </nav>
    `;
  }

  async function initOptionalAuth(activePage) {
    const user = await LumboAPI.getMe({ redirectOn401: false });
    if (user) {
      renderNavbar(activePage, user);
      renderFooter();
      startInactivityWatcher();
      return user;
    }
    renderPublicNavbar(activePage);
    renderFooter();
    return null;
  }

  async function requireResidentAuth(activePage) {
    return requireRoleAuth("resident", activePage);
  }

  return {
    requireRoleAuth,
    requireResidentAuth,
    initOptionalAuth,
    validateFile,
    getStatusBadgeHtml,
    formatPeso,
    formatDate,
    formatDateTime,
    formatFileSize,
    escapeHtml,
    showToast
  };
})();
