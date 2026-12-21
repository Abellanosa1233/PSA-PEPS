/* The Import panels (.employee-import, .attendance-import) that open under their button, on any page: kept inside the
   page's content, since a button near the left would otherwise open its panel underneath the sidebar.
   On phones the panel is part of the page (php.css) and `left` has no effect. */
(() => {
  const OPEN = 'details.employee-import[open], details.attendance-import[open]';

  function place(details) {
    const panel = details.querySelector('.employee-import-panel, .attendance-import-panel');
    const area = (details.closest('main') || document.body).getBoundingClientRect();
    if (!panel) return;
    const button = details.getBoundingClientRect();
    const width = panel.offsetWidth;
    const lowest = area.left + 12;
    const highest = area.right - 12 - width;
    // Lined up with the button's left edge when there is room, else moved left as far as needed.
    const left = Math.max(lowest, Math.min(button.left, highest));
    panel.style.left = left - button.left + 'px';
    panel.style.right = 'auto';
  }

  // "toggle" doesn't bubble, so it is caught on the way down.
  document.addEventListener('toggle', (event) => {
    if (!event.target.matches?.(OPEN)) return;
    // One panel at a time, so they don't cover each other.
    document.querySelectorAll(OPEN).forEach((other) => { if (other !== event.target) other.open = false; });
    place(event.target);
  }, true);
  window.addEventListener('resize', () => document.querySelectorAll(OPEN).forEach(place));
})();
