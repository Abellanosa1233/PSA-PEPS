/* System access card (employee profile). The forms open in a dialog that holds a copy of them,
   so these listen on the whole document rather than on the original fields.
   - Change role: the end date is only for Temporary access, where it's required.
   - Hand over Office Head: the last working day only matters when the outgoing CSS is leaving. */
(function () {
  const toggles = [
    { select: '[data-role-select]', box: '[data-role-until]', show: (value) => value === 'temporary' },
    { select: '[data-handover-next]', box: '[data-handover-leave]', show: (value) => value === '__leave__' },
  ];

  function sync(select, toggle) {
    const box = select.form && select.form.querySelector(toggle.box);
    const input = box && box.querySelector('input');
    if (!box || !input) return;
    const visible = toggle.show(select.value);
    box.hidden = !visible;
    input.required = visible;
  }

  document.addEventListener('change', (event) => {
    for (const toggle of toggles) {
      if (event.target.matches && event.target.matches(toggle.select)) sync(event.target, toggle);
    }
  });

  function syncAll() {
    for (const toggle of toggles) {
      for (const select of document.querySelectorAll(toggle.select)) sync(select, toggle);
    }
  }
  syncAll();
  // A dialog copy is made when it opens: set its fields to match its current choice.
  document.addEventListener('click', () => setTimeout(syncAll, 0), true);
}());
