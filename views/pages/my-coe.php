<?php
/* Certificate of Employment (employee): request a COE and follow your requests. Uses the same
   form (coe_request_fields) and action (coe.request) as the button on My time off, so HR sees
   them in COE requests as before. */
$me = (int) $user['employeeId'];
$employee = array_column($state['employees'], null, 'id')[$me] ?? null;
$documents = array_column($state['documents'] ?? [], null, 'id');
$mine = array_values(array_filter($state['employeeRequests'], function ($r) use ($me) { return $r['empId'] === $me && $r['type'] === 'coe'; }));
$canVerify = is_coe_focal($user);
$coeTab = (string) ($_GET['tab'] ?? 'mine');
if (!$canVerify || !in_array($coeTab, ['mine', 'verify'], true)) $coeTab = 'mine';
?>
<div class="page-head">
    <div><h1>Certificate of Employment</h1><p>Request a COE. A focal person checks the details, HR prints it for signature, and you send the signed copy here.</p></div>
    <?php if ($employee): ?>
    <div class="actions">
        <details class="form-disclosure coe-request" data-form-dialog="form"><summary class="btn primary">Request Certificate of Employment</summary>
            <?php
            post_form('coe.request', ['empId' => $me]);
            coe_request_person($employee);
            coe_request_fields(['position' => $employee['title'] === 'Employee' ? '' : $employee['title']]);
            end_form('Submit request');
            ?>
        </details>
    </div>
    <?php endif; ?>
</div>
<?php if ($employee && !$employee['phone']): ?>
    <p class="card web-message">Add your phone number in <a href="<?= h(page_url('my-profile')) ?>">My profile</a> first. It’s printed on the certificate.</p>
<?php endif; ?>
<div class="settings-layout employee-coe-sections" data-settings-root data-scan-dashboard>
    <?php if ($canVerify): ?>
        <nav class="settings-tabs" role="tablist" aria-label="COE request sections">
            <button class="settings-tab" id="settings-tab-mine" type="button" role="tab" aria-selected="<?= $coeTab === 'mine' ? 'true' : 'false' ?>" aria-controls="settings-panel-mine" tabindex="<?= $coeTab === 'mine' ? '0' : '-1' ?>" data-settings-tab>My COE requests</button>
            <button class="settings-tab" id="settings-tab-verify" type="button" role="tab" aria-selected="<?= $coeTab === 'verify' ? 'true' : 'false' ?>" aria-controls="settings-panel-verify" tabindex="<?= $coeTab === 'verify' ? '0' : '-1' ?>" data-settings-tab>Requests to verify</button>
        </nav>
    <?php endif; ?>
    <div class="settings-tab-panels">
        <section id="settings-panel-mine"<?= $canVerify ? ' class="settings-tab-panel" role="tabpanel" aria-labelledby="settings-tab-mine" data-settings-panel' . ($coeTab !== 'mine' ? ' hidden' : '') : ' class="employee-coe-panel"' ?>>
<?php
// Each request opens its details (clicking the row, or View): what was asked for, as it goes on the certificate.
$dialogs = '';
card('My COE requests');
web_table(['Project', 'Area of assignment', 'Period covered', 'Filed by', 'Status', 'Actions'], array_map(function ($request) use ($me, $documents, &$dialogs) {
    $document = $documents[$request['coeDocumentId'] ?? 0] ?? null;
    $hasCopy = ($document['empId'] ?? null) === $me;
    $canSend = !$hasCopy && empty($request['coeDocumentId']) && $request['verifiedAt']; // the requester sends the signed copy (signed_copy_refusal)
    $details = json_decode((string) $request['details'], true) ?: [];
    $activity = coe_activity_name($details);
    $date = function (?string $d): string { return $d ? date('M j, Y', strtotime($d)) : '—'; };
    $id = 'coe-request-' . (int) $request['id'];
    $fact = function (string $label, string $html, bool $wide = false): string { return '<div' . ($wide ? ' class="wide"' : '') . '><dt>' . h($label) . '</dt><dd>' . $html . '</dd></div>'; };
    $activityStart = (string) ($details['trainingStart'] ?? $details['training'] ?? '');
    $activityEnd = (string) ($details['trainingEnd'] ?? $activityStart);
    $facts = $fact('Name on the certificate', h((string) ($details['name'] ?? '—')))
        . $fact('Contact number', h((string) ($details['contact'] ?? '—')))
        . $fact('Position', h((string) ($details['position'] ?? '—')))
        . $fact('Status', $hasCopy ? '<span class="badge ok">Signed copy saved</span>'
            : ($request['verifiedAt'] ? '<span class="badge ok">Verified · HR prints it for signature</span>' : '<span class="badge warn">Submitted · waiting for a focal person to check it</span>'))
        . ($request['verifiedAt'] ? $fact('Verified by', h(trim($request['verifiedBy'] . ' · ' . $date($request['verifiedAt']), ' ·'))) : '')
        . $fact('Name of project', h($request['purpose']))
        . $fact('Area of assignment', h($request['destination']))
        . $fact('Period covered', h(self_date_range($request['start'], $request['end'] ?: $request['start'])))
        . $fact('Requested on', h($date($request['createdAt'] ?? null)))
        . $fact('Filed by', h($request['filedBy'] ?? 'Not recorded'))
        . $fact('Other activity', $activity !== '' && $activityStart !== '' ? h($activity . ' · ' . self_date_range($activityStart, $activityEnd)) : 'None', true);
    ob_start();
    if ($canSend) {
        signed_copy_reopened_note((int) $request['id']);
        echo '<div class="coe-upload-panel"><p style="margin-bottom:10px">Once your certificate is printed and signed, send the signed copy here. It’s kept in your records and emailed to you.</p>';
        signed_copy_forms('coe.send', ['requestId' => (int) $request['id']], (int) $request['id'], 'certificatePdf', 'application/pdf,.pdf', 'Signed certificate (PDF)', 'PDF up to ' . COE_PDF_MAX_MB . ' MB. For a paper copy, use Scan with phone.');
        echo '</div>';
    }
    $send = ob_get_clean();
    $dialogs .= '<dialog class="modal sign-out-dialog wide leave-review-dialog" id="' . h($id) . '" aria-labelledby="' . h($id) . '-title">'
        . '<div class="modal-head"><div><h2 id="' . h($id) . '-title">Certificate of Employment request</h2><p>' . h($request['purpose']) . '</p></div>'
        . '<form method="dialog"><button class="icon-btn" type="submit" aria-label="Close">' . icon('x', 16) . '</button></form></div>'
        . '<div class="modal-body"><dl class="leave-review-facts">' . $facts . '</dl>' . $send
        . (!$hasCopy ? '<p class="muted">Something wrong? Cancel the request and send a new one, or tell HR through Contact HR.</p>' : '') . '</div>'
        . '<div class="modal-foot">' . ($hasCopy ? '<a class="btn primary" href="' . h(page_url('document', ['id' => $document['id']])) . '" target="_blank" rel="noopener">View signed PDF</a>' : '')
        . '<form method="dialog"><button class="btn" type="submit"' . ($hasCopy ? '' : ' autofocus') . '>Close</button></form></div></dialog>';
    return [
        $request['purpose'],
        $request['destination'],
        self_date_range($request['start'], $request['end'] ?: $request['start']),
        function () use ($request) { echo request_actor_cell($request['filedBy'] ?? 'Not recorded'); },
        function () use ($hasCopy, $request) {
            status_badge($hasCopy ? 'sent' : ($request['verifiedAt'] ? 'verified' : 'unverified'));
        },
        function () use ($request, $me, $document, $hasCopy, $canSend, $id) {
            echo '<button type="button" class="btn sm' . ($canSend ? ' primary' : '') . '" data-coe-view="' . h($id) . '" aria-haspopup="dialog">' . ($canSend ? 'Send signed copy' : 'View') . '</button>';
            if ($hasCopy) {
                echo '<a class="btn sm" href="' . h(page_url('document', ['id' => $document['id']])) . '" target="_blank" rel="noopener">View signed PDF</a>';
            } elseif (empty($request['coeDocumentId'])) {
                confirm_action('employee.request.cancel', 'Cancel', 'Cancel this request?', ['id' => $request['id'], 'empId' => $me]);
            }
        },
    ];
}, $mine));
echo '</section>';
?>
        </section>

<?php // Focal persons (salary grade 11 and above, set by HR on Employment & access): other people's requests to check. ?>
<?php if ($canVerify): ?>
        <section class="settings-tab-panel" id="settings-panel-verify" role="tabpanel" aria-labelledby="settings-tab-verify" data-settings-panel<?= $coeTab !== 'verify' ? ' hidden' : '' ?>>
<?php
    $toVerify = coe_requests_to_verify($user);
    $verifyError = ($formError['shared']['action'] ?? '') === 'coe.verify' ? $formError['shared'] : [];
    card('Requests to verify', 'coe-verify-card');
    echo '<p class="supervisor-section-note">You’re a COE focal person (salary grade ' . (int) coe_focal_grade($user) . '). Check each request against the employee’s records, correct anything wrong, then verify it. HR sends the certificate only after that.</p>';
    web_table(['Employee', 'Project', 'Period covered', 'Requested', 'Actions'], array_map(function ($request) use ($verifyError) {
        $details = json_decode((string) $request['details'], true) ?: [];
        $failed = (int) ($verifyError['values']['requestId'] ?? 0) === (int) $request['id'];
        $values = [
            'position' => $details['position'] ?? '',
            'project' => $request['purpose'],
            'area' => $request['destination'],
            'activity' => coe_activity_name($details),
            'trainingStart' => $details['trainingStart'] ?? $details['training'] ?? '',
            'trainingEnd' => $details['trainingEnd'] ?? $details['training'] ?? '',
            'start' => $request['start'],
            'end' => $request['end'] ?? $request['start'],
        ];
        return [
            function () use ($request, $details) {
                echo '<strong>' . h($request['firstName'] . ' ' . $request['lastName']) . '</strong><span class="sub">' . h($request['title'] . ' · ' . $request['type']) . '</span>';
            },
            $request['purpose'],
            self_date_range($request['start'], $request['end'] ?: $request['start']),
            date('M j, Y', strtotime($request['createdAt'])),
            function () use ($request, $details, $values, $failed, $verifyError) {
                echo '<details class="form-disclosure" data-form-dialog="form"><summary class="btn sm primary">Check and verify</summary>';
                post_form('coe.verify', ['requestId' => $request['id'], '_shared_form' => 'coe.verify']);
                echo '<div class="field"><span>Name</span><strong>' . h((string) ($details['name'] ?? ($request['firstName'] . ' ' . $request['lastName']))) . '</strong></div>';
                echo '<div class="field"><span>Employment</span><strong>' . h($request['title'] . ' · ' . $request['type']) . '</strong></div>';
                echo '<p class="hint full">Check every detail with the employee’s records and fix anything wrong before you verify.</p>';
                coe_request_fields(($failed ? $verifyError['values'] : []) + $values);
                end_form('Verify details');
                echo '</details>';
            },
        ];
    }, $toVerify));
    echo '</section>';
?>
        </section>
<?php endif; ?>
    </div>
    <?= $dialogs ?>
</div>
<?php if ($canVerify): ?>
<script src="<?= h(versioned_asset('assets/js/settings-tabs.js')) ?>" defer></script>
<?php endif; ?>
<script>
    // Clicking a request's row (not its buttons) opens its details.
    document.querySelectorAll('[data-coe-view]').forEach(function (button) {
        var dialog = document.getElementById(button.dataset.coeView);
        var row = button.closest('tr');
        if (!dialog) return;
        var open = function () { dialog.showModal(); };
        button.addEventListener('click', open);
        if (row) {
            row.classList.add('is-clickable');
            row.addEventListener('click', function (event) { if (!event.target.closest('a, button, input, select, textarea, form, summary, dialog')) open(); });
        }
        dialog.addEventListener('click', function (event) { if (event.target === dialog) dialog.close(); });
    });
</script>
<script src="<?= h(versioned_asset('assets/js/coe-scan.js')) ?>" defer></script>
