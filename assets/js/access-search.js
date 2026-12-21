/* Settings › Roles & access: the list follows the search box and filters without pressing Enter.
   The server renders the same page for the new filters; only the list and its Manage dialogs are swapped in. */
(() => {
  const form = document.querySelector('[data-access-search]');
  if (!form) return;
  const search = form.elements.namedItem('accessQ');
  const count = form.querySelector('[data-access-count]');
  const clear = form.querySelector('[data-access-clear]');
  let timer;
  let pending;

  function filterUrl() {
    const url = new URL(form.action);
    for (const [name, value] of new FormData(form)) {
      if (value.trim()) url.searchParams.set(name, value.trim());
    }
    return url;
  }

  async function refresh() {
    window.clearTimeout(timer);
    pending?.abort();
    const controller = new AbortController();
    pending = controller;
    const url = filterUrl();
    document.getElementById('access-results').setAttribute('aria-busy', 'true');
    try {
      const response = await fetch(url, { signal: controller.signal });
      if (!response.ok) throw new Error('Search failed');
      const page = new DOMParser().parseFromString(await response.text(), 'text/html');
      const results = page.getElementById('access-results');
      const dialogs = page.getElementById('access-dialogs');
      const total = page.querySelector('[data-access-count]');
      if (!results || !dialogs || !total) throw new Error('Search results unavailable'); // e.g. signed out
      if (controller.signal.aborted) return;
      // A Manage dialog moves to the end of the page when opened; drop it so the new one isn't a duplicate.
      document.querySelectorAll('.settings-access-dialog').forEach((dialog) => dialog.remove());
      document.getElementById('access-results').replaceWith(results);
      document.getElementById('access-dialogs').replaceWith(dialogs);
      count.textContent = total.textContent;
      clear.hidden = !['accessQ', 'accessShow', 'accessStatus'].some((name) => url.searchParams.has(name));
      window.history.replaceState(null, '', url);
    } catch {
      if (!controller.signal.aborted) form.submit(); // load the page the usual way, which also shows what went wrong
    }
  }

  function queue() {
    window.clearTimeout(timer);
    pending?.abort();
    timer = window.setTimeout(refresh, 220);
  }

  search.addEventListener('input', (event) => { if (!event.isComposing) queue(); });
  search.addEventListener('compositionend', queue);
  form.addEventListener('change', (event) => { if (event.target.matches('select')) refresh(); });
  form.addEventListener('submit', (event) => { event.preventDefault(); refresh(); });
  clear.addEventListener('click', (event) => {
    event.preventDefault();
    search.value = '';
    form.querySelectorAll('select').forEach((select) => { select.selectedIndex = 0; });
    refresh();
    search.focus();
  });
})();
