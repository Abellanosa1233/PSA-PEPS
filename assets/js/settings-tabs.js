(() => {
  const roots = document.querySelectorAll('[data-settings-root], [data-timeoff-root]');

  roots.forEach((root) => {
    const tabs = Array.from(root.querySelectorAll('[data-settings-tab], [data-timeoff-tab]'));
    if (!tabs.length) return;

    // The open tab goes in the address (?tab= on Settings, ?section= on Time off), so page links,
    // a reload or Back come back to it instead of the first tab.
    const param = root.hasAttribute('data-timeoff-root') ? 'section' : 'tab';
    function remember(tab) {
      const key = tab.id.replace(/^(settings|timeoff)-tab-/, '');
      const url = new URL(window.location.href);
      if (url.searchParams.get(param) === key) return;
      url.searchParams.set(param, key);
      history.replaceState(history.state, '', url);
    }

    function activate(tab, moveFocus = false, user = true) {
      if (user) remember(tab);
      tabs.forEach((item) => {
        const active = item === tab;
        const panel = document.getElementById(item.getAttribute('aria-controls'));
        item.setAttribute('aria-selected', String(active));
        item.tabIndex = active ? 0 : -1;
        if (panel) panel.hidden = !active;
      });
      if (moveFocus) tab.focus();
    }

    tabs.forEach((tab, index) => {
      tab.addEventListener('click', () => activate(tab));
      tab.addEventListener('keydown', (event) => {
        let nextIndex;
        if (event.key === 'ArrowRight') nextIndex = (index + 1) % tabs.length;
        else if (event.key === 'ArrowLeft') nextIndex = (index - 1 + tabs.length) % tabs.length;
        else if (event.key === 'Home') nextIndex = 0;
        else if (event.key === 'End') nextIndex = tabs.length - 1;
        else return;
        event.preventDefault();
        activate(tabs[nextIndex], true);
      });
    });

    activate(tabs.find((tab) => tab.getAttribute('aria-selected') === 'true') || tabs[0], false, false);
  });
})();
