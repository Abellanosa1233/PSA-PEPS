/* Tabs in a card (HR's Attendance page and Personal Data Sheet list): the line under the tabs and the panels slide when
   another tab is chosen, by click, arrow keys, or a swipe on a phone.

   <section class="card attendance-tab-workspace" data-slide-tabs="tab">
     <nav class="attendance-tabs" role="tablist"> <button class="attendance-tab" role="tab" aria-controls="ID" aria-selected data-slide-tab> …
     <section class="attendance-tab-panel" role="tabpanel" id="ID" data-key="…" hidden> …
   data-slide-tabs may name an address parameter: the open panel's data-key goes in it, so a reload stays on that tab.
   A link ending in #ID opens that panel. */
(() => {
  document.querySelectorAll('[data-slide-tabs]').forEach((root) => {
    const list = root.querySelector('[role="tablist"]');
    const tabs = Array.from(root.querySelectorAll('[data-slide-tab]'));
    const panelOf = (tab) => document.getElementById(tab.getAttribute('aria-controls'));
    const current = () => tabs.findIndex((tab) => tab.getAttribute('aria-selected') === 'true');
    if (!list || !tabs.length) return;

    function moveLine() {
      const tab = tabs[current()];
      list.style.setProperty('--tab-x', tab.offsetLeft + 'px');
      list.style.setProperty('--tab-w', tab.offsetWidth + 'px');
    }

    function open(index, moveFocus = false) {
      const from = current();
      tabs.forEach((tab, i) => {
        tab.setAttribute('aria-selected', String(i === index));
        tab.tabIndex = i === index ? 0 : -1;
        const panel = panelOf(tab);
        panel.hidden = i !== index;
        panel.classList.remove('slide-from-left', 'slide-from-right');
      });
      const panel = panelOf(tabs[index]);
      if (index !== from) panel.classList.add(index > from ? 'slide-from-right' : 'slide-from-left');
      moveLine();
      tabs[index].scrollIntoView({ block: 'nearest', inline: 'nearest' });
      if (moveFocus) tabs[index].focus();
      if (root.dataset.slideTabs) {
        const url = new URL(window.location.href);
        if (panel.dataset.key) url.searchParams.set(root.dataset.slideTabs, panel.dataset.key);
        else url.searchParams.delete(root.dataset.slideTabs);
        window.history.replaceState(window.history.state, '', url);
      }
    }

    tabs.forEach((tab, index) => {
      tab.addEventListener('click', () => open(index));
      tab.addEventListener('keydown', (event) => {
        const next = { ArrowRight: (index + 1) % tabs.length, ArrowLeft: (index - 1 + tabs.length) % tabs.length, Home: 0, End: tabs.length - 1 }[event.key];
        if (next === undefined) return;
        event.preventDefault();
        open(next, true);
      });
    });

    // A swipe sideways on the panel, unless it starts in a field or in something that itself scrolls sideways.
    let start = null;
    const ownsSwipe = (element) => {
      if (element.closest('input, select, textarea, dialog')) return true;
      for (let el = element; el && el !== root; el = el.parentElement) {
        if (el.scrollWidth > el.clientWidth + 1 && /auto|scroll/.test(getComputedStyle(el).overflowX)) return true;
      }
      return false;
    };
    root.addEventListener('touchstart', (event) => {
      start = event.touches.length === 1 && !ownsSwipe(event.target) ? event.touches[0] : null;
    }, { passive: true });
    root.addEventListener('touchend', (event) => {
      if (!start) return;
      const x = event.changedTouches[0].clientX - start.clientX;
      const y = event.changedTouches[0].clientY - start.clientY;
      start = null;
      const next = current() + (x < 0 ? 1 : -1);
      if (Math.abs(x) > 70 && Math.abs(x) > Math.abs(y) * 2 && tabs[next]) open(next);
    });

    moveLine();
    root.setAttribute('data-ready', ''); // from here on the sliding line replaces each tab's own (php.css)
    new ResizeObserver(moveLine).observe(list);
    document.fonts?.ready.then(moveLine);

    const linked = window.location.hash && tabs.findIndex((tab) => '#' + tab.getAttribute('aria-controls') === window.location.hash);
    if (typeof linked === 'number' && linked >= 0) {
      if (linked !== current()) open(linked);
      window.requestAnimationFrame(() => panelOf(tabs[linked]).scrollIntoView({ block: 'start' }));
    }
  });
})();
