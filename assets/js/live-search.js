/* Live search, on every page: a list follows its search box and filters without pressing Enter.
   The server renders the same page for the new filters and only the parts named by the form are swapped in.

   <form method="get" action="…" data-live-search="#results, .match-count">
     data-live-search   the parts of the page to replace, as selectors (never one holding the search box itself)
     data-live-links    links, forms and hidden inputs elsewhere on the page that carry the same filters (optional)
     data-live-drop     elements to remove first, such as dialogs that moved out of the results (optional)
   A "Clear" link in or next to the form: data-live-clear, with `hidden` while there is nothing to clear.
   Keep the submit button in <noscript>: it is only needed without JavaScript.

   Content that is swapped in must work through listeners on document: its own scripts don't run again. */
(() => {
  const forms = Array.from(document.querySelectorAll('form[data-live-search]'));
  const clearLink = (form) => form.querySelector('[data-live-clear]') || form.parentElement.querySelector('[data-live-clear]');

  forms.forEach((form, index) => {
    const regions = form.dataset.liveSearch.split(',').map((selector) => selector.trim());
    const clear = clearLink(form);
    let timer;
    let pending;

    function filterUrl() {
      const url = new URL(form.action);
      url.search = '';
      for (const [name, value] of new FormData(form)) {
        // An empty choice can mean something (Everyone, not just Active), so only empty text is left out.
        const control = form.elements.namedItem(name);
        if (value.trim() || control?.tagName === 'SELECT') url.searchParams.set(name, value.trim());
      }
      return url;
    }

    function setBusy(busy) {
      regions.forEach((selector) => document.querySelector(selector)?.setAttribute('aria-busy', String(busy)));
    }

    function showProblem(text) {
      let note = form.querySelector('[data-live-problem]');
      if (!text) {
        note?.remove();
        return;
      }
      if (!note) {
        note = document.createElement('span');
        note.className = 'muted';
        note.setAttribute('role', 'alert');
        note.setAttribute('data-live-problem', '');
        form.append(note);
      }
      note.textContent = text;
    }

    function swap(page) {
      const pairs = regions.map((selector) => [document.querySelector(selector), page.querySelector(selector)]);
      if (pairs.some(([current, next]) => current && !next)) return false; // e.g. signed out
      if (form.dataset.liveDrop) document.querySelectorAll(form.dataset.liveDrop).forEach((element) => element.remove());
      pairs.forEach(([current, next]) => current?.replaceChildren(...next.childNodes));
      if (form.dataset.liveLinks) {
        const fresh = page.querySelectorAll(form.dataset.liveLinks);
        document.querySelectorAll(form.dataset.liveLinks).forEach((element, i) => {
          for (const attribute of ['href', 'action', 'value']) {
            if (element.hasAttribute(attribute) && fresh[i]?.hasAttribute(attribute)) {
              element.setAttribute(attribute, fresh[i].getAttribute(attribute));
            }
          }
        });
      }
      return true;
    }

    // The search box and filters as the page for this address has them (after Clear).
    function resetControls(freshForm) {
      for (const control of form.elements) {
        const fresh = control.name && freshForm.elements.namedItem(control.name);
        if (fresh) control.value = fresh.value;
      }
    }

    async function refresh(url = filterUrl(), reset = false) {
      window.clearTimeout(timer);
      pending?.abort();
      const controller = new AbortController();
      pending = controller;
      setBusy(true);
      let text;
      try {
        const response = await fetch(url, { signal: controller.signal, headers: { 'X-Horizon-View': 'live-search' } });
        if (response.ok) text = await response.text();
      } catch {
        if (controller.signal.aborted) return;
        setBusy(false);
        showProblem('Couldn’t update the list. Check your connection, then press Enter to try again.');
        return;
      }
      if (controller.signal.aborted) return;
      const page = text === undefined ? null : new DOMParser().parseFromString(text, 'text/html');
      const freshForm = page?.querySelectorAll('form[data-live-search]')[index];
      if (!freshForm || !swap(page)) {
        window.location.assign(url); // load the page the usual way, which also shows what went wrong
        return;
      }
      if (reset) resetControls(freshForm);
      const freshClear = clearLink(freshForm);
      if (clear && freshClear) {
        clear.hidden = freshClear.hidden;
        clear.href = freshClear.getAttribute('href');
      }
      setBusy(false);
      showProblem('');
      window.history.replaceState(window.history.state, '', url);
    }

    function queue() {
      window.clearTimeout(timer);
      pending?.abort();
      timer = window.setTimeout(() => refresh(), 220);
    }

    form.addEventListener('input', (event) => {
      if (event.target.matches('input[type="search"]') && !event.isComposing) queue();
    });
    form.addEventListener('compositionend', queue);
    form.addEventListener('change', (event) => {
      if (event.target.matches('select, input[type="date"]')) queue();
    });
    form.addEventListener('submit', (event) => {
      event.preventDefault();
      refresh();
    });
    clear?.addEventListener('click', (event) => {
      if (event.ctrlKey || event.metaKey || event.shiftKey) return;
      event.preventDefault();
      refresh(new URL(clear.href), true);
      form.querySelector('input[type="search"]').focus();
    });
  });
})();
