document.addEventListener("DOMContentLoaded", async () => {
  const user = await LumboApp.requireResidentAuth("profile");
  if (!user) return;

  function populate(u) {
    document.getElementById("prof-id").textContent = u.id;
    document.getElementById("prof-fullname").textContent =
      [u.firstName, u.middleName, u.lastName].filter(Boolean).join(" ");
    document.getElementById("prof-birth").textContent = LumboApp.formatDate(u.birthdate);
    document.getElementById("prof-valid-id").textContent = u.validIdFile ? u.validIdFile.name : "None";

    const badgeEl = document.getElementById("profile-verified-badge");
    badgeEl.innerHTML = u.verified
      ? `<span class="badge bg-success-subtle text-success border border-success-subtle"><i class="bi bi-patch-check-fill me-1"></i>Verified</span>`
      : `<span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle">Pending Verification</span>`;

    document.getElementById("prof-contact").value = u.contactNumber;
    document.getElementById("prof-email").value = u.email;
    document.getElementById("prof-purok").value = u.purok;
    document.getElementById("prof-address").value = u.address;
  }

  populate(user);

  document.getElementById("profile-form").addEventListener("submit", async (e) => {
    e.preventDefault();
    const errEl = document.getElementById("profile-error");
    errEl.classList.add("d-none");

    const contactNumber = document.getElementById("prof-contact").value.trim();
    const email = document.getElementById("prof-email").value.trim();
    const purok = document.getElementById("prof-purok").value;
    const address = document.getElementById("prof-address").value.trim();

    if (!contactNumber || !email || !purok || !address) {
      errEl.textContent = "Please fill in all required contact and address fields.";
      errEl.classList.remove("d-none");
      return;
    }

    try {
      const updated = await LumboAPI.updateProfile({
        contactNumber,
        email,
        purok,
        address
      });
      populate(updated);
      LumboApp.showToast("Profile updated successfully.");
    } catch (err) {
      errEl.textContent = err.message;
      errEl.classList.remove("d-none");
    }
  });
});
