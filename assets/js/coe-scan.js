/* "Scan with phone" on the desktop, in a COE request or a Special Order: shows the QR code (route coe-scan), then waits for
   the scan to arrive and offers to preview and send it. */
(() => {
    const dashboard = document.querySelector('[data-scan-dashboard]');
    if (!dashboard) return;

    // The name of a file chosen instead (signed_copy_forms, api/lib/web.php).
    dashboard.addEventListener('change', (event) => {
        const name = event.target.closest('.coe-pdf-picker')?.querySelector('[data-file-name]');
        if (name) name.textContent = event.target.files[0]?.name ?? 'No file selected';
    });

    function endpoint(panel, op, revision) {
        const url = new URL('coe-scan', window.location.href);
        url.search = new URLSearchParams({ op, id: panel.dataset.requestId });
        if (revision) url.searchParams.set('revision', revision);
        return url;
    }

    async function request(url, options) {
        const response = await fetch(url, options);
        const result = await response.json();
        if (!response.ok) throw new Error(result.error || 'The scan service is unavailable.');
        return result;
    }

    function showStatus(element, message) {
        if (element.textContent !== message) element.textContent = message;
        element.hidden = !message;
    }

    let polling = false;
    async function checkAttachment() {
        const panel = dashboard.querySelector('dialog[open] [data-coe-scan]:not([hidden])');
        if (!panel?.getClientRects().length || polling || document.hidden) return;
        const status = panel.querySelector('[data-coe-attachment-status]');
        const release = panel.querySelector('[data-coe-release]');
        const revision = release.elements.namedItem('draftRevision');
        polling = true;
        try {
            const { attachment } = await request(endpoint(panel, 'status'));
            release.hidden = !attachment;
            showStatus(status, attachment ? 'Attached: ' + attachment.name : '');
            if (attachment) {
                if (panel.dataset.waiting === 'true' && (panel.dataset.previousRevision || '') !== attachment.revision) {
                    panel.querySelector('[data-coe-code]').hidden = true;
                    showStatus(panel.querySelector('[data-coe-pair-status]'), '');
                    delete panel.dataset.waiting;
                }
                release.querySelector('[data-coe-scan-preview]').href = endpoint(panel, 'preview', attachment.revision);
            }
            revision.value = attachment?.revision ?? '';
        } catch (error) {
            release.hidden = true;
            const pairStatus = panel.querySelector('[data-coe-pair-status]');
            showStatus(status, pairStatus.textContent === error.message ? '' : error.message);
        } finally {
            polling = false;
        }
    }

    dashboard.addEventListener('click', async (event) => {
        const button = event.target.closest('[data-coe-pair]');
        if (!button) {
            checkAttachment();
            return;
        }
        const panel = button.closest('[data-coe-scan]');
        const status = panel.querySelector('[data-coe-pair-status]');
        const code = panel.querySelector('[data-coe-code]');
        button.disabled = true;
        code.hidden = true;
        showStatus(status, 'Generating QR code…');
        try {
            const body = new URLSearchParams({
                _token: panel.querySelector('[name="_token"]').value,
                origin: window.location.origin,
            });
            const pair = await request(endpoint(panel, 'pair'), { method: 'POST', body });
            const link = code.querySelector('[data-coe-phone-link]');
            link.href = pair.url;
            link.querySelector('img').src = pair.qr;
            panel.dataset.previousRevision = pair.previousRevision ?? '';
            panel.dataset.waiting = 'true';
            code.hidden = false;
            showStatus(status, 'Waiting for the scan. The QR code expires in ' + pair.minutes + ' minutes.');
            window.setTimeout(() => {
                if (link.href !== pair.url || panel.dataset.waiting !== 'true') return;
                code.hidden = true;
                delete panel.dataset.waiting;
                showStatus(status, 'QR code expired. Select Scan with phone to generate a new one.');
            }, pair.minutes * 60_000);
        } catch (error) {
            showStatus(status, error.message);
            const attachmentStatus = panel.querySelector('[data-coe-attachment-status]');
            if (attachmentStatus.textContent === error.message) showStatus(attachmentStatus, '');
        } finally {
            button.disabled = false;
        }
    });
    window.setInterval(checkAttachment, 3000);
    document.addEventListener('visibilitychange', checkAttachment);
    checkAttachment();
})();
