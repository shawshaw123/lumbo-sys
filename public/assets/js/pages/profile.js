document.addEventListener("DOMContentLoaded", async () => {
  const user = await LumboApp.requireResidentAuth("profile");
  if (!user) return;

  function populate(u) {
    const r = u.resident || {};
    document.getElementById("prof-id").textContent = r.resident_id || u.account_id || "—";
    document.getElementById("prof-fullname").textContent =
      r.full_name || [r.first_name, r.middle_name, r.last_name, r.suffix].filter(Boolean).join(" ") || u.display_name;
    document.getElementById("prof-birth").textContent = LumboApp.formatDate(r.birth_date);
    document.getElementById("prof-valid-id").textContent = r.has_id_file
      ? `${r.id_type || "Valid ID"} (${r.id_number || "On file"})`
      : "None";

    const isVerified = r.verification_status === "Verified";
    const badgeEl = document.getElementById("profile-verified-badge");
    badgeEl.innerHTML = isVerified
      ? `<span class="badge bg-success-subtle text-success border border-success-subtle"><i class="bi bi-patch-check-fill me-1"></i>Verified</span>`
      : `<span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle">${LumboApp.escapeHtml(r.verification_status || "Unverified")}</span>`;

    document.getElementById("prof-contact").value = r.contact_number || "";
    document.getElementById("prof-email").value = r.email || "";
    document.getElementById("prof-purok").value = r.purok || "";
    document.getElementById("prof-address").value = r.street_address || "";
  }

  populate(user);

  document.getElementById("profile-form").addEventListener("submit", async (e) => {
    e.preventDefault();
    const errEl = document.getElementById("profile-error");
    errEl.classList.add("d-none");

    const contactNumber = document.getElementById("prof-contact").value.trim();
    const email = document.getElementById("prof-email").value.trim();
    const purok = document.getElementById("prof-purok").value;
    const streetAddress = document.getElementById("prof-address").value.trim();

    if (!contactNumber || !purok || !streetAddress) {
      errEl.textContent = "Please fill in all required contact and address fields.";
      errEl.classList.remove("d-none");
      return;
    }

    try {
      const updated = await LumboAPI.updateProfile({
        contact_number: contactNumber,
        email: email || null,
        purok,
        street_address: streetAddress
      });
      populate(updated);
      if (updated.verification_reset) {
        LumboApp.showToast("Profile updated. Your account must be re-verified before requesting documents.", "warning");
      } else {
        LumboApp.showToast("Profile updated successfully.");
      }
    } catch (err) {
      errEl.textContent = err.message;
      errEl.classList.remove("d-none");
    }
  });

  document.getElementById("password-form").addEventListener("submit", async (e) => {
    e.preventDefault();
    const errEl = document.getElementById("password-error");
    errEl.classList.add("d-none");

    const currentPassword = document.getElementById("pw-current").value;
    const newPassword = document.getElementById("pw-new").value;
    if (!currentPassword || newPassword.length < 8) {
      errEl.textContent = "Enter your current password and a new password (at least 8 characters).";
      errEl.classList.remove("d-none");
      return;
    }

    try {
      await LumboAPI.changePassword(currentPassword, newPassword);
      e.target.reset();
      LumboApp.showToast("Password changed successfully.");
    } catch (err) {
      errEl.textContent = err.fields?.current_password || err.fields?.new_password || err.message;
      errEl.classList.remove("d-none");
    }
  });
});
