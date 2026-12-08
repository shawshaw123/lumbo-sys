document.addEventListener("DOMContentLoaded", async () => {
  const existing = await LumboAPI.getMe({ redirectOn401: false });
  if (existing && LumboAPI.ROLE_HOME[existing.roleKey]) {
    window.location.href = LumboAPI.ROLE_HOME[existing.roleKey];
    return;
  }

  const params = new URLSearchParams(window.location.search);
  const reason = params.get("reason");
  const reasonAlert = document.getElementById("auth-reason-alert");
  if (reason === "timeout") {
    reasonAlert.className = "alert alert-warning mb-4";
    reasonAlert.innerHTML = `<i class="bi bi-clock-history me-2"></i>Your session ended after 20 minutes of inactivity. Please sign in again.`;
  } else if (reason === "denied") {
    reasonAlert.className = "alert alert-danger mb-4";
    reasonAlert.innerHTML = `<i class="bi bi-shield-exclamation me-2"></i>Access denied. That page is restricted to another role and the attempt was logged.`;
  }

  const DEMO_USERNAME_BY_ROLE = {
    resident: "maria",
    personnel: "secretary",
    official: "captain",
    admin: "admin"
  };

  // 1-Click Role Selector (uses real demo accounts)
  document.querySelectorAll(".role-quick-btn").forEach((btn) => {
    btn.addEventListener("click", async () => {
      const role = btn.getAttribute("data-role");
      const username = DEMO_USERNAME_BY_ROLE[role];
      const loginError = document.getElementById("login-error");
      loginError.classList.add("d-none");
      try {
        const user = await LumboAPI.login(username, "Password123!");
        window.location.href = LumboAPI.ROLE_HOME[user.roleKey] || "dashboard.html";
      } catch (err) {
        loginError.textContent = err.message;
        loginError.classList.remove("d-none");
      }
    });
  });

  const loginForm = document.getElementById("login-form");
  const loginError = document.getElementById("login-error");
  const btnDemoFill = document.getElementById("btn-demo-fill");

  btnDemoFill.addEventListener("click", () => {
    document.getElementById("login-username").value = "maria";
    document.getElementById("login-password").value = "Password123!";
    loginError.classList.add("d-none");
  });

  loginForm.addEventListener("submit", async (e) => {
    e.preventDefault();
    loginError.classList.add("d-none");

    const username = document.getElementById("login-username").value.trim();
    const password = document.getElementById("login-password").value;

    if (!username || !password) {
      loginError.textContent = "Please enter both your username and password.";
      loginError.classList.remove("d-none");
      return;
    }

    try {
      const user = await LumboAPI.login(username, password);
      window.location.href = LumboAPI.ROLE_HOME[user.roleKey] || "dashboard.html";
    } catch (err) {
      loginError.textContent = err.message;
      loginError.classList.remove("d-none");
    }
  });

  // Registration (Resident)
  const regForm = document.getElementById("register-form");
  const regError = document.getElementById("register-error");
  const regValidIdInput = document.getElementById("reg-valid-id");
  const regIdFeedback = document.getElementById("reg-id-feedback");
  let selectedIdFile = null;

  regValidIdInput.addEventListener("change", () => {
    const file = regValidIdInput.files[0];
    if (!file) {
      selectedIdFile = null;
      regIdFeedback.textContent = "";
      return;
    }
    const check = LumboApp.validateFile(file);
    if (!check.valid) {
      selectedIdFile = null;
      regValidIdInput.value = "";
      regIdFeedback.className = "form-text text-danger fw-semibold";
      regIdFeedback.textContent = check.error;
      return;
    }
    selectedIdFile = file;
    regIdFeedback.className = "form-text text-success fw-semibold";
    regIdFeedback.textContent = `Ready: ${file.name} (${LumboApp.formatFileSize(file.size)})`;
  });

  regForm.addEventListener("submit", async (e) => {
    e.preventDefault();
    regError.classList.add("d-none");

    const firstName = document.getElementById("reg-first").value.trim();
    const middleName = document.getElementById("reg-middle").value.trim();
    const lastName = document.getElementById("reg-last").value.trim();
    const suffix = document.getElementById("reg-suffix").value.trim();
    const sex = document.getElementById("reg-sex").value;
    const birthDate = document.getElementById("reg-birth").value;
    const civilStatus = document.getElementById("reg-civil").value;
    const purok = document.getElementById("reg-purok").value;
    const streetAddress = document.getElementById("reg-address").value.trim();
    const contactNumber = document.getElementById("reg-contact").value.trim();
    const email = document.getElementById("reg-email").value.trim();
    const idType = document.getElementById("reg-id-type").value.trim();
    const idNumber = document.getElementById("reg-id-number").value.trim();
    const username = document.getElementById("reg-username").value.trim();
    const password = document.getElementById("reg-password").value;
    const privacyConsent = document.getElementById("reg-consent").checked;

    if (
      !firstName || !lastName || !sex || !birthDate || !civilStatus ||
      !purok || !streetAddress || !contactNumber || !idType || !idNumber ||
      !username || password.length < 8
    ) {
      regError.textContent = "Please complete all required fields (password must be at least 8 characters).";
      regError.classList.remove("d-none");
      return;
    }

    if (!privacyConsent) {
      regError.textContent = "You must agree to the Data Privacy Act consent checkbox.";
      regError.classList.remove("d-none");
      return;
    }

    if (!selectedIdFile) {
      regError.textContent = "Please upload a valid ID (JPG, PNG, or PDF up to 5 MB).";
      regError.classList.remove("d-none");
      return;
    }

    const form = new FormData();
    form.append("first_name", firstName);
    if (middleName) form.append("middle_name", middleName);
    form.append("last_name", lastName);
    if (suffix) form.append("suffix", suffix);
    form.append("sex", sex);
    form.append("birth_date", birthDate);
    form.append("civil_status", civilStatus);
    form.append("purok", purok);
    form.append("street_address", streetAddress);
    form.append("contact_number", contactNumber);
    if (email) form.append("email", email);
    form.append("id_type", idType);
    form.append("id_number", idNumber);
    form.append("username", username);
    form.append("password", password);
    form.append("privacy_consent", "true");
    form.append("id_file", selectedIdFile);

    try {
      await LumboAPI.register(form);
      window.location.href = "dashboard.html";
    } catch (err) {
      const fieldMsgs = err.fields && Object.keys(err.fields).length
        ? " " + Object.entries(err.fields).map(([k, v]) => `${k}: ${v}`).join(" ")
        : "";
      regError.textContent = `${err.message}${fieldMsgs}`;
      regError.classList.remove("d-none");
    }
  });
});
