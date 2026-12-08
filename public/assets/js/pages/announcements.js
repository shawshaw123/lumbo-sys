document.addEventListener("DOMContentLoaded", async () => {
  const user = await LumboApp.requireResidentAuth("announcements");
  if (!user) return;

  const allAnnouncements = await LumboAPI.getAnnouncements();
  const grid = document.getElementById("announcements-grid");
  const searchInput = document.getElementById("ann-search");
  const catSelect = document.getElementById("ann-category");

  function render() {
    const q = searchInput.value.trim().toLowerCase();
    const cat = catSelect.value;

    const filtered = allAnnouncements.filter((a) => {
      const matchCat = cat === "ALL" || a.category === cat;
      const matchSearch =
        !q ||
        (a.title || "").toLowerCase().includes(q) ||
        (a.summary || "").toLowerCase().includes(q) ||
        (a.content || "").toLowerCase().includes(q);
      return matchCat && matchSearch;
    });

    if (filtered.length === 0) {
      grid.innerHTML = `
        <div class="col-12">
          <div class="card-lumbo p-5 text-center text-muted">
            <i class="bi bi-megaphone fs-1 d-block mb-2"></i>
            No announcements match your filter.
          </div>
        </div>`;
      return;
    }

    grid.innerHTML = filtered
      .map(
        (a) => `
      <div class="col-md-6">
        <article class="card-lumbo p-4 h-100 d-flex flex-column">
          <div class="d-flex justify-content-between align-items-center mb-2">
            <div class="d-flex gap-2 align-items-center">
              ${a.is_pinned ? `<span class="badge bg-success"><i class="bi bi-pin-angle-fill me-1"></i>Pinned</span>` : ""}
              <span class="badge bg-light text-dark border">${LumboApp.escapeHtml(a.category || "General")}</span>
            </div>
            <span class="small text-muted">${LumboApp.formatDate(a.date_posted)}</span>
          </div>
          <h2 class="h5 fw-bold mb-2">${LumboApp.escapeHtml(a.title)}</h2>
          ${a.summary ? `<p class="fw-medium text-secondary small mb-2">${LumboApp.escapeHtml(a.summary)}</p>` : ""}
          <p class="small text-muted mb-3 flex-grow-1">${LumboApp.escapeHtml(a.content)}</p>
          <div class="small text-muted border-top pt-2">
            <i class="bi bi-person-badge me-1"></i>Posted by ${LumboApp.escapeHtml(a.posted_by_name || "Barangay Hall")}
          </div>
        </article>
      </div>`
      )
      .join("");
  }

  searchInput.addEventListener("input", render);
  catSelect.addEventListener("change", render);
  render();
});
