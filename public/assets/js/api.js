/**
 * Barangay Lumbo System — API Client
 * -------------------------------------------------------------------------
 * Connects to the PHP 8 backend under /api using session cookies (LUMBOSESS).
 */

const LumboAPI = (() => {
  const API_BASE_URL = "/api";

  const ROLE_KEY = {
    Resident: "resident",
    Personnel: "personnel",
    Official: "official",
    Administrator: "admin"
  };

  const ROLE_TO_SERVER = {
    resident: "Resident",
    personnel: "Personnel",
    official: "Official",
    admin: "Administrator"
  };

  const ROLE_HOME = {
    resident: "dashboard.html",
    personnel: "staff.html",
    official: "official.html",
    admin: "admin.html"
  };

  const PENDING_STATUSES = [
    "Submitted",
    "Under Review",
    "Approved",
    "For Printing",
    "Ready for Pickup",
    "Returned"
  ];

  class ApiError extends Error {
    constructor(status, body = {}) {
      super(body.message || "Request failed.");
      this.name = "ApiError";
      this.status = status;
      this.code = body.error || "unknown_error";
      this.fields = body.fields || {};
      this.body = body;
    }
  }

  function normalizeUser(me) {
    if (!me) return null;
    const roleKey = ROLE_KEY[me.role] || String(me.role || "").toLowerCase();
    return {
      ...me,
      roleKey
    };
  }

  function buildQuery(params = {}) {
    const qs = new URLSearchParams();
    Object.entries(params).forEach(([key, val]) => {
      if (val !== undefined && val !== null && val !== "") {
        qs.set(key, String(val));
      }
    });
    const str = qs.toString();
    return str ? `?${str}` : "";
  }

  async function request(path, { method = "GET", json, form, redirectOn401 = true } = {}) {
    const options = {
      method,
      headers: { Accept: "application/json" },
      credentials: "same-origin"
    };

    if (json !== undefined) {
      options.headers["Content-Type"] = "application/json";
      options.body = JSON.stringify(json);
    } else if (form !== undefined) {
      options.body = form;
    }

    let res;
    try {
      res = await fetch(`${API_BASE_URL}${path}`, options);
    } catch {
      throw new ApiError(0, {
        error: "network",
        message: "Cannot reach the barangay server. Check your connection and try again."
      });
    }

    const body = await res.json().catch(() => ({}));
    if (res.ok) return body;

    if (res.status === 401 && redirectOn401) {
      window.location.href = "index.html?reason=timeout";
    } else if (res.status === 403 && body.error === "role_not_allowed") {
      window.location.href = "index.html?reason=denied";
    }

    throw new ApiError(res.status, body);
  }

  return {
    API_BASE_URL,
    ROLE_KEY,
    ROLE_TO_SERVER,
    ROLE_HOME,
    PENDING_STATUSES,
    ApiError,

    // --- Auth & Profile ---------------------------------------------------
    async getMe({ redirectOn401 = false } = {}) {
      try {
        const me = await request("/me", { redirectOn401 });
        return normalizeUser(me);
      } catch (err) {
        if (err.status === 401) return null;
        throw err;
      }
    },

    async login(username, password) {
      const me = await request("/login", {
        method: "POST",
        json: { username, password },
        redirectOn401: false
      });
      return normalizeUser(me);
    },

    async register(formData) {
      const me = await request("/register", {
        method: "POST",
        form: formData,
        redirectOn401: false
      });
      return normalizeUser(me);
    },

    async logout() {
      try {
        await request("/logout", { method: "POST", redirectOn401: false });
      } catch {
        // Ignore network/session errors during sign-out
      }
    },

    async updateProfile(updates) {
      const me = await request("/me/profile", {
        method: "PATCH",
        json: updates
      });
      return normalizeUser(me);
    },

    async changePassword(currentPassword, newPassword) {
      return request("/me/password", {
        method: "POST",
        json: { current_password: currentPassword, new_password: newPassword }
      });
    },

    // --- Document Types ---------------------------------------------------
    async getDocumentTypes(includeUnoffered = false) {
      const qs = includeUnoffered ? "?include_unoffered=1" : "";
      const data = await request(`/document-types${qs}`, { redirectOn401: false });
      return data.items || [];
    },

    async createDocumentType(payload) {
      return request("/document-types", { method: "POST", json: payload });
    },

    async updateDocumentType(id, payload) {
      return request(`/document-types/${id}`, { method: "PATCH", json: payload });
    },

    // --- Requests ---------------------------------------------------------
    async getRequests(filters = {}) {
      const data = await request(`/requests${buildQuery(filters)}`);
      return data.items || [];
    },

    async getRequestDetails(referenceNumber) {
      return request(`/requests/${encodeURIComponent(referenceNumber)}`);
    },

    async createRequest(formData) {
      return request("/requests", { method: "POST", form: formData });
    },

    async replaceRequestAttachments(requestId, formData) {
      return request(`/requests/${requestId}/attachments`, { method: "POST", form: formData });
    },

    async resubmitRequest(requestId, payloadOrFormData) {
      if (payloadOrFormData instanceof FormData) {
        return request(`/requests/${requestId}/resubmit`, { method: "POST", form: payloadOrFormData });
      }
      return request(`/requests/${requestId}/resubmit`, { method: "POST", json: payloadOrFormData });
    },

    async updateRequestStatus(requestId, payload) {
      return request(`/requests/${requestId}/status`, { method: "PATCH", json: payload });
    },

    async updateRequestUrgent(requestId, isUrgent, urgencyReason = "") {
      return request(`/requests/${requestId}/urgent`, {
        method: "PATCH",
        json: isUrgent
          ? { is_urgent: true, urgency_reason: urgencyReason }
          : { is_urgent: false }
      });
    },

    // --- Document Generation & Release ------------------------------------
    async generateDocument(requestId) {
      return request(`/documents/${requestId}/generate`, { method: "POST" });
    },

    async getDocument(issuanceId) {
      return request(`/documents/${issuanceId}`);
    },

    async releaseDocument(issuanceId, receivedBy) {
      return request(`/documents/${issuanceId}/release`, {
        method: "POST",
        json: { received_by: receivedBy }
      });
    },

    // --- Residents & Households (Staff) -----------------------------------
    async getResidents(filters = {}) {
      const data = await request(`/residents${buildQuery(filters)}`);
      return data.items || [];
    },

    async getResident(id) {
      return request(`/residents/${id}`);
    },

    async createResident(payload) {
      return request("/residents", { method: "POST", json: payload });
    },

    async updateResident(id, payload) {
      return request(`/residents/${id}`, { method: "PATCH", json: payload });
    },

    async verifyResident(id, payload) {
      return request(`/residents/${id}/verify`, { method: "POST", json: payload });
    },

    async getResidentDuplicates(id) {
      return request(`/residents/${id}/duplicates`);
    },

    async mergeResidents(keepId, mergeId) {
      return request("/residents/merge", {
        method: "POST",
        json: { keep_id: keepId, merge_id: mergeId }
      });
    },

    async getHouseholds(filters = {}) {
      const data = await request(`/households${buildQuery(filters)}`);
      return data.items || [];
    },

    async getHousehold(id) {
      return request(`/households/${id}`);
    },

    async createHousehold(payload) {
      return request("/households", { method: "POST", json: payload });
    },

    async updateHousehold(id, payload) {
      return request(`/households/${id}`, { method: "PATCH", json: payload });
    },

    async addHouseholdMember(id, residentId) {
      return request(`/households/${id}/members`, {
        method: "POST",
        json: { resident_id: residentId }
      });
    },

    async removeHouseholdMember(id, residentId) {
      return request(`/households/${id}/members/${residentId}`, {
        method: "DELETE"
      });
    },

    // --- Users (Admin) ----------------------------------------------------
    async getUsers(filters = {}) {
      const data = await request(`/users${buildQuery(filters)}`);
      return data.items || [];
    },

    async createUser(payload) {
      return request("/users", { method: "POST", json: payload });
    },

    async updateUser(id, payload) {
      return request(`/users/${id}`, { method: "PATCH", json: payload });
    },

    async resetUserPassword(id, temporaryPassword) {
      return request(`/users/${id}/reset-password`, {
        method: "POST",
        json: { temporary_password: temporaryPassword }
      });
    },

    // --- Announcements ----------------------------------------------------
    async getAnnouncements(includeUnpublished = false) {
      const qs = includeUnpublished ? "?include_unpublished=1&per_page=100" : "?per_page=100";
      const data = await request(`/announcements${qs}`, { redirectOn401: false });
      return data.items || [];
    },

    async postAnnouncement(payload) {
      return request("/announcements", { method: "POST", json: payload });
    },

    async updateAnnouncement(id, payload) {
      return request(`/announcements/${id}`, { method: "PATCH", json: payload });
    },

    async withdrawAnnouncement(id) {
      return request(`/announcements/${id}`, {
        method: "PATCH",
        json: { is_published: false }
      });
    },

    // --- Reports (Official / Staff / Admin) -------------------------------
    async getReportSummary(params = {}) {
      return request(`/reports/summary${buildQuery(params)}`);
    },

    async getReportTransactions(params = {}) {
      return request(`/reports/transactions${buildQuery(params)}`);
    },

    async getReportPurok() {
      return request("/reports/purok");
    },

    async getReportAwaitingSignature(params = {}) {
      return request(`/reports/awaiting-signature${buildQuery(params)}`);
    },

    // --- Audit Trail & Backups (Admin) ------------------------------------
    async getAuditLogs(filters = {}) {
      const data = await request(`/audit${buildQuery(filters)}`);
      return data.items || [];
    },

    async getAuditActions() {
      const data = await request("/audit/actions");
      return data.items || [];
    },

    async createBackup() {
      return request("/backup", { method: "POST" });
    },

    async getBackups() {
      const data = await request("/backups");
      return data.items || [];
    },

    async restoreBackup(payloadOrFormData) {
      if (payloadOrFormData instanceof FormData) {
        return request("/restore", { method: "POST", form: payloadOrFormData });
      }
      return request("/restore", { method: "POST", json: payloadOrFormData });
    }
  };
})();
