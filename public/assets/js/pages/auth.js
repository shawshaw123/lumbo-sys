document.addEventListener("DOMContentLoaded", () => {
  const existing = LumboAPI.getSession();
  if (existing && LumboAPI.ROLE_HOME[existing.role]) {
    window.location.href = LumboAPI.ROLE_HOME[existing.role];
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

  // 1-Click Role Selector
  document.querySelectorAll(".role-quick-btn").forEach((btn) => {
    btn.addEventListener("click", async () => {
      const role = btn.getAttribute("data-role");
      try {
        const { user } = await LumboAPI.quickLoginRole(role);
        window.location.href = LumboAPI.ROLE_HOME[user.role] || "dashboard.html";
      } catch (err) {
        const loginError = document.getElementById("login-error");
        loginError.textContent = err.message;
        loginError.classList.remove("d-none");
      }
    });
  });

  const loginForm = document.getElementById("login-form");
  const loginError = document.getElementById("login-error");
  const btnDemoFill = document.getElementById("btn-demo-fill");

  btnDemoFill.addEventListener("click", () => {
    document.getElementById("login-email").value = "maria.delacruz@example.com";
    document.getElementById("login-password").value = "Password123!";
    loginError.classList.add("d-none");
  });

  loginForm.addEventListener("submit", async (e) => {
    e.preventDefault();
    loginError.classList.add("d-none");

    const email = document.getElementById("login-email").value.trim();
    const password = document.getElementById("login-password").value;

    if (!email || !password) {
      loginError.textContent = "Please enter both your email address and password.";
      loginError.classList.remove("d-none");
      return;
    }

    try {
      const { user } = await LumboAPI.login(email, password);
      window.location.href = LumboAPI.ROLE_HOME[user.role] || "dashboard.html";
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
  let selectedIdMeta = null;

  regValidIdInput.addEventListener("change", () => {
    const file = regValidIdInput.files[0];
    if (!file) {
      selectedIdMeta = null;
      regIdFeedback.textContent = "";
      return;
    }
    const check = LumboApp.validateFile(file);
    if (!check.valid) {
      selectedIdMeta = null;
      regValidIdInput.value = "";
      regIdFeedback.className = "form-text text-danger fw-semibold";
      regIdFeedback.textContent = check.error;
      return;
    }
    selectedIdMeta = { name: file.name, size: file.size, type: file.type };
    regIdFeedback.className = "form-text text-success fw-semibold";
    regIdFeedback.textContent = `Ready: ${file.name} (${LumboApp.formatFileSize(file.size)})`;
  });

  regForm.addEventListener("submit", async (e) => {
    e.preventDefault();
    regError.classList.add("d-none");

    const firstName = document.getElementById("reg-first").value.trim();
    const middleName = document.getElementById("reg-middle").value.trim();
    const lastName = document.getElementById("reg-last").value.trim();
    const birthdate = document.getElementById("reg-birth").value;
    const purok = document.getElementById("reg-purok").value;
    const address = document.getElementById("reg-address").value.trim();
    const contactNumber = document.getElementById("reg-contact").value.trim();
    const email = document.getElementById("reg-email").value.trim();
    const password = document.getElementById("reg-password").value;

    if (!firstName || !lastName || !birthdate || !purok || !address || !contactNumber || !email || password.length < 8) {
      regError.textContent = "Please complete all required fields (password must be at least 8 characters).";
      regError.classList.remove("d-none");
      return;
    }

    if (!selectedIdMeta) {
      regError.textContent = "Please upload a valid ID (JPG, PNG, or PDF up to 5 MB).";
      regError.classList.remove("d-none");
      return;
    }

    try {
      await LumboAPI.register({
        firstName,
        middleName,
        lastName,
        birthdate,
        purok,
        address,
        contactNumber,
        email,
        password,
        validIdFile: selectedIdMeta
      });
      window.location.href = "dashboard.html";
    } catch (err) {
      regError.textContent = err.message;
      regError.classList.remove("d-none");
    }
  });
});
