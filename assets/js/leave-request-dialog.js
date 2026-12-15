// Details for the leave form: only the choices that go with the chosen leave type, then the place or illness.
document.querySelectorAll('[data-leave-detail]').forEach((box) => {
  const type = box.closest('form').elements.namedItem('type');
  const detail = box.querySelector('[name="detail"]');
  const text = box.querySelector('[name="detailText"]').closest('label');
  const update = () => {
    const choices = Array.from(detail.options).filter((option) => option.value);
    choices.forEach((option) => { option.hidden = option.disabled = !option.dataset.for.split('|').includes(type.value); });
    if (detail.selectedOptions[0]?.disabled) detail.value = '';
    box.hidden = choices.every((option) => option.disabled);
    const ask = detail.selectedOptions[0]?.dataset.text || ''; // what the text box asks for, if anything
    text.hidden = !ask;
    text.querySelector('span').textContent = ask;
  };
  type.addEventListener('change', update);
  detail.addEventListener('change', update);
  update();
  box.addEventListener('leave-detail-refresh', update); // after a refused request is filled back in, below
});

(() => {
  const dialog = document.getElementById('leave-request-dialog');
  const openButton = document.querySelector('[data-open-leave-request]');
  const form = dialog?.querySelector('form');

  if (!dialog || !openButton || !form || typeof dialog.showModal !== 'function') return;

  openButton.addEventListener('click', () => {
    if (!dialog.open) dialog.showModal();
  });
  dialog.querySelectorAll('[data-close-leave-request]').forEach((button) => {
    button.addEventListener('click', () => dialog.close());
  });
  dialog.addEventListener('click', (event) => {
    if (event.target === dialog) dialog.close();
  });
  // Reached through a "Request leave" button: open the form straight away.
  if (dialog.hasAttribute('data-auto-open') && !dialog.open) dialog.showModal();

  const feedbackElement = document.getElementById('shared-form-feedback');
  if (!feedbackElement) return;

  const feedback = JSON.parse(feedbackElement.dataset.feedback);
  if (feedback.action !== 'leave.create') return;

  const values = feedback.values || {};
  ['empId', 'type', 'start', 'end', 'reason', 'detailText'].forEach((name) => {
    if (Object.hasOwn(values, name)) form.elements.namedItem(name).value = values[name];
  });
  const detailBox = form.querySelector('[data-leave-detail]');
  detailBox.dispatchEvent(new Event('leave-detail-refresh')); // the choices for this leave type, then the one picked
  form.elements.namedItem('detail').value = values.detail || '';
  detailBox.dispatchEvent(new Event('leave-detail-refresh'));
  const approveNow = form.elements.namedItem('approveNow');
  if (approveNow) approveNow.checked = Object.hasOwn(values, 'approveNow');

  const invalidField = feedback.field ? form.elements.namedItem(feedback.field) : null;
  const fieldContainer = invalidField?.closest('.field');
  if (fieldContainer) {
    const error = document.createElement('span');
    error.className = 'field-error';
    error.id = 'leave-request-field-error';
    error.setAttribute('aria-live', 'polite');
    error.textContent = feedback.message;
    fieldContainer.append(error);
    invalidField.setAttribute('aria-invalid', 'true');
    invalidField.setAttribute('aria-describedby', error.id);
  } else {
    const error = document.createElement('p');
    error.className = 'form-error';
    error.setAttribute('role', 'alert');
    error.textContent = feedback.message;
    dialog.querySelector('.modal-body').prepend(error);
  }

  dialog.showModal();
  invalidField?.focus();
})();
