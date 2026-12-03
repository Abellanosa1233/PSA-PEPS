/* System access card (employee profile): the end date is only for Temporary access, where it's required. */
for (const select of document.querySelectorAll('[data-role-select]')) {
  const until = select.form.querySelector('[data-role-until]');
  const input = until?.querySelector('input');
  const sync = () => {
    const temporary = select.value === 'temporary';
    until.hidden = !temporary;
    input.required = temporary;
  };
  if (until && input) {
    select.addEventListener('change', sync);
    sync();
  }
}
