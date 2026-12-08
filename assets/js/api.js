/**
 * Barangay Lumbo System — API & Data Layer
 * -------------------------------------------------------------------------
 * Uses JSON over HTTPS to communicate with the PHP 8 backend.
 * Set USE_MOCK_API = false and configure API_BASE_URL when connecting to
 * the XAMPP / Apache PHP 8 endpoints.
 */

const LumboAPI = (() => {
  const USE_MOCK_API = true;
  const API_BASE_URL = "/api/v1";

  const STORAGE_KEYS = {
    USERS: "lumbo_users_v2",
    SESSION: "lumbo_session_v2",
    REQUESTS: "lumbo_requests_v2",
    ANNOUNCEMENTS: "lumbo_announcements_v2",
    DOC_TYPES: "lumbo_doc_types_v2",
    AUDIT_LOGS: "lumbo_audit_logs_v2"
  };

  const ROLE_HOME = {
    resident: "dashboard.html",
    personnel: "staff.html",
    official: "official.html",
    admin: "admin.html"
  };

  const DEFAULT_DOC_TYPES = [
    {
      id: "barangay_clearance",
      name: "Barangay Clearance",
      fee: 50,
      processingDays: 1,
      description: "General clearance for employment, NBI/police clearance, or local transactions.",
      requirements: ["Valid Government or School ID (JPG, PNG, or PDF, max 5 MB)"],
      requiresPhoto: false,
      isOffered: true
    },
    {
      id: "certificate_of_residency",
      name: "Certificate of Residency",
      fee: 50,
      processingDays: 1,
      description: "Official proof of residence in Barangay Lumbo for banking, school, or ID applications.",
      requirements: ["Valid ID showing Barangay Lumbo address (JPG, PNG, or PDF, max 5 MB)"],
      requiresPhoto: false,
      isOffered: true
    },
    {
      id: "certificate_of_indigency",
      name: "Certificate of Indigency",
      fee: 0,
      processingDays: 1,
      description: "Issued free of charge for medical, scholarship, or financial assistance.",
      requirements: ["Valid ID or Voter's/Senior/PWD ID (JPG, PNG, or PDF, max 5 MB)"],
      requiresPhoto: false,
      isOffered: true
    },
    {
      id: "barangay_id",
      name: "Barangay ID",
      fee: 100,
      processingDays: 3,
      description: "Official Barangay Lumbo Identification Card valid for local transactions.",
      requirements: [
        "Valid ID or Proof of Residency (JPG, PNG, or PDF, max 5 MB)",
        "Recent 1x1 or 2x2 ID Photo (JPG or PNG, max 5 MB)"
      ],
      requiresPhoto: true,
      isOffered: true
    },
    {
      id: "business_certification",
      name: "Business Certification",
      fee: 150,
      processingDays: 2,
      description: "Barangay endorsement required for new or renewing business permits.",
      requirements: ["Valid ID of Business Owner & DTI/Lease Proof (JPG, PNG, or PDF, max 5 MB)"],
      requiresPhoto: false,
      isOffered: true
    }
  ];

  const DEFAULT_USERS = [
    {
      id: "RES-2026-001",
      role: "resident",
      firstName: "Maria",
      middleName: "Santos",
      lastName: "Dela Cruz",
      birthdate: "1996-05-14",
      purok: "Purok 3 - Mabuhay",
      address: "142 Acacia St., Purok 3 - Mabuhay, Barangay Lumbo",
      contactNumber: "0917-555-0192",
      email: "maria.delacruz@example.com",
      password: "Password123!",
      validIdFile: { name: "philid_maria_delacruz.jpg", size: 842110, type: "image/jpeg" },
      verified: true,
      active: true,
      locked: false,
      failedAttempts: 0
    },
    {
      id: "STF-2026-001",
      role: "personnel",
      firstName: "Elena",
      middleName: "Reyes",
      lastName: "Bautista",
      birthdate: "1988-09-21",
      purok: "Barangay Hall",
      address: "Barangay Lumbo Hall, Window 1",
      contactNumber: "0918-555-0101",
      email: "secretary@lumbo.gov.ph",
      password: "Password123!",
      verified: true,
      active: true,
      locked: false,
      failedAttempts: 0
    },
    {
      id: "OFF-2026-001",
      role: "official",
      firstName: "Roberto",
      middleName: "Cruz",
      lastName: "Mendoza",
      birthdate: "1974-03-10",
      purok: "Barangay Hall",
      address: "Office of the Punong Barangay, Barangay Lumbo",
      contactNumber: "0919-555-0102",
      email: "captain@lumbo.gov.ph",
      password: "Password123!",
      verified: true,
      active: true,
      locked: false,
      failedAttempts: 0
    },
    {
      id: "ADM-2026-001",
      role: "admin",
      firstName: "Carlo",
      middleName: "Diaz",
      lastName: "Navarro",
      birthdate: "1992-11-02",
      purok: "IT Office",
      address: "Barangay Lumbo System Administration",
      contactNumber: "0920-555-0103",
      email: "admin@lumbo.gov.ph",
      password: "Password123!",
      verified: true,
      active: true,
      locked: false,
      failedAttempts: 0
    }
  ];

  const DEFAULT_REQUESTS = [
    {
      refNumber: "LUM-2026-000108",
      userId: "RES-2026-001",
      residentName: "Maria S. Dela Cruz",
      purok: "Purok 3 - Mabuhay",
      docTypeId: "barangay_clearance",
      docTypeName: "Barangay Clearance",
      fee: 50,
      processingDays: 1,
      purpose: "Pre-employment requirement for local office application.",
      status: "Ready for Pickup",
      urgent: false,
      submittedAt: "2026-12-06T09:15:00+08:00",
      updatedAt: "2026-12-07T14:20:00+08:00",
      staffNote: "",
      releasedTo: "",
      releasedAt: "",
      files: [{ label: "Valid ID", name: "philid_maria.jpg", size: 842110, type: "image/jpeg" }]
    },
    {
      refNumber: "LUM-2026-000115",
      userId: "RES-2026-001",
      residentName: "Maria S. Dela Cruz",
      purok: "Purok 3 - Mabuhay",
      docTypeId: "barangay_id",
      docTypeName: "Barangay ID",
      fee: 100,
      processingDays: 3,
      purpose: "First-time application for Barangay Lumbo ID.",
      status: "Returned",
      urgent: false,
      submittedAt: "2026-12-07T10:30:00+08:00",
      updatedAt: "2026-12-07T16:45:00+08:00",
      staffNote: "Uploaded ID photo is blurry and has a dark background. Please upload a clear 1x1 or 2x2 photo with a white background.",
      releasedTo: "",
      releasedAt: "",
      files: [
        { label: "Valid ID", name: "philid_maria.jpg", size: 842110, type: "image/jpeg" },
        { label: "ID Photo", name: "photo_old.png", size: 412000, type: "image/png" }
      ]
    },
    {
      refNumber: "LUM-2026-000119",
      userId: "RES-2026-002",
      residentName: "Juan P. Reyes",
      purok: "Purok 1 - Maligaya",
      docTypeId: "certificate_of_indigency",
      docTypeName: "Certificate of Indigency",
      fee: 0,
      processingDays: 1,
      purpose: "Medical assistance at provincial hospital.",
      status: "Under Review",
      urgent: true,
      submittedAt: "2026-12-08T08:10:00+08:00",
      updatedAt: "2026-12-08T08:40:00+08:00",
      staffNote: "",
      releasedTo: "",
      releasedAt: "",
      files: [{ label: "Valid ID", name: "voters_id_juan.pdf", size: 520100, type: "application/pdf" }]
    },
    {
      refNumber: "LUM-2026-000117",
      userId: "RES-2026-003",
      residentName: "Lorna T. Villanueva",
      purok: "Purok 4 - Masagana",
      docTypeId: "business_certification",
      docTypeName: "Business Certification",
      fee: 150,
      processingDays: 2,
      purpose: "Sari-sari store business permit renewal.",
      status: "For Printing",
      urgent: false,
      submittedAt: "2026-12-06T13:00:00+08:00",
      updatedAt: "2026-12-07T15:00:00+08:00",
      staffNote: "Awaiting Punong Barangay signature.",
      releasedTo: "",
      releasedAt: "",
      files: [{ label: "Valid ID", name: "dti_and_id.pdf", size: 910400, type: "application/pdf" }]
    },
    {
      refNumber: "LUM-2026-000084",
      userId: "RES-2026-001",
      residentName: "Maria S. Dela Cruz",
      purok: "Purok 3 - Mabuhay",
      docTypeId: "certificate_of_residency",
      docTypeName: "Certificate of Residency",
      fee: 50,
      processingDays: 1,
      purpose: "Bank account opening requirement.",
      status: "Released",
      urgent: false,
      submittedAt: "2026-11-20T08:45:00+08:00",
      updatedAt: "2026-11-21T11:10:00+08:00",
      staffNote: "Released to Maria Dela Cruz at Window 1.",
      releasedTo: "Maria Dela Cruz",
      releasedAt: "2026-11-21T11:10:00+08:00",
      files: [{ label: "Valid ID", name: "philid_maria.jpg", size: 842110, type: "image/jpeg" }]
    }
  ];

  const DEFAULT_ANNOUNCEMENTS = [
    {
      id: "ANN-2026-014",
      title: "Barangay Lumbo General Assembly — December 14, 2026",
      category: "Assembly",
      pinned: true,
      active: true,
      publishedAt: "2026-12-05T08:00:00+08:00",
      author: "Barangay Secretary",
      summary: "All residents are invited to attend the Q4 Barangay Assembly at the Lumbo Covered Court starting at 9:00 AM.",
      content: "Topics include the 2027 Barangay Budget, flood-drainage clean-up schedule per purok, and the rollout of the new Barangay Lumbo Resident Portal for faster document requests."
    },
    {
      id: "ANN-2026-013",
      title: "Free Anti-Rabies Vaccination for Pets",
      category: "Health",
      pinned: false,
      active: true,
      publishedAt: "2026-12-03T13:30:00+08:00",
      author: "Barangay Health Center",
      summary: "Bring your dogs and cats to the Barangay Hall Plaza on December 11, 8:00 AM – 3:00 PM.",
      content: "Open to all Barangay Lumbo pet owners. Please bring your pet's previous vaccination card if available. First-come, first-served."
    },
    {
      id: "ANN-2026-012",
      title: "Holiday Office Hours & Document Pickup Schedule",
      category: "Advisory",
      pinned: false,
      active: true,
      publishedAt: "2026-12-01T09:00:00+08:00",
      author: "Office of the Punong Barangay",
      summary: "Barangay Hall releasing window is open Monday to Friday, 8:00 AM to 5:00 PM.",
      content: "Requests marked 'Ready for Pickup' may be claimed by presenting your Reference Number and a valid ID. Documents requiring the Punong Barangay's signature are signed in batches at 11:00 AM and 4:00 PM."
    }
  ];

  const DEFAULT_AUDIT_LOGS = [
    {
      id: "LOG-1001",
      timestamp: "2026-12-08T08:40:00+08:00",
      actor: "Elena Bautista (personnel)",
      action: "STATUS_UPDATE",
      target: "LUM-2026-000119",
      details: "Marked Certificate of Indigency as Urgent and Under Review."
    },
    {
      id: "LOG-1000",
      timestamp: "2026-12-07T16:45:00+08:00",
      actor: "Elena Bautista (personnel)",
      action: "REQUEST_RETURNED",
      target: "LUM-2026-000115",
      details: "Returned Barangay ID request with note regarding blurry photo."
    }
  ];

  function seedIfEmpty() {
    if (!localStorage.getItem(STORAGE_KEYS.USERS)) {
      localStorage.setItem(STORAGE_KEYS.USERS, JSON.stringify(DEFAULT_USERS));
    }
    if (!localStorage.getItem(STORAGE_KEYS.REQUESTS)) {
      localStorage.setItem(STORAGE_KEYS.REQUESTS, JSON.stringify(DEFAULT_REQUESTS));
    }
    if (!localStorage.getItem(STORAGE_KEYS.ANNOUNCEMENTS)) {
      localStorage.setItem(STORAGE_KEYS.ANNOUNCEMENTS, JSON.stringify(DEFAULT_ANNOUNCEMENTS));
    }
    if (!localStorage.getItem(STORAGE_KEYS.DOC_TYPES)) {
      localStorage.setItem(STORAGE_KEYS.DOC_TYPES, JSON.stringify(DEFAULT_DOC_TYPES));
    }
    if (!localStorage.getItem(STORAGE_KEYS.AUDIT_LOGS)) {
      localStorage.setItem(STORAGE_KEYS.AUDIT_LOGS, JSON.stringify(DEFAULT_AUDIT_LOGS));
    }
  }

  seedIfEmpty();

  async function httpJson(endpoint, method = "GET", body = null) {
    const options = {
      method,
      headers: { "Content-Type": "application/json", "Accept": "application/json" },
      credentials: "include"
    };
    if (body && method !== "GET") options.body = JSON.stringify(body);
    const response = await fetch(`${API_BASE_URL}${endpoint}`, options);
    const data = await response.json();
    if (!response.ok) throw new Error(data.message || "Request failed.");
    return data;
  }

  const PENDING_STATUSES = [
    "Submitted",
    "Under Review",
    "Approved",
    "For Printing",
    "Ready for Pickup",
    "Returned"
  ];

  function getUsers() {
    return JSON.parse(localStorage.getItem(STORAGE_KEYS.USERS) || "[]");
  }
  function saveUsers(users) {
    localStorage.setItem(STORAGE_KEYS.USERS, JSON.stringify(users));
  }
  function getRequestsStore() {
    return JSON.parse(localStorage.getItem(STORAGE_KEYS.REQUESTS) || "[]");
  }
  function saveRequestsStore(requests) {
    localStorage.setItem(STORAGE_KEYS.REQUESTS, JSON.stringify(requests));
  }
  function getAnnouncementsStore() {
    return JSON.parse(localStorage.getItem(STORAGE_KEYS.ANNOUNCEMENTS) || "[]");
  }
  function saveAnnouncementsStore(list) {
    localStorage.setItem(STORAGE_KEYS.ANNOUNCEMENTS, JSON.stringify(list));
  }

  function addAuditLog(actor, action, target, details) {
    const logs = JSON.parse(localStorage.getItem(STORAGE_KEYS.AUDIT_LOGS) || "[]");
    logs.unshift({
      id: `LOG-${1002 + logs.length}`,
      timestamp: new Date().toISOString(),
      actor,
      action,
      target,
      details
    });
    localStorage.setItem(STORAGE_KEYS.AUDIT_LOGS, JSON.stringify(logs));
  }

  function getSession() {
    const raw = localStorage.getItem(STORAGE_KEYS.SESSION);
    if (!raw) return null;
    try { return JSON.parse(raw); } catch { return null; }
  }

  function setSession(user) {
    const session = { userId: user.id, role: user.role, lastActivity: Date.now() };
    localStorage.setItem(STORAGE_KEYS.SESSION, JSON.stringify(session));
    return session;
  }

  function touchSession() {
    const session = getSession();
    if (!session) return null;
    session.lastActivity = Date.now();
    localStorage.setItem(STORAGE_KEYS.SESSION, JSON.stringify(session));
    return session;
  }

  function clearSession() {
    localStorage.removeItem(STORAGE_KEYS.SESSION);
  }

  return {
    ROLE_HOME,
    PENDING_STATUSES,
    addAuditLog,
    getSession,
    touchSession,
    clearSession,

    async login(email, password) {
      if (!USE_MOCK_API) return httpJson("/auth/login.php", "POST", { email, password });
      const users = getUsers();
      const idx = users.findIndex((u) => u.email.toLowerCase() === email.trim().toLowerCase());
      if (idx === -1) throw new Error("Invalid email address or password.");

      const user = users[idx];
      if (!user.active) throw new Error("This account has been deactivated. Contact the System Administrator.");
      if (user.locked) throw new Error("Account is locked after 5 failed log-ins. Only the System Administrator can unlock it.");

      if (user.password !== password) {
        user.failedAttempts = (user.failedAttempts || 0) + 1;
        if (user.failedAttempts >= 5) user.locked = true;
        users[idx] = user;
        saveUsers(users);
        throw new Error(
          user.locked
            ? "Account locked after 5 failed log-in attempts. Contact the System Administrator."
            : `Invalid email address or password (${5 - user.failedAttempts} attempt(s) left).`
        );
      }

      user.failedAttempts = 0;
      users[idx] = user;
      saveUsers(users);
      setSession(user);
      addAuditLog(`${user.firstName} ${user.lastName} (${user.role})`, "LOGIN", user.id, "Signed in to portal.");
      return { user };
    },

    async quickLoginRole(role) {
      const users = getUsers();
      const user = users.find((u) => u.role === role && u.active && !u.locked);
      if (!user) throw new Error(`No active demo account available for role: ${role}`);
      setSession(user);
      addAuditLog(`${user.firstName} ${user.lastName} (${user.role})`, "QUICK_LOGIN", user.id, `Opened ${role} portal via quick role selector.`);
      return { user };
    },

    async register(payload) {
      if (!USE_MOCK_API) return httpJson("/auth/register.php", "POST", payload);
      const users = getUsers();
      if (users.some((u) => u.email.toLowerCase() === payload.email.trim().toLowerCase())) {
        throw new Error("An account with this email address already exists.");
      }
      const newUser = {
        id: `RES-2026-${String(users.length + 1).padStart(3, "0")}`,
        role: "resident",
        firstName: payload.firstName.trim(),
        middleName: payload.middleName.trim(),
        lastName: payload.lastName.trim(),
        birthdate: payload.birthdate,
        purok: payload.purok,
        address: payload.address.trim(),
        contactNumber: payload.contactNumber.trim(),
        email: payload.email.trim(),
        password: payload.password,
        validIdFile: payload.validIdFile,
        verified: false,
        active: true,
        locked: false,
        failedAttempts: 0
      };
      users.push(newUser);
      saveUsers(users);
      setSession(newUser);
      addAuditLog(`${newUser.firstName} ${newUser.lastName} (resident)`, "REGISTER", newUser.id, "Registered new resident account.");
      return { user: newUser };
    },

    async logout() {
      if (!USE_MOCK_API) await httpJson("/auth/logout.php", "POST");
      clearSession();
    },

    async getCurrentUser() {
      const session = getSession();
      if (!session) return null;
      const users = getUsers();
      return users.find((u) => u.id === session.userId) || null;
    },

    async updateProfile(updates) {
      const session = getSession();
      if (!session) throw new Error("Not authenticated.");
      const users = getUsers();
      const idx = users.findIndex((u) => u.id === session.userId);
      if (idx === -1) throw new Error("Resident record not found.");
      users[idx] = {
        ...users[idx],
        contactNumber: updates.contactNumber.trim(),
        address: updates.address.trim(),
        purok: updates.purok,
        email: updates.email.trim()
      };
      saveUsers(users);
      addAuditLog(`${users[idx].firstName} ${users[idx].lastName} (resident)`, "PROFILE_UPDATE", users[idx].id, "Updated contact/address.");
      return users[idx];
    },

    async getDocumentTypes() {
      return JSON.parse(localStorage.getItem(STORAGE_KEYS.DOC_TYPES) || "[]");
    },

    async saveDocumentType(docType) {
      const list = await this.getDocumentTypes();
      const idx = list.findIndex((d) => d.id === docType.id);
      if (idx >= 0) list[idx] = { ...list[idx], ...docType };
      else list.push(docType);
      localStorage.setItem(STORAGE_KEYS.DOC_TYPES, JSON.stringify(list));
      const actor = await this.getCurrentUser();
      addAuditLog(`${actor?.firstName || "Admin"} (${actor?.role || "admin"})`, "DOC_TYPE_SAVE", docType.id, `Updated ${docType.name} (Offered: ${docType.isOffered}, Fee: ₱${docType.fee}).`);
      return list;
    },

    async getMyRequests() {
      const session = getSession();
      if (!session) throw new Error("Not authenticated.");
      return getRequestsStore()
        .filter((r) => r.userId === session.userId)
        .sort((a, b) => new Date(b.submittedAt) - new Date(a.submittedAt));
    },

    async getAllRequests() {
      return getRequestsStore().sort((a, b) => {
        if (Boolean(a.urgent) !== Boolean(b.urgent)) return a.urgent ? -1 : 1;
        return new Date(b.submittedAt) - new Date(a.submittedAt);
      });
    },

    async createRequest({ docTypeId, purpose, files }) {
      const user = await this.getCurrentUser();
      if (!user) throw new Error("Not authenticated.");
      const docTypes = await this.getDocumentTypes();
      const docType = docTypes.find((d) => d.id === docTypeId);
      if (!docType) throw new Error("Selected document type was not found.");
      if (!docType.isOffered) throw new Error(`${docType.name} is currently no longer offered.`);

      const all = getRequestsStore();
      const duplicate = all.find(
        (r) => r.userId === user.id && r.docTypeId === docTypeId && PENDING_STATUSES.includes(r.status)
      );
      if (duplicate) {
        throw new Error(`You already have a pending ${docType.name} request (${duplicate.refNumber} — ${duplicate.status}).`);
      }

      const refNumber = `LUM-2026-${String(120 + all.length).padStart(6, "0")}`;
      const now = new Date().toISOString();
      const newReq = {
        refNumber,
        userId: user.id,
        residentName: `${user.firstName} ${user.lastName}`,
        purok: user.purok,
        docTypeId: docType.id,
        docTypeName: docType.name,
        fee: docType.fee,
        processingDays: docType.processingDays,
        purpose: purpose.trim(),
        status: "Submitted",
        urgent: false,
        submittedAt: now,
        updatedAt: now,
        staffNote: "",
        releasedTo: "",
        releasedAt: "",
        files
      };
      all.unshift(newReq);
      saveRequestsStore(all);
      addAuditLog(`${user.firstName} ${user.lastName} (resident)`, "REQUEST_CREATE", refNumber, `Requested ${docType.name}.`);
      return newReq;
    },

    async resubmitRequest(refNumber, { purpose, files }) {
      const user = await this.getCurrentUser();
      if (!user) throw new Error("Not authenticated.");
      const all = getRequestsStore();
      const idx = all.findIndex((r) => r.refNumber === refNumber && r.userId === user.id);
      if (idx === -1) throw new Error("Request not found.");
      if (!["Returned", "Rejected"].includes(all[idx].status)) {
        throw new Error("Only Returned or Rejected requests can be resubmitted.");
      }
      all[idx] = {
        ...all[idx],
        purpose: purpose.trim(),
        files: files && files.length ? files : all[idx].files,
        status: "Submitted",
        updatedAt: new Date().toISOString(),
        staffNote: ""
      };
      saveRequestsStore(all);
      addAuditLog(`${user.firstName} ${user.lastName} (resident)`, "REQUEST_RESUBMIT", refNumber, "Fixed and resubmitted request.");
      return all[idx];
    },

    async updateRequestByStaff(refNumber, { status, staffNote, urgent, releasedTo }) {
      const actor = await this.getCurrentUser();
      const all = getRequestsStore();
      const idx = all.findIndex((r) => r.refNumber === refNumber);
      if (idx === -1) throw new Error("Request not found.");
      if (["Returned", "Rejected"].includes(status) && !staffNote?.trim()) {
        throw new Error("A staff note is required when returning or rejecting a request.");
      }
      const now = new Date().toISOString();
      all[idx] = {
        ...all[idx],
        status: status || all[idx].status,
        staffNote: staffNote !== undefined ? staffNote.trim() : all[idx].staffNote,
        urgent: urgent !== undefined ? urgent : all[idx].urgent,
        releasedTo: status === "Released" ? (releasedTo || all[idx].residentName) : all[idx].releasedTo,
        releasedAt: status === "Released" ? now : all[idx].releasedAt,
        updatedAt: now
      };
      saveRequestsStore(all);
      addAuditLog(`${actor?.firstName || "Staff"} (${actor?.role || "personnel"})`, "REQUEST_STAFF_UPDATE", refNumber, `Updated status to ${all[idx].status}.`);
      return all[idx];
    },

    async getAnnouncements(includeInactive = false) {
      const list = getAnnouncementsStore().filter((a) => includeInactive || a.active !== false);
      return list.sort((a, b) => {
        if (a.pinned !== b.pinned) return a.pinned ? -1 : 1;
        return new Date(b.publishedAt) - new Date(a.publishedAt);
      });
    },

    async postAnnouncement({ title, category, summary, content, pinned }) {
      const actor = await this.getCurrentUser();
      const list = getAnnouncementsStore();
      const item = {
        id: `ANN-2026-${String(15 + list.length).padStart(3, "0")}`,
        title: title.trim(),
        category,
        pinned: Boolean(pinned),
        active: true,
        publishedAt: new Date().toISOString(),
        author: actor ? `${actor.firstName} ${actor.lastName}` : "Barangay Secretary",
        summary: summary.trim(),
        content: content.trim()
      };
      list.unshift(item);
      saveAnnouncementsStore(list);
      addAuditLog(`${actor?.firstName || "Staff"} (personnel)`, "ANNOUNCEMENT_POST", item.id, `Posted "${item.title}".`);
      return item;
    },

    async withdrawAnnouncement(id) {
      const actor = await this.getCurrentUser();
      const list = getAnnouncementsStore();
      const idx = list.findIndex((a) => a.id === id);
      if (idx !== -1) {
        list[idx].active = false;
        saveAnnouncementsStore(list);
        addAuditLog(`${actor?.firstName || "Staff"} (personnel)`, "ANNOUNCEMENT_WITHDRAW", id, `Withdrew announcement.`);
      }
    },

    async getAllUsers() {
      return getUsers();
    },

    async createStaffOrUser(payload) {
      const actor = await this.getCurrentUser();
      const users = getUsers();
      if (users.some((u) => u.email.toLowerCase() === payload.email.trim().toLowerCase())) {
        throw new Error("Email already exists.");
      }
      const prefix = { resident: "RES", personnel: "STF", official: "OFF", admin: "ADM" }[payload.role] || "USR";
      const newUser = {
        id: `${prefix}-2026-${String(users.length + 1).padStart(3, "0")}`,
        role: payload.role,
        firstName: payload.firstName.trim(),
        middleName: "",
        lastName: payload.lastName.trim(),
        birthdate: "1990-01-01",
        purok: payload.purok || "Barangay Hall",
        address: "Barangay Lumbo",
        contactNumber: "0917-000-0000",
        email: payload.email.trim(),
        password: "Password123!",
        verified: true,
        active: true,
        locked: false,
        failedAttempts: 0
      };
      users.push(newUser);
      saveUsers(users);
      addAuditLog(`${actor?.firstName || "Admin"} (admin)`, "USER_CREATE", newUser.id, `Created ${newUser.role} account for ${newUser.email}.`);
      return newUser;
    },

    async toggleUserLockOrActive(userId, action) {
      const actor = await this.getCurrentUser();
      const users = getUsers();
      const idx = users.findIndex((u) => u.id === userId);
      if (idx === -1) throw new Error("User not found.");
      if (action === "unlock") {
        users[idx].locked = false;
        users[idx].failedAttempts = 0;
      } else if (action === "toggleActive") {
        users[idx].active = !users[idx].active;
      } else if (action === "resetPassword") {
        users[idx].password = "Password123!";
      }
      saveUsers(users);
      addAuditLog(`${actor?.firstName || "Admin"} (admin)`, `USER_${action.toUpperCase()}`, userId, `Updated account ${users[idx].email}.`);
      return users[idx];
    },

    async getAuditLogs() {
      return JSON.parse(localStorage.getItem(STORAGE_KEYS.AUDIT_LOGS) || "[]");
    }
  };
})();
