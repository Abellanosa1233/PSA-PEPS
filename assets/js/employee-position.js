/* Position picker in the Add/Edit employee forms: a searchable list of the positions for the
   chosen employment type, each with its abbreviation (e.g. "SS II  Statistical Specialist").
   The text input keeps name="title", so the form posts the position name as before; the
   datalist the server renders stays only as the fallback when this script doesn't run. */
for (const field of document.querySelectorAll('[data-employee-position]')) {
  const input = field.querySelector('input');
  const fallbackList = field.querySelector('datalist');
  const type = input.form.elements.namedItem('type');
  const catalog = JSON.parse(field.dataset.employeePosition);
  const has = (object, key) => Object.prototype.hasOwnProperty.call(object, key);
  const uid = 'position-picker-' + Math.random().toString(36).slice(2, 8);

  // Labels come as "CODE – Name" (or just the name when there is no abbreviation).
  function choices() {
    return Object.entries(catalog[type.value] ?? {}).map(([name, label]) => {
      const current = label.endsWith(' (current)');
      const code = !current && label !== name && label.endsWith(' – ' + name) ? label.slice(0, -(name.length + 3)) : '';
      return { name, code, current };
    });
  }

  const wrap = document.createElement('div');
  wrap.className = 'position-picker';
  input.replaceWith(wrap);
  wrap.append(input);
  input.removeAttribute('list');
  fallbackList?.remove();
  input.setAttribute('role', 'combobox');
  input.setAttribute('aria-autocomplete', 'list');
  input.setAttribute('aria-expanded', 'false');
  input.setAttribute('aria-controls', uid);

  const toggle = document.createElement('button');
  toggle.type = 'button';
  toggle.className = 'position-picker-toggle';
  toggle.tabIndex = -1;
  toggle.setAttribute('aria-label', 'Show positions');
  toggle.innerHTML = '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>';

  const panel = document.createElement('div');
  panel.className = 'position-picker-panel';
  panel.hidden = true;
  const head = document.createElement('div');
  head.className = 'position-picker-head';
  const list = document.createElement('ul');
  list.className = 'position-picker-list';
  list.id = uid;
  list.setAttribute('role', 'listbox');
  panel.append(head, list);
  wrap.append(toggle, panel);

  let active = -1;
  let shown = [];

  function validate() {
    const value = input.value.trim();
    const valid = !value || has(catalog[type.value] ?? {}, value);
    input.setCustomValidity(valid ? '' : 'Choose a position listed for this employment type.');
  }

  function highlight(text, query) {
    const span = document.createElement('span');
    const at = query ? text.toLowerCase().indexOf(query) : -1;
    if (at < 0) { span.textContent = text; return span; }
    const mark = document.createElement('mark');
    mark.textContent = text.slice(at, at + query.length);
    span.append(text.slice(0, at), mark, text.slice(at + query.length));
    return span;
  }

  function render(filter) {
    const query = filter.trim().toLowerCase();
    const all = choices();
    shown = query ? all.filter((c) => (c.name + ' ' + c.code).toLowerCase().includes(query)) : all;
    const typeLabel = type.value || 'this employment type';
    head.textContent = query
      ? `${shown.length} of ${all.length} positions · ${typeLabel}`
      : `${all.length} position${all.length === 1 ? '' : 's'} · ${typeLabel}`;
    list.replaceChildren(...shown.map((choice, index) => {
      const item = document.createElement('li');
      item.id = `${uid}-${index}`;
      item.className = 'position-picker-option';
      item.setAttribute('role', 'option');
      const selected = choice.name === input.value.trim();
      item.setAttribute('aria-selected', selected ? 'true' : 'false');
      const code = document.createElement('span');
      code.className = 'position-picker-code' + (choice.code ? '' : ' empty');
      code.append(choice.code ? highlight(choice.code, query) : '—');
      const name = highlight(choice.name, query);
      name.className = 'position-picker-name';
      item.append(code, name);
      if (choice.current) {
        const note = document.createElement('small');
        note.textContent = 'current, not on the list';
        item.append(note);
      }
      item.addEventListener('mousedown', (event) => event.preventDefault()); // keep focus in the input
      item.addEventListener('click', () => choose(choice.name));
      return item;
    }));
    if (!shown.length) {
      const empty = document.createElement('li');
      empty.className = 'position-picker-empty';
      empty.textContent = all.length ? `No position matches “${filter.trim()}”.` : 'Choose an employment type first.';
      list.append(empty);
    }
    const selectedIndex = shown.findIndex((c) => c.name === input.value.trim());
    setActive(query ? (shown.length ? 0 : -1) : selectedIndex);
  }

  function setActive(index) {
    active = index;
    list.querySelectorAll('.position-picker-option').forEach((item, i) => item.classList.toggle('active', i === index));
    const item = index >= 0 ? list.children[index] : null;
    if (item) {
      input.setAttribute('aria-activedescendant', item.id);
      item.scrollIntoView({ block: 'nearest' });
    } else {
      input.removeAttribute('aria-activedescendant');
    }
  }

  function open(filter = '') {
    render(filter);
    panel.hidden = false;
    wrap.classList.add('open');
    input.setAttribute('aria-expanded', 'true');
  }

  function close() {
    panel.hidden = true;
    wrap.classList.remove('open');
    input.setAttribute('aria-expanded', 'false');
    input.removeAttribute('aria-activedescendant');
  }

  function choose(name) {
    input.value = name;
    close();
    validate();
    input.dispatchEvent(new Event('change', { bubbles: true }));
  }

  input.addEventListener('focus', () => open());
  input.addEventListener('click', () => { if (panel.hidden) open(); });
  input.addEventListener('input', () => { open(input.value); validate(); });
  input.addEventListener('blur', () => {
    // Typing the exact name or abbreviation is enough; anything else stays and fails validation.
    const typed = input.value.trim().toLowerCase();
    const match = typed && choices().find((c) => c.name.toLowerCase() === typed || c.code.toLowerCase() === typed);
    if (match && match.name !== input.value) input.value = match.name;
    close();
    validate();
  });
  input.addEventListener('keydown', (event) => {
    if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
      event.preventDefault();
      if (panel.hidden) { open(); return; }
      if (!shown.length) return;
      const step = event.key === 'ArrowDown' ? 1 : -1;
      setActive(active < 0 ? (step > 0 ? 0 : shown.length - 1) : (active + step + shown.length) % shown.length);
    } else if (event.key === 'Enter' && !panel.hidden) {
      if (active >= 0 && shown[active]) { event.preventDefault(); choose(shown[active].name); }
    } else if (event.key === 'Escape' && !panel.hidden) {
      event.preventDefault();
      event.stopPropagation(); // close the list, not the dialog
      close();
    }
  });
  toggle.addEventListener('mousedown', (event) => event.preventDefault());
  toggle.addEventListener('click', () => {
    if (panel.hidden) { input.focus(); open(); } else close();
  });

  input.addEventListener('change', validate);
  type.addEventListener('change', () => {
    if (!has(catalog[type.value] ?? {}, input.value.trim())) input.value = '';
    validate();
    if (!panel.hidden) render(input.value);
    input.dispatchEvent(new Event("change", { bubbles: true }));
  });
  validate();
}
