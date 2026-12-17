/* Header Help button: opens "How this page works". A dot marks a guide this browser hasn't opened yet. */
(function () {
    var btn = document.querySelector('[data-page-guide]');
    var dialog = document.getElementById('page-guide-dialog');
    if (!btn || !dialog) return;
    var key = 'hrms-guide-seen:' + btn.getAttribute('data-page-guide');
    var dot = btn.querySelector('.page-guide-dot');
    var seen = false;
    try { seen = localStorage.getItem(key) === '1'; } catch (e) {}
    if (dot && !seen) dot.hidden = false;
    document.body.appendChild(dialog);
    btn.addEventListener('click', function () {
        if (dialog.showModal) dialog.showModal(); else dialog.setAttribute('open', '');
        if (dot) dot.hidden = true;
        try { localStorage.setItem(key, '1'); } catch (e) {}
    });
    dialog.addEventListener('click', function (event) { if (event.target === dialog) dialog.close(); });
})();
