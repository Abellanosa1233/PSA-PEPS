<?php
/* Request leave, laid out as the office's Application for Leave (CS Form No. 6, Revised 2020): the employee fills in
   parts 1 to 6, HR part 7 (views/pages/leave-form.php prints it). 6.C counts itself when the dates change (route leave-days-live). "Check days & balance" recalculates on the
   server (the typed values are kept in the session), and "Submit request" sends it to HR. */
$me = (int) $state['user']['employeeId'];
$today = $state['today'];
$draft = $_SESSION['leave_draft'] ?? [];
$showPreview = !empty($_SESSION['leave_previewed']);
unset($_SESSION['leave_previewed']);
$nextWorkday = new DateTimeImmutable($today);
while ((int) $nextWorkday->format('N') >= 6 || dtr_day_off($nextWorkday->format('Y-m-d')) !== null) $nextWorkday = $nextWorkday->modify('+1 day');
$type = in_array($draft['type'] ?? '', LEAVE_TYPES, true) ? $draft['type'] : 'Vacation leave';
$validDate = function ($v) { return is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && checkdate((int) substr($v, 5, 2), (int) substr($v, 8, 2), (int) substr($v, 0, 4)); };
$start = $validDate($draft['start'] ?? null) ? $draft['start'] : $nextWorkday->format('Y-m-d');
$end = $validDate($draft['end'] ?? null) ? $draft['end'] : $start;
$dayLength = in_array($draft['dayLength'] ?? '', ['full', 'am', 'pm'], true) ? $draft['dayLength'] : 'full';
$reason = (string) ($draft['reason'] ?? '');
$detail = isset(LEAVE_DETAILS[$draft['detail'] ?? '']) ? $draft['detail'] : '';
$commutation = (string) ($draft['commutation'] ?? '');
$meRecord = array_column($state['employees'], null, 'id')[$me] ?? [];
$middleName = trim((string) (pds_stored($me)['data']['middleName'] ?? ''));

// Working days for the chosen dates
[$requested, $daysNote] = leave_request_count($start, $end, $dayLength);

// Every type's balance (leave_balance_for: the year's allowance, vacation/sick leave credits earned to date, or COC),
// so the card beside the form follows the leave type picked. Approved leave is deducted, pending is not. CTO is shown in
// days of 8 COC hours, like the request.
$year = substr($start, 0, 4);
$balances = leave_request_balances($state['settings'], $state['leaves'], $me, $year, $today);
['allowance' => $allowance, 'approved' => $approved, 'pending' => $pending, 'available' => $available] = $balances[$type];
$after = $available - $requested;
$allowanceLabel = ['year' => 'Year allowance', 'earned' => 'Credits earned to date', 'coc' => 'COC (8 hours a day)'][$balances[$type]['kind']];
$num = 'leave_credit_number';
?>
<div class="page-head request-leave-page-head">
    <div class="request-leave-heading">
        <a class="btn request-back" href="<?= h(page_url('my-time-off')) ?>" title="Back to My time off" aria-label="Back to My time off"><?= icon('arrowLeft', 18) ?></a>
        <div><h1>Request leave</h1><p>Take time for what matters. Send your request to HR.</p></div>
    </div>
</div>
<div class="grid cols-main request-leave">
    <section class="card leave-paper-card">
        <div class="card-head"><div><h3>Application for Leave</h3><p>Fill it in as on paper: tick the boxes and type on the lines. HR completes part 7.</p></div></div>
        <div class="card-body">
            <?php post_form('leave.create', ['empId' => $me], false, 'multipart/form-data'); ?>
            <?php
            $tick = function (string $name, string $value, string $label, bool $on, string $note = '', bool $disabled = false): void {
                echo '<label class="tick"><input type="radio" name="' . h($name) . '" value="' . h($value) . '"' . ($on ? ' checked' : '') . ($disabled ? ' disabled' : '') . ($name === 'type' ? ' required' : '') . '><span>' . h($label) . ($note !== '' ? ' <small>(' . h($note) . ')</small>' : '') . '</span></label>';
            };
            // The line after a 6.B choice: what was typed goes in detailText for the choice that is ticked (script below).
            $line = function (string $key, string $label) use ($detail, $draft): void {
                echo '<input class="fill" type="text" maxlength="100" aria-label="' . h($label) . '" data-detail-text="' . h($key) . '" value="' . h($detail === $key ? (string) ($draft['detailText'] ?? '') : '') . '">';
            };
            $upper = function (string $s): string { return mb_strtoupper($s, 'UTF-8'); };
            $applicant = $upper(trim(($meRecord['firstName'] ?? '') . ' ' . ($middleName !== '' ? mb_substr($middleName, 0, 1) . '. ' : '') . ($meRecord['lastName'] ?? '')));
            $position = ($meRecord['title'] ?? '') !== 'Employee' ? (string) ($meRecord['title'] ?? '') : '';
            ?>
            <input type="hidden" name="detailText" value="<?= h((string) ($draft['detailText'] ?? '')) ?>">
            <div class="request-paper" data-fit-paper="always">
            <div class="cs6 request-sheet" data-leave-paper data-cdo="<?= h(LEAVE_CDO) ?>" data-cto="<?= h(LEAVE_CTO) ?>">
                <header class="top">
                    <div class="form-no">Civil Service Form No. 6<br>Revised 2020</div>
                    <div class="agency">
                        <img src="assets/psa-logo.svg" alt="">
                        <div>Republic of the Philippines<strong>PHILIPPINE STATISTICS AUTHORITY</strong><span>PSA Complex, East Avenue, Diliman, Quezon City 1100</span></div>
                    </div>
                    <div class="annex">ANNEX A<div class="stamp">Stamp of Date of Receipt</div></div>
                </header>
                <h1>APPLICATION FOR LEAVE</h1>
                <div class="box">
                    <div class="row r1">
                        <div>1. OFFICE/DEPARTMENT<span class="fill plain">PSA MISAMIS ORIENTAL</span></div>
                        <div class="names"><span>2. NAME:</span>
                            <div><small>(Last)</small><span class="fill plain"><?= h($upper($meRecord['lastName'] ?? '')) ?></span></div>
                            <div><small>(First)</small><span class="fill plain"><?= h($upper($meRecord['firstName'] ?? '')) ?></span></div>
                            <div><small>(Middle)</small><span class="fill plain"><?= h($upper($middleName)) ?></span></div>
                        </div>
                    </div>
                    <div class="row r2" style="border-bottom:0">
                        <div>3. DATE OF FILING<span class="fill plain"><?= h(date('F j, Y', strtotime($today))) ?></span></div>
                        <div>4. POSITION<span class="fill plain"><?= h($position) ?></span></div>
                        <div>5. SALARY<span class="fill plain"></span></div>
                    </div>
                    <div class="band">6. DETAILS OF APPLICATION</div>
                    <div class="row lines two">
                        <div>
                            <h2>6.A TYPE OF LEAVE TO BE AVAILED OF</h2>
                            <?php foreach (LEAVE_FORM_TYPES as $key => [$label, $law]) $tick('type', $key, $label, $type === $key, $law); ?>
                            <div class="with-line" style="margin-top:6px;align-items:flex-start"><span style="padding-top:2px">Others:</span>
                                <div class="tick-row"><?php foreach (LEAVE_OTHERS as $key => $label) $tick('type', $key, $label, $type === $key); ?></div>
                            </div>
                        </div>
                        <div data-part="detail">
                            <h2>6.B DETAILS OF LEAVE</h2>
                            <input type="radio" name="detail" value="" hidden<?= $detail === '' ? ' checked' : '' ?>>
                            <p class="group">In case of Vacation/Special Privilege Leave:</p>
                            <div class="with-line"><?php $tick('detail', 'within', 'Within the Philippines', $detail === 'within'); $line('within', 'Within the Philippines: place'); ?></div>
                            <div class="with-line"><?php $tick('detail', 'abroad', 'Abroad (Specify)', $detail === 'abroad'); $line('abroad', 'Abroad: country'); ?></div>
                            <p class="group">In case of Sick Leave:</p>
                            <div class="with-line"><?php $tick('detail', 'hospital', 'In Hospital (Specify Illness)', $detail === 'hospital'); $line('hospital', 'In hospital: illness'); ?></div>
                            <div class="with-line"><?php $tick('detail', 'outpatient', 'Out Patient (Specify Illness)', $detail === 'outpatient'); $line('outpatient', 'Out patient: illness'); ?></div>
                            <p class="group">In case of Special Leave Benefits for Women:</p>
                            <div class="with-line"><?php $tick('detail', 'illness', '(Specify Illness)', $detail === 'illness'); $line('illness', 'Special leave benefits for women: illness'); ?></div>
                            <p class="group">In case of Study Leave:</p>
                            <?php $tick('detail', 'masters', 'Completion of Master’s Degree', $detail === 'masters'); $tick('detail', 'bar', 'BAR/Board Examination Review', $detail === 'bar'); ?>
                            <p class="group">Other purpose:</p>
                            <?php $tick('purpose', 'monetization', 'Monetization of Leave Credits', false, '', true); $tick('purpose', 'terminal', 'Terminal Leave', false, '', true); ?>
                            <div data-cdo-only>
                                <p class="group">In case of Compensatory Day Off (CDO), where the day off will be spent:</p>
                                <div class="with-line"><?php $tick('detail', 'inregion', 'Within Region X', $detail === 'inregion'); $line('inregion', 'Within Region X: place'); ?></div>
                                <div class="with-line"><?php $tick('detail', 'outregion', 'Outside Region X', $detail === 'outregion'); $line('outregion', 'Outside Region X: place'); ?></div>
                            </div>
                        </div>
                    </div>
                    <div class="row lines two" style="border-bottom:0">
                        <div data-part="dates">
                            <h2>6.C NUMBER OF WORKING DAYS APPLIED FOR</h2>
                            <div class="with-line"><span class="fill" data-days><?= h($daysNote !== '' ? $daysNote : days_label($requested)) ?></span>
                                <select class="fill" name="dayLength" aria-label="Day length" style="flex:0 0 auto"><?php foreach (['full' => 'Whole day(s)', 'am' => 'Half day – morning', 'pm' => 'Half day – afternoon'] as $v => $l): ?><option value="<?= $v ?>"<?= $dayLength === $v ? ' selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?></select></div>
                            <h2 style="margin-top:6px">INCLUSIVE DATES</h2>
                            <div class="with-line"><input class="fill" type="date" name="start" value="<?= h($start) ?>" required aria-label="First day"><span>to</span><input class="fill" type="date" name="end" value="<?= h($end) ?>" required aria-label="Last day"></div>
                        </div>
                        <div data-part="commutation">
                            <h2>6.D COMMUTATION</h2>
                            <div data-commutation>
                                <input type="radio" name="commutation" value="" hidden<?= !in_array($commutation, ['not', 'requested'], true) ? ' checked' : '' ?>>
                                <?php $tick('commutation', 'not', 'Not Requested', $commutation === 'not'); $tick('commutation', 'requested', 'Requested', $commutation === 'requested'); ?>
                            </div>
                            <div class="sign"><span class="fill center"><?= h($applicant) ?></span><span class="fill plain center under"><?= h($position) ?></span></div>
                            <div style="text-align:center"><small>(Signature of Applicant)</small></div>
                        </div>
                    </div>
                    <div class="band">7. DETAILS OF ACTION ON APPLICATION</div>
                    <p class="hr-note">To be filled in by HR: certification of leave credits (7.A), recommendation (7.B) and approval (7.C / 7.D).</p>
                    <div class="row lines two is-hr">
                        <div><h2>7.A CERTIFICATION OF LEAVE CREDITS</h2>
                            <table class="credits"><tr><td></td><th scope="col">Vacation Leave</th><th scope="col">Sick Leave</th></tr>
                            <?php foreach (['Total Earned', 'Less this application', 'Balance'] as $label): ?><tr><th scope="row"><?= h($label) ?></th><td></td><td></td></tr><?php endforeach; ?></table>
                        </div>
                        <div><h2>7.B RECOMMENDATION</h2><?php $tick('hr', 'for', 'For approval', false, '', true); $tick('hr', 'against', 'For disapproval due to', false, '', true); ?></div>
                    </div>
                    <div class="row two last is-hr">
                        <div><h2>7.C APPROVED FOR:</h2><span>___ days with pay &nbsp; ___ days without pay &nbsp; ___ others (Specify)</span></div>
                        <div><h2>7.D DISAPPROVED DUE TO:</h2></div>
                    </div>
                </div>
            </div>
            </div>
            <div class="field">
                <label for="leave-reason">Reason / purpose *</label>
                <textarea class="input" id="leave-reason" name="reason" rows="3" maxlength="255" required><?= h($reason) ?></textarea>
            </div>
            <div class="field">
                <label for="leave-attachment">Attachment (optional)</label>
                <input class="input" id="leave-attachment" name="attachment" type="file" accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png">
                <small class="hint">PDF, JPG or PNG up to 5 MB, for example a medical certificate. Choose it right before you submit. Only HR can open it.</small>
            </div>
            <div class="leave-missing" role="alert" data-leave-missing hidden><strong>Please complete these before submitting:</strong><ul></ul></div>
            <div class="request-foot">
                <button class="btn" type="submit" name="_leave_preview" value="1" formnovalidate>Check days &amp; balance</button>
                <span class="spacer"></span>
                <a class="btn" href="<?= h(page_url('request-leave', ['clear' => 1])) ?>">Cancel</a>
                <button class="btn primary" type="submit">Submit request</button>
            </div>
            </form>
        </div>
    </section>
    <link rel="stylesheet" href="<?= h(versioned_asset('assets/css/cs-form6.css')) ?>">
    <script src="<?= h(versioned_asset('assets/js/fit-paper.js')) ?>" defer></script>
    <script>
        // The form on screen: 6.B only offers the choices for the ticked leave type, a tick can be taken off again,
        // the line typed on goes with its choice, and the balance card follows the leave type.
        (() => {
            const paper = document.querySelector('[data-leave-paper]');
            const form = paper.closest('form');
            let balances = <?= json_encode($balances, JSON_HEX_TAG | JSON_HEX_AMP) ?>;
            let requested = <?= json_encode($daysNote === '' ? $requested : null) ?>;
            const days = (n) => (n === 0.5 ? '½ day' : (Math.round(n * 1000) / 1000) + ' day' + (n === 1 ? '' : 's'));
            const forType = <?= json_encode(array_map(function ($d) { return $d[1]; }, LEAVE_DETAILS)) ?>;
            const picked = (name) => form.querySelector('input[name="' + name + '"]:checked');
            const update = () => {
                const type = picked('type')?.value || '';
                paper.querySelectorAll('input[name="detail"][value]:not([value=""])').forEach((input) => {
                    input.disabled = !forType[input.value].includes(type);
                    if (input.disabled && input.checked) form.querySelector('input[name="detail"][value=""]').checked = true;
                });
                paper.querySelectorAll('[data-detail-text]').forEach((line) => { line.disabled = !picked('detail') || picked('detail').value !== line.dataset.detailText; });
                paper.querySelector('[data-cdo-only]').hidden = type !== paper.dataset.cdo;
                const commutation = paper.querySelector('[data-commutation]');
                commutation.querySelectorAll('input:not([value=""])').forEach((input) => { input.disabled = type === paper.dataset.cdo || type === paper.dataset.cto; if (input.disabled) input.checked = false; });
                if (!picked('commutation')) commutation.querySelector('input[value=""]').checked = true;
                const b = balances[type];
                const card = document.querySelector('[data-balance-card]');
                if (!b || !card) return;
                card.querySelector('[data-bal-type]').textContent = type;
                card.querySelector('[data-bal-available]').textContent = Math.round(b.available * 1000) / 1000;
                card.querySelector('[data-bal-unit]').textContent = b.available === 1 ? 'day available' : 'days available';
                card.querySelector('[data-bal-pending]').textContent = days(b.pending);
                card.querySelector('[data-bal-requested]').textContent = requested === null ? '—' : days(requested);
                card.querySelector('[data-bal-after]').textContent = requested === null ? '—' : days(Math.max(0, b.available - requested));
                const warn = card.querySelector('[data-bal-warn]');
                warn.hidden = requested === null || b.available - requested - b.pending >= 0;
                warn.querySelector('span').textContent = type;
            };
            // Clicking a ticked 6.B or 6.D box again takes the tick off, as on paper (the leave type stays ticked).
            paper.addEventListener('pointerdown', (event) => {
                const input = event.target.closest('.tick')?.querySelector('input');
                if (input) input.dataset.wasOn = input.checked ? '1' : '';
            });
            paper.addEventListener('click', (event) => {
                const input = event.target;
                if (input.tagName !== 'INPUT' || input.type !== 'radio' || input.name === 'type' || input.dataset.wasOn !== '1') return;
                input.dataset.wasOn = '';
                form.querySelector('input[name="' + input.name + '"][value=""]').checked = true;
                update();
            });
            form.addEventListener('change', (event) => { if (['type', 'detail', 'commutation'].includes(event.target.name)) update(); });
            // 6.C counts itself: the server knows the holidays and no-work days.
            const daysLine = paper.querySelector('[data-days]');
            let counting = 0;
            const count = async () => {
                const turn = ++counting; // only the newest answer counts
                const [start, end, dayLength] = ['start', 'end', 'dayLength'].map((name) => form.elements.namedItem(name).value);
                requested = null;
                if (!start || !end || start < '2000' || end < '2000') { // empty, or a year still being typed
                    daysLine.textContent = 'Choose the dates';
                    update();
                    return;
                }
                daysLine.textContent = 'Counting…';
                try {
                    const response = await fetch('leave-days-live?' + new URLSearchParams({ start, end, dayLength }), { cache: 'no-store', credentials: 'same-origin' });
                    if (!response.ok) throw new Error();
                    const result = await response.json();
                    if (turn !== counting) return;
                    if (!result.note) requested = result.days;
                    balances = result.balances;
                    daysLine.textContent = result.note || days(result.days);
                } catch {
                    if (turn !== counting) return;
                    daysLine.textContent = 'Counted when you submit'; // no connection just now
                }
                update();
            };
            ['start', 'end', 'dayLength'].forEach((name) => form.elements.namedItem(name).addEventListener('change', count));
            // Before sending: everything left out is listed above the buttons and marked on the form. The server checks
            // the same (leave_form_missing). "Check days & balance" isn't held to it.
            const specify = <?= json_encode(LEAVE_DETAILS_SPECIFY) ?>;
            const missingBox = form.querySelector('[data-leave-missing]');
            const part = (name) => paper.querySelector('[data-part="' + name + '"]');
            const field = (name) => form.elements.namedItem(name);
            const missingParts = () => {
                const type = picked('type')?.value || '';
                const detail = picked('detail')?.value || '';
                const list = []; // [message, the part to mark, what to focus]
                const choice = paper.querySelector('input[name="detail"]:not([value=""]):not(:disabled)');
                if (choice && !detail) list.push(['6.B Details of leave: tick one of the choices for ' + type, part('detail'), choice]);
                const line = specify[detail] && paper.querySelector('[data-detail-text="' + detail + '"]');
                if (line && !line.value.trim()) list.push(['6.B Details of leave: write ' + specify[detail], part('detail'), line]);
                if (!field('start').value || !field('end').value) list.push(['6.C Inclusive dates: choose the first and last day', part('dates'), field(field('start').value ? 'end' : 'start')]);
                else if (field('end').value < field('start').value) list.push(['6.C Inclusive dates: the last day is before the first day', part('dates'), field('end')]);
                const commutation = paper.querySelector('[data-commutation] input:not([value=""]):not(:disabled)');
                if (commutation && !picked('commutation')?.value) list.push(['6.D Commutation: tick Not Requested or Requested', part('commutation'), commutation]);
                if (!field('reason').value.trim()) list.push(['Reason / purpose: write why you’re taking leave', field('reason'), field('reason')]);
                return list;
            };
            const showMissing = () => {
                const list = missingParts();
                form.querySelectorAll('.is-missing').forEach((el) => el.classList.remove('is-missing'));
                missingBox.hidden = !list.length;
                missingBox.querySelector('ul').replaceChildren(...list.map(([message, mark, target]) => {
                    mark.classList.add('is-missing');
                    const item = document.createElement('li');
                    const go = document.createElement('button');
                    go.type = 'button';
                    go.textContent = message;
                    go.addEventListener('click', () => { mark.scrollIntoView({ block: 'center', behavior: 'smooth' }); target.focus({ preventScroll: true }); });
                    item.append(go);
                    return item;
                }));
                return list.length > 0;
            };
            form.noValidate = true; // this list instead of the browser's one message at a time
            ['input', 'change', 'click'].forEach((name) => form.addEventListener(name, (event) => {
                if (!missingBox.hidden && !missingBox.contains(event.target)) showMissing(); // marks go away as they are filled in
            }));
            form.addEventListener('submit', (event) => {
                if (event.submitter?.name !== '_leave_preview' && showMissing()) {
                    event.preventDefault();
                    event.stopImmediatePropagation();
                    missingBox.scrollIntoView({ block: 'center' });
                    return;
                }
                const line = picked('detail') && paper.querySelector('[data-detail-text="' + picked('detail').value + '"]');
                form.elements.namedItem('detailText').value = line ? line.value : '';
            });
            update();
        })();
    </script>
    <div class="request-side">
        <section class="card" data-balance-card>
            <div class="card-head"><h3>Balance: <span data-bal-type><?= h($type) ?></span></h3></div>
            <div class="card-body">
                <div class="self-leave-value"><span class="kpi-value" data-bal-available><?= h($num($available)) ?></span><span class="muted" data-bal-unit>day<?= $available == 1 ? '' : 's' ?> available</span></div>
                <dl class="self-today-facts">
                    <dt>Requested</dt><dd data-bal-requested><?= h(days_label($requested)) ?></dd>
                    <dt>Balance after approval</dt><dd data-bal-after><?= h(leave_amount(max(0, $after))) ?></dd>
                    <dt>Other pending requests</dt><dd data-bal-pending><?= h(days_label($pending)) ?></dd>
                </dl>
                <p class="request-warn" data-bal-warn<?= $after - $pending < 0 ? '' : ' hidden' ?>>Not enough <span><?= h($type) ?></span> left for this request once your pending requests are counted.</p>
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
                <p class="muted">File vacation leave at least 5 days ahead and arrange a handover with your team.</p>
                <a class="link-btn" href="<?= h(page_url('help')) ?>">View leave policy <?= icon('arrowRight', 14) ?></a>
            </div>
        </section>
    </div>
</div>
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
                <dt><?= h($allowanceLabel) ?></dt><dd><?= h(leave_amount($allowance)) ?></dd>
                <dt>Already approved</dt><dd><?= h(leave_amount($approved)) ?></dd>
                <dt>Available before request</dt><dd><?= h(leave_amount($available)) ?></dd>
                <dt>Other pending requests</dt><dd><?= h(days_label($pending)) ?></dd>
                <dt>Balance after approval</dt><dd><?= $daysNote !== '' ? 'Not calculated' : h(leave_amount(max(0, $after))) ?></dd>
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
