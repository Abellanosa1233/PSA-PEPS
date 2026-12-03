(() => {
  const dialog = document.getElementById('timeoff-employee-dialog');
  const title = document.getElementById('timeoff-employee-name');
  const subtitle = document.getElementById('timeoff-employee-subtitle');
  const closeButton = dialog?.querySelector('[data-close-employee-details]');

  if (!dialog || !title || !subtitle || !closeButton || typeof dialog.showModal !== 'function') return;

  document.addEventListener('click', (event) => {
    const trigger = event.target.closest?.('.timeoff-employee-trigger');
    if (!trigger) return;

    const details = JSON.parse(trigger.dataset.employeeDetails);
    title.textContent = details.name;
    subtitle.textContent = [details.position, details.employmentType].filter(Boolean).join(' · ') || 'Employee information';
    dialog.querySelectorAll('[data-employee-field]').forEach((field) => {
      const value = details[field.dataset.employeeField];
      field.textContent = value || '—';
    });
    if (!dialog.open) dialog.showModal();
  });

  closeButton.addEventListener('click', () => dialog.close());
  dialog.addEventListener('click', (event) => {
    if (event.target === dialog) dialog.close();
  });
})();
