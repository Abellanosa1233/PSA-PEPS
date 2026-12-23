<?php
$selectedId = (int) ($_GET['id'] ?? 0);
$requests = coe_requests_for_staff($state['user'], $selectedId > 0 ? $selectedId : null);
$archive = ($_GET['archive'] ?? '') === '1' || ($selectedId > 0 && !empty($requests[0]['archived']));
$search = $archive && is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';
$fragment = !empty($coeSearchFragment);
$requests = array_map(function ($request) {
    $details = json_decode($request['details'], true) ?: [];
    return $request + ['savedDetails' => $details, 'displayName' => $details['name'] ?? $request['employeeName']];
}, $requests);
$suggestions = [];
if ($selectedId === 0) {
    $requests = array_values(array_filter($requests, function ($request) use ($archive) {
        return (bool) $request['archived'] === $archive;
    }));
    if ($archive) {
        usort($requests, function ($a, $b) {
            return [$b['sentAt'] ?? $b['createdAt'], (int) $b['id']] <=> [$a['sentAt'] ?? $a['createdAt'], (int) $a['id']];
        });
        if (!$fragment) {
            foreach ($requests as $request) $suggestions[] = $request['employeeName'];
        }
        if ($search !== '') {
            $requests = array_values(array_filter($requests, function ($request) use ($search) {
                foreach ([$request['employeeName'], $request['displayName']] as $value) {
                    if (mb_stripos($value, $search) !== false) return true;
                }
                return false;
            }));
        }
    }
}
$pageRows = paginate($requests, 'p', 10);
$canVerify = is_coe_focal($state['user']);
$viewOnly = document_view_only($state['user']); // HR Head and Admin / HR: no Edit request, and the Secretary sends the signed copy
$selfId = (int) ($state['user']['selfEmployeeId'] ?? 0);
$verifyError = ($formError['shared']['action'] ?? '') === 'coe.verify' ? $formError['shared'] : [];
$editError = ($formError['shared']['action'] ?? '') === 'coe.update' ? $formError['shared'] : [];
$sendError = ($formError['shared']['action'] ?? '') === 'coe.send' ? $formError['shared'] : [];
$rows = array_map(function ($request) {
    return $request + [
        'period' => self_date_range($request['start'], $request['end'] ?: $request['start']),
        'submitted' => (new DateTimeImmutable($request['createdAt']))->format('M j, Y'),
    ];
}, $pageRows['rows']);
?>
<?php if (!$fragment): ?>
<div class="employee-dashboard" id="coe-requests-dashboard" data-scan-dashboard>
    <div class="page-head">
        <div><h1>COE requests</h1><p>View employee requests<?= $viewOnly === '' ? ', correct details,' : '' ?> and print certificates. A focal person (salary grade <?= COE_FOCAL_MIN_GRADE ?> and above) verifies each request before it’s printed or sent.</p></div>
        <?php if ($selectedId > 0): ?>
            <div class="actions"><?php link_to('coe-requests', $archive ? 'Back to archive' : 'Open requests', $archive ? ['archive' => 1] : [], 'btn'); ?></div>
        <?php endif; ?>
    </div>
    <?php if ($selectedId === 0): ?>
        <nav class="toolbar" aria-label="COE request sections">
            <a class="btn<?= !$archive ? ' primary' : '' ?>" href="<?= h(page_url('coe-requests')) ?>"<?= !$archive ? ' aria-current="page"' : '' ?>>Open requests</a>
            <a class="btn<?= $archive ? ' primary' : '' ?>" href="<?= h(page_url('coe-requests', ['archive' => 1])) ?>"<?= $archive ? ' aria-current="page"' : '' ?>>Archive</a>
        </nav>
        <?php if ($archive): ?>
            <form class="toolbar coe-archive-search" method="get" action="<?= h(page_url('coe-requests')) ?>" data-coe-archive-search>
                <input type="hidden" name="archive" value="1">
                <input class="input grow" name="q" type="search" value="<?= h($search) ?>" placeholder="Search by requester name" aria-label="Search by requester name"
                    autocomplete="off" list="coe-archive-suggestions">
                <datalist id="coe-archive-suggestions" data-options="<?= html_json(array_values(array_unique($suggestions))) ?>"></datalist>
                <button type="submit" class="btn">Search</button>
                <span class="muted" role="status" data-coe-search-status></span>
            </form>
        <?php endif; ?>
    <?php endif; ?>
<?php endif; ?>
    <div id="coe-archive-results">
    <?php
    card($archive ? 'Archived COE requests' : 'Certificate of Employment requests', 'phone-cards coe-request-list');
    $headers = ['Employee', 'Project', 'Period covered', $archive ? 'Sent' : 'Submitted', 'Filed by', 'Status'];
    web_table($headers, array_map(function ($request, $index) use ($archive) {
        return [
            function () use ($request, $index) {
                echo '<button class="btn sm" type="button" data-coe-details="coe-details-' . $index
                    . '" aria-haspopup="dialog">' . h($request['displayName']) . '</button>';
            },
            $request['purpose'],
            $request['period'],
            $archive ? ($request['sentAt'] ? (new DateTimeImmutable($request['sentAt']))->format('M j, Y') : '—') : $request['submitted'],
            function () use ($request) { echo request_actor_cell($request['filedBy'] ?? 'Not recorded'); },
            function () use ($request) { status_badge($request['archived'] ? 'sent' : ($request['verifiedAt'] ? 'verified' : 'unverified')); },
        ];
    }, $rows, array_keys($rows)));
    if ($selectedId === 0) pagination($pageRows, 'coe-requests', $archive ? ['archive' => 1] + ($search !== '' ? ['q' => $search] : []) : [], 'requests');
    echo '</section>';
    ?>
    <?php foreach ($rows as $index => $request): ?>
        <?php
        $failedEdit = (int) ($editError['values']['requestId'] ?? 0) === (int) $request['id'];
        $failedSend = (int) ($sendError['values']['requestId'] ?? 0) === (int) $request['id'];
        $failedScanSend = $failedSend && !empty($sendError['values']['draftRevision']);
        $failedManualSend = $failedSend && !$failedScanSend;
        $hasSoftCopy = !empty($request['coeDocumentId']);
        $uploadOpen = $failedManualSend || ($hasSoftCopy && $failedScanSend);
        $sendLabel = $hasSoftCopy ? 'Replace soft copy' : 'Send soft copy';
        ?>
        <dialog class="modal sign-out-dialog wide" id="coe-details-<?= $index ?>" aria-labelledby="coe-details-title-<?= $index ?>"<?= $failedEdit || $failedSend || $selectedId === (int) $request['id'] ? ' data-reopen-coe' : '' ?>>
            <div class="modal-head"><h2 id="coe-details-title-<?= $index ?>">Certificate of Employment request</h2></div>
            <div class="modal-body coe-request-details">
                <p class="coe-request-person"><strong><?= h($request['displayName']) ?></strong> <?php status_badge($request['archived'] ? 'sent' : ($request['verifiedAt'] ? 'verified' : 'unverified')); ?></p>
                <div class="coe-request-facts">
                    <?php employee_request_details($request, false); ?>
                    <span><strong>Period covered</strong><span><?= h($request['period']) ?></span></span>
                    <span><strong>Submitted</strong><span><?= h($request['submitted']) ?></span></span>
                    <span><strong>Filed by</strong><span><?= h($request['filedBy'] ?? 'Not recorded') ?></span></span>
                    <span><strong>Verified by</strong><span><?= $request['verifiedAt']
                        ? h(trim($request['verifiedBy'] . ' · ' . (new DateTimeImmutable($request['verifiedAt']))->format('M j, Y'), ' ·'))
                        : ($request['archived'] ? 'Sent before verification was required' : 'Not yet. A focal person (SG ' . COE_FOCAL_MIN_GRADE . ' and above) checks the details first.') ?></span></span>
                </div>
                <?php if (!$request['archived'] && !$request['verifiedAt'] && $canVerify && (int) $request['empId'] !== $selfId): // a focal person working in the HR workspace ?>
                    <form method="post" class="coe-verify-inline">
                        <?php hidden_inputs(['_action' => 'coe.verify', '_token' => $_SESSION['web_csrf'] ?? ''] + coe_verify_values($request, true)); ?>
                        <span class="muted">You’re a focal person. Check the details<?= $viewOnly !== '' ? '' : ' (use Edit request to fix them)' ?>, then verify.</span>
                        <button class="btn primary sm" type="submit">Verify details</button>
                    </form>
                <?php endif; ?>
                <?php if (!empty($request['coeDocumentId'])): ?><span class="muted">Signed copy saved; the employee can open it.</span><?php endif; ?>
                <?php if (!$request['archived']) signed_copy_reopened_note((int) $request['id']); ?>
                <?php if ($request['archived'] && can_reopen_signed_copy($state['user'])) signed_copy_reopen_form((int) $request['id'], true); ?>
                <?php if ($viewOnly === ''): ?>
                <div class="coe-upload-panel" id="coe-send-<?= $index ?>"<?= $uploadOpen ? '' : ' hidden' ?>>
                    <?php if ($failedManualSend): ?><p class="field-error" role="alert"><?= h($sendError['message']) ?></p><?php endif; ?>
                    <?php post_form('coe.send', ['requestId' => $request['id'], '_shared_form' => 'coe.send'], false, 'multipart/form-data'); ?>
                    <label class="coe-pdf-picker">
                        <input type="file" name="certificatePdf" accept="application/pdf,.pdf"
                            aria-label="Finished certificate PDF" aria-describedby="coe-upload-hint-<?= $index ?>" required>
                        <span class="coe-pdf-picker-icon" aria-hidden="true"><?= icon('file', 22) ?></span>
                        <span class="coe-pdf-picker-copy">
                            <strong>Finished certificate PDF</strong>
                            <span class="muted" data-coe-filename aria-live="polite">No file selected</span>
                        </span>
                        <span class="btn sm coe-pdf-picker-action" aria-hidden="true">Choose PDF</span>
                    </label>
                    <small class="hint" id="coe-upload-hint-<?= $index ?>">PDF up to <?= COE_PDF_MAX_MB ?> MB. Sending again replaces the previous copy.</small>
                    <?php end_form('Send PDF'); ?>
                </div>
                <?php if ($request['verifiedAt'] || $hasSoftCopy): // nothing is sent until a focal person verifies it ?>
                <section class="coe-upload-panel coe-scan-panel" id="coe-scan-<?= $index ?>"
                    data-coe-scan data-request-id="<?= (int) $request['id'] ?>"
                    <?= $hasSoftCopy ? 'data-coe-replacement' : '' ?><?= $hasSoftCopy && !$uploadOpen ? ' hidden' : '' ?>>
                    <?php if ($failedScanSend): ?><p class="field-error" role="alert"><?= h($sendError['message']) ?></p><?php endif; ?>
                    <button class="btn" type="button" data-coe-pair>Scan with phone</button>
                    <p class="hint" data-coe-pair-status role="status" hidden></p>
                    <?php coe_scan_code_box(); ?>
                    <p data-coe-attachment-status role="status" hidden></p>
                    <form method="post" class="coe-scan-actions" data-coe-release hidden>
                        <?php hidden_inputs(['_action' => 'coe.send', '_token' => $_SESSION['web_csrf'] ?? '', '_shared_form' => 'coe.send',
                            'requestId' => $request['id'], 'draftRevision' => '']); ?>
                        <a class="btn" target="_blank" rel="noopener noreferrer" data-coe-scan-preview>Preview attached PDF</a>
                        <button class="btn primary" type="submit">Send to employee</button>
                    </form>
                </section>
                <?php else: // the button stays, but clicking it (or Send soft copy) only shows why it can't be used yet ?>
                <section class="coe-upload-panel coe-scan-panel">
                    <details class="employee-status-blocked" id="coe-blocked-<?= $index ?>">
                        <summary class="btn" aria-disabled="true">Scan with phone</summary>
                        <p class="employee-status-warning" role="alert"><?= icon('info', 15) ?><span><?= h(coe_unverified_reason((int) $request['empId'])) ?></span></p>
                    </details>
                </section>
                <?php endif; ?>
                <?php endif; ?>
                <?php if (!$request['archived'] && $viewOnly === ''): ?>
                <?php $values = coe_verify_values($request); unset($values['requestId']); ?>
                <details class="form-disclosure" data-coe-edit<?= $failedEdit ? ' open' : '' ?><?= $failedManualSend ? ' hidden' : '' ?>>
                    <summary class="btn">Edit request</summary>
                    <form method="post" class="web-fields coe-edit-form">
                        <?php hidden_inputs(['_action' => 'coe.update', '_token' => $_SESSION['web_csrf'] ?? '', 'requestId' => $request['id'], '_shared_form' => 'coe.update']); ?>
                        <?php if ($failedEdit): ?><p class="field-error" role="alert"><?= h($editError['message']) ?></p><?php endif; ?>
                        <div class="form-grid coe-request full">
                            <?php coe_request_fields(($failedEdit ? $editError['values'] : []) + $values); ?>
                        </div>
                        <button class="btn primary" type="submit" data-coe-save<?= $failedEdit ? '' : ' hidden' ?>>Save corrections</button>
                    </form>
                </details>
                <?php endif; ?>
            </div>
            <form class="modal-foot" method="dialog">
                <button class="btn" data-coe-close autofocus>Close</button>
                <a class="btn primary" href="<?= h(page_url('coe-certificate', ['id' => $request['id']])) ?>">Preview certificate</a>
                <?php if ($viewOnly === ''): ?>
                <?php if (!$request['verifiedAt'] && !$hasSoftCopy): ?>
                <button class="btn coe-send-blocked" type="button" aria-disabled="true" data-coe-blocked="coe-blocked-<?= $index ?>"><?= h($sendLabel) ?></button>
                <?php else: ?>
                <button class="btn" type="button" data-coe-send="coe-send-<?= $index ?>" data-send-label="<?= h($sendLabel) ?>"
                    aria-controls="coe-send-<?= $index ?><?= $hasSoftCopy ? ' coe-scan-' . $index : '' ?>"
                    aria-expanded="<?= $uploadOpen ? 'true' : 'false' ?>"><?= h($uploadOpen ? 'Back to request' : $sendLabel) ?></button>
                <?php endif; ?>
                <?php elseif ($hasSoftCopy): ?>
                <a class="btn" href="<?= h(page_url('document', ['id' => $request['coeDocumentId']])) ?>" target="_blank" rel="noopener">View signed COE</a>
                <?php endif; ?>
            </form>
        </dialog>
    <?php endforeach; ?>
    </div>
<?php if (!$fragment): ?>
</div>
<script>
    document.querySelector('[data-reopen-coe]')?.showModal();
    const coeDashboard = document.getElementById('coe-requests-dashboard');
    coeDashboard.querySelectorAll('details[data-coe-edit] form').forEach((form) => {
        const save = form.querySelector('[data-coe-save]');
        const updateSaveVisibility = () => {
            const changed = Array.from(form.elements).some((control) => {
                if (!control.name || control.disabled || control.type === 'hidden') return false;
                if (control.type === 'checkbox' || control.type === 'radio') return control.checked !== control.defaultChecked;
                if (control.tagName === 'SELECT') {
                    return Array.from(control.options).some((option) => option.selected !== option.defaultSelected);
                }
                return control.value !== control.defaultValue;
            });
            save.hidden = !changed;
        };
        form.addEventListener('input', updateSaveVisibility);
        form.addEventListener('change', updateSaveVisibility);
    });
    coeDashboard.addEventListener('change', (event) => {
        const input = event.target.closest('input[name="certificatePdf"]');
        if (input) input.closest('.coe-pdf-picker').querySelector('[data-coe-filename]').textContent = input.files[0]?.name ?? 'No file selected';
    });
    function showCoeUpload(send, opening) {
        const upload = document.getElementById(send.dataset.coeSend);
        const dialog = send.closest('dialog');
        const edit = dialog.querySelector('[data-coe-edit]');
        const scan = dialog.querySelector('[data-coe-replacement]');
        upload.hidden = !opening;
        if (edit) edit.hidden = opening;
        if (scan) scan.hidden = !opening;
        send.setAttribute('aria-expanded', String(opening));
        send.textContent = opening ? 'Back to request' : send.dataset.sendLabel;
        if (opening) upload.querySelector('input[type="file"]').focus();
        else send.focus();
    }

    function exitCoeReplacement(event) {
        const dialog = event.target.closest('dialog');
        if (!dialog?.querySelector('[data-coe-replacement]')) return;
        const send = dialog.querySelector('[data-coe-send][aria-expanded="true"]');
        if (!send) return;
        event.preventDefault();
        showCoeUpload(send, false);
    }

    coeDashboard.addEventListener('cancel', exitCoeReplacement, true);
    coeDashboard.addEventListener('click', (event) => {
        if (event.target.closest('[data-coe-close]')) {
            exitCoeReplacement(event);
            return;
        }
        const blocked = event.target.closest('[data-coe-blocked]');
        if (blocked) {
            const reason = document.getElementById(blocked.dataset.coeBlocked);
            reason.open = true;
            reason.scrollIntoView({ block: 'nearest' });
            return;
        }
        const send = event.target.closest('[data-coe-send]');
        if (send) {
            showCoeUpload(send, send.getAttribute('aria-expanded') !== 'true');
            return;
        }
        const trigger = event.target.closest('tbody tr')?.querySelector('[data-coe-details]');
        if (!trigger) return;
        const dialog = document.getElementById(trigger.dataset.coeDetails);
        dialog.showModal();
        dialog.addEventListener('close', () => trigger.focus(), { once: true });
    });
</script>
<script src="<?= h(versioned_asset('assets/js/coe-archive-search.js')) ?>" defer></script>
<script src="<?= h(versioned_asset('assets/js/coe-scan.js')) ?>" defer></script>
<?php endif; ?>
