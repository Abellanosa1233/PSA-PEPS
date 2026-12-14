<?php
/* Request leave, following the team's design. Plain PHP: "Check days & balance" recalculates on the
   server (the typed values are kept in the session), and "Submit request" sends it to HR. */
$me = (int) $state['user']['employeeId'];
$today = $state['today'];
$draft = $_SESSION['leave_draft'] ?? [];
$showPreview = !empty($_SESSION['leave_previewed']);
unset($_SESSION['leave_previewed']);
$nextWorkday = new DateTimeImmutable($today);
while ((int) $nextWorkday->format('N') >= 6 || dtr_day_off($nextWorkday->format('Y-m-d')) !== null) $nextWorkday = $nextWorkday->modify('+1 day');
$type = in_array($draft['type'] ?? '', LEAVE_TYPES, true) ? $draft['type'] : 'Annual leave';
$validDate = function ($v) { return is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && checkdate((int) substr($v, 5, 2), (int) substr($v, 8, 2), (int) substr($v, 0, 4)); };
$start = $validDate($draft['start'] ?? null) ? $draft['start'] : $nextWorkday->format('Y-m-d');
$end = $validDate($draft['end'] ?? null) ? $draft['end'] : $start;
$dayLength = in_array($draft['dayLength'] ?? '', ['full', 'am', 'pm'], true) ? $draft['dayLength'] : 'full';
$reason = (string) ($draft['reason'] ?? '');
$detail = isset(LEAVE_DETAILS[$draft['detail'] ?? '']) ? $draft['detail'] : '';

// Working days for the chosen dates
$daysNote = '';
$requested = 0.0;
if ($end < $start) {
    $daysNote = 'The end date is before the start date.';
} else {
    try { $requested = leave_request_days($start, $end, $dayLength); }
    catch (ApiError $e) { $daysNote = $e->getMessage(); }
}

// Balance for the chosen leave type: approved leave is deducted, pending is not.
$year = substr($start, 0, 4);
$allowance = (float) ($state['settings']['allowances'][$type] ?? 0);
$approved = $pending = 0.0;
foreach ($state['leaves'] as $l) {
    if ($l['empId'] !== $me || $l['type'] !== $type || strpos($l['start'], $year) !== 0) continue;
    if ($l['status'] === 'approved') $approved += $l['days'];
    if ($l['status'] === 'pending') $pending += $l['days'];
}
$available = max(0, $allowance - $approved);
$after = $available - $requested;
$num = function ($n) { return $n == floor($n) ? (string) (int) $n : rtrim(rtrim(number_format($n, 1), '0'), '.'); };
?>
<div class="page-head request-leave-page-head">
    <div class="request-leave-heading">
        <a class="btn request-back" href="<?= h(page_url('my-time-off')) ?>" title="Back to My time off" aria-label="Back to My time off"><?= icon('arrowLeft', 18) ?></a>
        <div><h1>Request leave</h1><p>Take time for what matters. Send your request to HR.</p></div>
    </div>
</div>
<div class="grid cols-main request-leave">
    <section class="card">
        <div class="card-head"><div><h3>Leave details</h3><p>Fields marked * are required.</p></div></div>
        <div class="card-body">
            <?php post_form('leave.create', ['empId' => $me], false, 'multipart/form-data'); ?>
            <div class="request-leave-form-grid">
                <?php choice('type', 'Leave type *', options(LEAVE_TYPES), $type); ?>
                <?php choice('dayLength', 'Day length *', ['full' => 'Full day', 'am' => 'Half day — morning', 'pm' => 'Half day — afternoon'], $dayLength); ?>
                <?php field('start', 'Start date *', $start, 'date'); ?>
                <?php field('end', 'End date *', $end, 'date'); ?>
            </div>
            <div class="request-days<?= $daysNote !== '' ? ' warn' : '' ?>" role="status">
                <?php if ($daysNote !== ''): ?>
                    <strong><?= h($daysNote) ?></strong>
                <?php else: ?>
                    <strong><?= h($requested == 0.5 ? '½ working day' : $num($requested) . ' working day' . ($requested == 1 ? '' : 's')) ?></strong>
                <?php endif; ?>
                <span>Weekends, holidays and no-work days are excluded.</span>
            </div>
            <div class="field">
                <label for="leave-reason">Reason *</label>
                <textarea class="input" id="leave-reason" name="reason" rows="4" maxlength="255" required><?= h($reason) ?></textarea>
            </div>
            <?php leave_detail_fields($detail, (string) ($draft['detailText'] ?? '')); ?>
            <div class="field">
                <label for="leave-attachment">Attachment (optional)</label>
                <input class="input" id="leave-attachment" name="attachment" type="file" accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png">
                <small class="hint">PDF, JPG or PNG up to 5 MB, for example a medical certificate. Choose it right before you submit. Only HR can open it.</small>
            </div>
            <div class="request-foot">
                <button class="btn" type="submit" name="_leave_preview" value="1" formnovalidate>Check days &amp; balance</button>
                <span class="spacer"></span>
                <a class="btn" href="<?= h(page_url('request-leave', ['clear' => 1])) ?>">Cancel</a>
                <button class="btn primary" type="submit">Submit request</button>
            </div>
            </form>
        </div>
    </section>
    <div class="request-side">
        <section class="card">
            <div class="card-head"><h3>Your <?= h(strtolower($type)) ?></h3></div>
            <div class="card-body">
                <div class="self-leave-value"><span class="kpi-value"><?= h($num($available)) ?></span><span class="muted">day<?= $available == 1 ? '' : 's' ?> available</span></div>
                <dl class="self-today-facts">
                    <dt>Requested</dt><dd><?= h(days_label($requested)) ?></dd>
                    <dt>Balance after approval</dt><dd><?= h(days_label(max(0, $after))) ?></dd>
                    <dt>Other pending requests</dt><dd><?= h(days_label($pending)) ?></dd>
                </dl>
                <?php if ($after - $pending < 0): ?>
                    <p class="request-warn">Not enough <?= h(strtolower($type)) ?> left for this request once your pending requests are counted.</p>
                <?php endif; ?>
                <p class="request-note"><strong>Pending days are not yet deducted.</strong> Your balance updates when a request is approved.</p>
            </div>
        </section>
        <section class="card">
            <div class="card-body">
                <p class="muted">Sent for approval to</p>
                <h3 class="request-to">HR administrators</h3>
                <p class="muted"><?= h($state['settings']['company'] ?? '') ?></p>
                <p class="request-next"><strong>What happens next?</strong><br>You’ll be notified when HR reviews your request. Track its status in My time off. Your team only sees that you’re out once it’s approved.</p>
            </div>
        </section>
        <section class="card request-tip">
            <div class="card-body">
                <strong>A little planning helps</strong>
                <p class="muted">Request annual leave at least 5 working days ahead and arrange a handover with your team.</p>
                <a class="link-btn" href="<?= h(page_url('help')) ?>">View leave policy <?= icon('arrowRight', 14) ?></a>
            </div>
        </section>
    </div>
</div>
<script src="<?= h(versioned_asset('assets/js/leave-request-dialog.js')) ?>" defer></script>
<?php if ($showPreview): ?>
    <?php
    $startLabel = (new DateTimeImmutable($start))->format('M j, Y');
    $endLabel = (new DateTimeImmutable($end))->format('M j, Y');
    $dateRange = $start === $end ? $startLabel : $startLabel . ' – ' . $endLabel;
    $dayLengthLabels = ['full' => 'Full day', 'am' => 'Half day — morning', 'pm' => 'Half day — afternoon'];
    ?>
    <dialog class="modal sign-out-dialog" id="leave-preview-dialog" aria-labelledby="leave-preview-title" aria-describedby="leave-preview-description">
        <div class="modal-head">
            <div>
                <h2 id="leave-preview-title">Days &amp; balance</h2>
                <p id="leave-preview-description">Review your leave request before submitting it.</p>
            </div>
        </div>
        <div class="modal-body">
            <?php if ($daysNote !== ''): ?>
                <p class="request-warn" role="alert"><?= h($daysNote) ?> Please correct the dates to see an accurate balance.</p>
            <?php endif; ?>
            <dl class="request-preview-facts">
                <dt>Leave type</dt><dd><?= h($type) ?></dd>
                <dt>Dates</dt><dd><?= h($dateRange) ?></dd>
                <dt>Day length</dt><dd><?= h($dayLengthLabels[$dayLength]) ?></dd>
                <dt>Working days requested</dt><dd><?= $daysNote !== '' ? 'Not calculated' : h(days_label($requested)) ?></dd>
                <dt>Year allowance</dt><dd><?= h(days_label($allowance)) ?></dd>
                <dt>Already approved</dt><dd><?= h(days_label($approved)) ?></dd>
                <dt>Available before request</dt><dd><?= h(days_label($available)) ?></dd>
                <dt>Other pending requests</dt><dd><?= h(days_label($pending)) ?></dd>
                <dt>Balance after approval</dt><dd><?= $daysNote !== '' ? 'Not calculated' : h(days_label(max(0, $after))) ?></dd>
            </dl>
            <p class="request-note"><strong>Pending requests are not deducted</strong> until approved. Weekends, holidays and no-work days are excluded from working-day totals.</p>
            <?php if ($daysNote === '' && $after - $pending < 0): ?>
                <p class="request-warn" role="status">Your available balance may not cover this request and your other pending requests.</p>
            <?php endif; ?>
        </div>
        <form class="modal-foot" method="dialog"><button class="btn" autofocus>Close</button></form>
    </dialog>
    <script>
        const leavePreviewDialog = document.getElementById('leave-preview-dialog');
        if (leavePreviewDialog && !leavePreviewDialog.open) leavePreviewDialog.showModal();
    </script>
<?php endif; ?>
