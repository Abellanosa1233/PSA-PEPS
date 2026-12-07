(() => {
  const roots = document.querySelectorAll('[data-settings-root], [data-timeoff-root]');

  roots.forEach((root) => {
    const tabs = Array.from(root.querySelectorAll('[data-settings-tab], [data-timeoff-tab]'));
    if (!tabs.length) return;

    function activate(tab, moveFocus = false) {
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

    activate(tabs.find((tab) => tab.getAttribute('aria-selected') === 'true') || tabs[0]);
  });
})();
