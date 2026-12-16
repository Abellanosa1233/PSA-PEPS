// The leave workbook import's warnings (views/partials/leave.php leave_import_review): a pop-up when the check comes into
// view, and again when Import is clicked while a warning applies (an older version needs "Import older version").
(function () {
  const dialog = document.getElementById('leave-import-alert');
  if (!dialog || typeof dialog.showModal !== 'function') return;
  const marker = document.querySelector('input[name="_action"][value="leave.import.apply"]');
  const form = marker && marker.form;
  const older = dialog.dataset.leaveImportAlert === 'older';
  const go = dialog.querySelector('[data-leave-import-go]');
  const ask = dialog.querySelector('[data-leave-import-ask]');
  const close = dialog.querySelector('[data-leave-import-close]');
  let confirmed = false;
  let shown = false;

  // The check sits in a tab (Time off › Leave balances, Settings › Admin tools) that may be hidden; a modal opened
  // inside a hidden tab can't be seen but still blocks the whole page. Keep the pop-up directly under <body>.
  document.body.append(dialog);

  function open(asking) {
    go.hidden = !asking;
    ask.hidden = !asking;
    close.textContent = asking ? 'Cancel' : 'Check the file';
    if (!dialog.open) dialog.showModal();
    (asking ? go : close).focus();
  }
  close.addEventListener('click', () => dialog.close());
  go.addEventListener('click', () => {
    confirmed = true;
    const tick = form && form.querySelector('[data-leave-import-older]');
    if (older && tick) tick.checked = true;
    dialog.close();
    if (form) form.requestSubmit ? form.requestSubmit() : form.submit();
  });
  if (form) {
    form.addEventListener('submit', (event) => {
      if (confirmed) return;
      event.preventDefault();
      open(true);
    });
  }

  // Open it once, when the check is on screen: now, or when its tab is opened later.
  const check = form || dialog;
  const visible = () => form ? form.getClientRects().length > 0 : false;
  function showOnce() {
    if (shown || !visible()) return;
    shown = true;
    open(false);
  }
  if (form && 'IntersectionObserver' in window) {
    const watcher = new IntersectionObserver((entries) => {
      if (entries.some((entry) => entry.isIntersecting || entry.target.getClientRects().length > 0)) {
        showOnce();
        if (shown) watcher.disconnect();
      }
    });
    watcher.observe(check);
  }
  showOnce();
  document.addEventListener('click', () => setTimeout(showOnce, 0)); // a tab opened by a click
})();
