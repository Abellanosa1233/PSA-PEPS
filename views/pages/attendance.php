<?php
$date = selected_date($state['today']);
$day = new DateTimeImmutable($date);
$daysFromToday = (int) (new DateTimeImmutable($state['today']))->diff($day)->format('%r%a');
$dayContext = $daysFromToday === 0 ? 'Today' : ($daysFromToday === -1 ? 'Yesterday' : ($daysFromToday === 1 ? 'Tomorrow' : ($daysFromToday < 0 ? -$daysFromToday . ' days ago' : 'In ' . $daysFromToday . ' days')));
$records = attendance_records($state, $date);
$future = $date > $state['today'];
$past = $date < $state['today'];
$counts = ['office' => 0, 'remote' => 0, 'special_order' => 0, 'travel_order' => 0, 'away' => 0, 'leave' => 0, '' => 0];
$labels = ['office' => 'In office', 'remote' => 'Remote', 'special_order' => 'On Special Order', 'travel_order' => 'On Travel Order', 'away' => 'Away', 'leave' => 'On leave', '' => 'Not recorded'];
$halfOff = dtr_half_off($date); // or only a morning or an afternoon
$dayOff = dtr_day_off($date); // a holiday, or an event HR marked as a no-work day on the work calendar
if ($dayOff) $labels[''] = $dayOff['kind'] === 'no_work' ? 'No work' : 'Holiday';
// A day off inside someone's leave is the holiday, not leave.
if ($dayOff) $records = array_map(function ($r) { $r[2] = false; return $r; }, $records);
$search = trim((string) ($_GET['q'] ?? ''));
// ?show=presence: a day opened from the Attendance calendar shows who was present and absent first.
if (isset($_GET['changesPage'])) $attendanceTab = 'changes';
elseif ($future) $attendanceTab = 'register';
elseif (($_GET['show'] ?? '') === 'presence') $attendanceTab = 'presence';
else $attendanceTab = isset($_GET['date']) || isset($_GET['p']) || $search !== '' ? 'register' : 'presence';
// People on an approved SO/TO are out on official business, even though their attendance is filled in automatically.
$assigned = attendance_assignments($state, $date);
foreach ($records as [$person, $record, $onLeave]) {
    $key = $onLeave ? 'leave' : ($assigned[$person['id']] ?? $record['status']);
    if (isset($counts[$key])) $counts[$key]++;
}
$people = array_filter($records, function ($item) use ($search) { return $search === '' || mb_stripos(employee_name($item[0]), $search) !== false; });
$filters = ['q' => $search];
$pageRows = paginate($people, 'p', 10);
$now = new DateTimeImmutable();
// Full-day leave that date: empId => leave type. Like the DTR, these people (and those on an SO/TO)
// show the leave type or order number instead of clock times, and aren't counted as working.
$leaveTypes = [];
$leaveParts = []; // empId => full, am or pm: no duty then (dtr_early_outs)
foreach ($dayOff ? [] : $state['leaves'] as $l) {
    if ($l['status'] === 'approved' && $l['start'] <= $date && $l['end'] >= $date) $leaveParts[$l['empId']] = $l['dayLength'] ?? 'full';
    if ($l['status'] === 'approved' && $l['start'] <= $date && $l['end'] >= $date && ($l['dayLength'] ?? 'full') === 'full') $leaveTypes[$l['empId']] = $l['type'];
}
// HR edits a day here as on the DTR (act_dtr_edit): not their own, and not the COE / SO-only roles.
$canEdit = !$future && !is_document_role($user);
$selfId = (int) ($user['selfEmployeeId'] ?? 0);
$orderLabel = function (int $empId) use ($date): string {
    $orders = dtr_official_orders($empId, $date, $date);
    return $orders ? $orders[0]['label'] : '';
};
?>
<div class="attendance-admin-page">
<header class="page-head attendance-page-head">
    <div class="attendance-page-heading">
        <h1>Attendance</h1>
        <p>See who is at the office now and review attendance for the selected day.</p>
    </div>
    <div class="attendance-clock">
        <span class="attendance-clock-icon"><?= icon('clock', 16) ?></span>
        <div class="attendance-clock-copy">
            <span class="attendance-clock-label">Current time</span>
            <time id="attendance-current-time" datetime="<?= h($now->format(DateTimeInterface::ATOM)) ?>" data-time-zone="<?= h(APP_TIMEZONE) ?>"><?= h($now->format('g:i:s A')) ?></time>
            <span class="attendance-clock-zone"><?= h(APP_TIMEZONE) ?></span>
        </div>
    </div>
    <div class="attendance-toolbar" role="group" aria-label="Attendance controls">
        <div class="attendance-toolbar-group attendance-date-controls" role="group" aria-label="Date controls">
            <a class="btn" href="<?= h(page_url('attendance', ['date' => $day->modify('-1 day')->format('Y-m-d')] + $filters)) ?>" aria-label="Previous day"><?= icon('chevLeft') ?></a>
            <?php get_form('attendance'); ?>
            <input type="hidden" name="q" value="<?= h($search) ?>">
            <input class="input" type="date" name="date" value="<?= h($date) ?>" aria-label="Day" required>
            <button class="btn">Show</button></form>
            <a class="btn" href="<?= h(page_url('attendance', ['date' => $day->modify('+1 day')->format('Y-m-d')] + $filters)) ?>" aria-label="Next day"><?= icon('chevRight') ?></a>
            <?php if ($date !== $state['today']) link_to('attendance', 'Today', $filters, 'btn'); ?>
        </div>
        <div class="attendance-data-tools" role="group" aria-label="Additional attendance tools">
            <details class="attendance-more-tools">
                <summary class="btn"><?= icon('menu', 15) ?> More tools</summary>
                <div class="attendance-more-tools-panel">
                    <a class="btn" href="<?= h(page_url('attendance', ['date' => $date, 'export' => 'xlsx'])) ?>" title="<?= h('Sheet 1: ' . $day->format('F Y') . '. Sheet 2: the week of ' . $day->modify('-' . $day->format('w') . ' days')->format('F j') . '.') ?>"><?= icon('download') ?> Export Excel</a>
                    <details class="attendance-import">
                        <summary class="btn"><?= icon('file') ?> Import CSV</summary>
                        <div class="attendance-import-panel">
                            <strong>Import attendance records</strong>
                            <p>Give each person’s email or their full name (first and last name, as on record), dates as YYYY-MM-DD, and a status of office, remote or away. Rows with no status or on leave are skipped.</p>
                            <a href="<?= h(page_url('attendance', ['template' => 1])) ?>">Download CSV template</a>
                            <?php post_form('attendance.import', [], false, 'multipart/form-data'); ?>
                            <div class="field"><label for="attendanceCsv">CSV file</label><input class="input" id="attendanceCsv" name="attendanceCsv" type="file" accept=".csv,text/csv" required></div>
                            <?php end_form('Import attendance'); ?>
                            <small>Maximum 2 MB and 5,000 records. Past dates are read-only. The import is all-or-nothing.</small>
                        </div>
                    </details>
                    <details class="attendance-import attendance-biometric-import">
                        <summary class="btn"><?= icon('clock') ?> Import biometrics</summary>
                        <div class="attendance-import-panel">
                            <strong>Import the biometric device log</strong>
                            <p>Accepted formats: biometric .dat/.txt or CSV/text exports. Each record needs a device user number and punch date/time.</p>
                            <p class="attendance-import-match">Matched by employee <strong>Biometric ID</strong>. Duplicate punches are skipped, so overlapping exports are safe.</p>
                            <p class="attendance-import-match">The scanner’s times <strong>replace website clock-ins</strong> for the same day, so a time clocked on the website before reaching the office doesn’t count once the scanner log is imported.</p>
                            <?php post_form('attendance.biometrics', [], false, 'multipart/form-data'); ?>
                            <div class="field"><label for="biometricLog">Device log file</label><input class="input" id="biometricLog" name="biometricLog" type="file" accept=".dat,.txt,.csv,.log,text/plain,text/csv" required></div>
                            <?php end_form('Import punches'); ?>
                            <small>Up to 10 MB. Times show on each employee’s Daily Time Record.</small>
                        </div>
                    </details>
                    <a class="btn" href="<?= h(page_url('attendance-calendar', ['month' => substr($date, 0, 7)])) ?>"><?= icon('calendar') ?> Calendar view</a>
                    <a class="btn" href="<?= h(page_url('dtr', ['emp' => 'all', 'month' => substr($date, 0, 7), 'half' => (int) substr($date, 8, 2) <= 15 ? 'first' : 'second'])) ?>"><?= icon('file') ?> Print DTRs</a>
                </div>
            </details>
        </div>
        <?php if (!$future && !$past && !$dayOff): ?>
            <div class="attendance-toolbar-primary" role="group" aria-label="Attendance actions"><?php action_button('attendance.fill', 'Mark unrecorded as in office', ['date' => $date]); ?></div>
        <?php endif; ?>
    </div>
</header>
<script>
    (function () {
        const clock = document.getElementById('attendance-current-time');
        const formatter = new Intl.DateTimeFormat('en-US', {
            timeZone: clock.dataset.timeZone,
            hour: 'numeric',
            minute: '2-digit',
            second: '2-digit',
            hour12: true
        });
        function updateClock() {
            const now = new Date();
            clock.textContent = formatter.format(now);
            clock.dateTime = now.toISOString();
        }
        updateClock();
        window.setInterval(updateClock, 1000);
    }());
</script>
<section class="attendance-summary" aria-label="Daily attendance summary">
    <div class="attendance-day<?= $daysFromToday === 0 ? ' is-today' : '' ?>">
        <span class="attendance-day-tile" aria-hidden="true"><small><?= h($day->format('M')) ?></small><b><?= h($day->format('j')) ?></b></span>
        <h2><?= h($day->format('l, F j, Y')) ?></h2>
        <span class="attendance-day-when"><?= h($dayContext) ?></span>
    </div>
    <div class="attendance-status-summary">
        <?php foreach ($labels as $key => $label): ?>
            <div class="attendance-status-card attendance-status-<?= $key !== '' ? h($key) : 'unrecorded' ?>">
                <span><?= h($label) ?></span>
                <strong><?= $counts[$key] ?></strong>
            </div>
        <?php endforeach; ?>
    </div>
</section>
<?php if ($halfOff): ?>
<section class="card attendance-day-off"><div class="card-body">
    <?= icon('calendar', 18) ?>
    <div><strong><?= h(NO_WORK_LABELS[$halfOff['part']] . ': ' . $halfOff['name']) ?></strong><p><?= $halfOff['part'] === 'am' ? 'Only the afternoon' : 'Only the morning' ?> is a regular work period on this day.</p></div>
    <a class="btn sm" href="<?= h(page_url('work-calendar', ['date' => $date])) ?>">Open in Work calendar</a>
</div></section>
<?php endif; ?>
<?php if ($dayOff): ?>
<section class="card attendance-day-off"><div class="card-body">
    <?= icon('calendar', 18) ?>
    <div><strong><?= h(dtr_day_off_text($dayOff['kind'], $dayOff['name'])) ?></strong><p>Nobody is counted absent, late or undertime on this day. Times that people did record are kept.</p></div>
    <a class="btn sm" href="<?= h(page_url('work-calendar', ['date' => $date])) ?>">Open in Work calendar</a>
</div></section>
<?php endif; ?>
<?php hr_corrections_card($state); ?>
<section class="card attendance-tab-workspace" data-attendance-tabs>
    <nav class="attendance-tabs" role="tablist" aria-label="Attendance sections">
        <?php if (!$future): ?>
        <button class="attendance-tab" id="attendance-tab-presence" type="button" role="tab" aria-selected="<?= $attendanceTab === 'presence' ? 'true' : 'false' ?>" aria-controls="attendance-presence" tabindex="<?= $attendanceTab === 'presence' ? '0' : '-1' ?>" data-attendance-tab><?= icon('users', 15) ?> <?= $date === $state['today'] ? 'Who is in today' : 'Who was in' ?></button>
        <?php endif; ?>
        <button class="attendance-tab" id="attendance-tab-register" type="button" role="tab" aria-selected="<?= $attendanceTab === 'register' ? 'true' : 'false' ?>" aria-controls="attendance-directory" tabindex="<?= $attendanceTab === 'register' ? '0' : '-1' ?>" data-attendance-tab><?= icon('clock', 15) ?> Daily register</button>
        <button class="attendance-tab" id="attendance-tab-changes" type="button" role="tab" aria-selected="<?= $attendanceTab === 'changes' ? 'true' : 'false' ?>" aria-controls="time-changes" tabindex="<?= $attendanceTab === 'changes' ? '0' : '-1' ?>" data-attendance-tab><?= icon('history', 15) ?> Recent time changes</button>
    </nav>
<?php if (!$future):
    require_once __DIR__ . '/../partials/attendance-present.php'; ?>
<section class="web-directory attendance-register attendance-presence attendance-tab-panel" id="attendance-presence" role="tabpanel" aria-labelledby="attendance-tab-presence" tabindex="0"<?= $attendanceTab !== 'presence' ? ' hidden' : '' ?>>
    <?php attendance_presence_card($past ? attendance_presence_on($state, $date) : attendance_presence($state)); ?>
</section>
<script>
    /* The table comes with everyone in it: the search box, the status choice and the pages only show or hide rows. */
    (function () {
        const PER_PAGE = 10;
        const card = document.getElementById('attendance-presence');
        const search = card.querySelector('input[type=search]');
        const status = card.querySelector('select');
        const pager = card.querySelector('.list-pagination');
        let page = 1;
        let checking = false;

        function pageButton(text, target, label) {
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'btn sm' + (label && target === page ? ' primary' : '');
            button.textContent = text;
            button.dataset.page = target;
            if (label) button.setAttribute('aria-label', label);
            if (label && target === page) button.setAttribute('aria-current', 'page');
            return button;
        }
        function show() {
            const text = search.value.trim().toLowerCase();
            const rows = [...card.querySelectorAll('tbody tr[data-status]')];
            const found = rows.filter((row) => (!status.value || row.dataset.status === status.value) && row.querySelector('strong').textContent.toLowerCase().includes(text));
            const pages = Math.max(1, Math.ceil(found.length / PER_PAGE));
            page = Math.min(page, pages);
            const first = (page - 1) * PER_PAGE;
            const visible = new Set(found.slice(first, first + PER_PAGE));
            rows.forEach((row) => { row.hidden = !visible.has(row); });
            card.querySelector('[data-presence-none]').hidden = found.length > 0;
            card.querySelector('.attendance-match-count').innerHTML = '<strong>' + found.length + '</strong> ' + (found.length === 1 ? 'match' : 'matches');
            pager.hidden = !found.length;
            pager.querySelector('span').textContent = 'Showing ' + (first + 1) + '–' + (first + visible.size) + ' of ' + found.length + ' employees';
            const buttons = [];
            if (pages > 1) {
                if (page > 1) buttons.push(pageButton('Previous', page - 1));
                for (let n = 1; n <= pages; n++) buttons.push(pageButton(n, n, 'Page ' + n));
                if (page < pages) buttons.push(pageButton('Next', page + 1));
            }
            const bar = pager.querySelector('.toolbar');
            bar.hidden = pages < 2;
            bar.replaceChildren(...buttons);
        }
        async function refresh() {
            if (!card.isConnected) { window.clearInterval(timer); return; }
            if (checking || document.hidden) return;
            checking = true;
            try {
                const response = await fetch('attendance-live', { cache: 'no-store', credentials: 'same-origin' });
                const now = response.ok ? await response.json() : null;
                if (!now || !now.html) return;
                const fresh = new DOMParser().parseFromString(now.html, 'text/html');
                // Only the totals and the rows: what HR typed or chose stays.
                card.querySelectorAll('[data-presence-part]').forEach((part) => {
                    const next = fresh.querySelector('[data-presence-part="' + part.dataset.presencePart + '"]');
                    if (next) part.replaceChildren(...next.childNodes);
                });
                show();
            } catch {
                // Try again next time.
            } finally {
                checking = false;
            }
        }
        search.addEventListener('input', () => { page = 1; show(); });
        status.addEventListener('change', () => { page = 1; show(); });
        pager.addEventListener('click', (event) => {
            const button = event.target.closest('[data-page]');
            if (!button) return;
            page = Number(button.dataset.page);
            show();
            pager.querySelector('[aria-current]')?.focus();
        });
        show();
        const timer = <?= $past ? 'null' : 'window.setInterval(refresh, 60000)' ?>; // a day that is over doesn't change by itself
        if (timer) document.addEventListener('visibilitychange', refresh);
    }());
</script>
<?php endif; ?>
<section class="web-directory attendance-register attendance-tab-panel" id="attendance-directory" role="tabpanel" aria-labelledby="attendance-tab-register" tabindex="0"<?= $attendanceTab !== 'register' ? ' hidden' : '' ?>>
    <form class="card-body toolbar attendance-directory-filter" method="get" action="<?= h(page_url('attendance')) ?>" data-live-search=".attendance-match-count, #attendance-results"
        data-live-links=".attendance-date-controls a, .attendance-date-controls input[name=q], #attendance-edit form">
        <input type="hidden" name="date" value="<?= h($date) ?>">
        <div class="grow employee-search">
            <input autocomplete="off" class="input" type="search" name="q" placeholder="Find a person" aria-label="Find a person" value="<?= h($search) ?>">
        </div>
        <div class="attendance-filter-actions">
            <noscript><button class="btn primary">Filter</button></noscript>
            <a class="btn ghost" data-live-clear href="<?= h(page_url('attendance', ['date' => $date])) ?>"<?= $search === '' ? ' hidden' : '' ?>>Clear filters</a>
        </div>
        <?php if (!$future): ?><span class="attendance-match-count" role="status"><strong><?= count($people) ?></strong> <?= count($people) === 1 ? 'match' : 'matches' ?></span><?php endif; ?>
    </form>
    <div id="attendance-results">
    <?php if ($future || !$people): ?>
        <div class="empty"><strong><?= $future ? "This day hasn't happened yet" : 'Nobody matches' ?></strong>
            <?php if (!$future && $search !== '') link_to('attendance', 'Clear filters', ['date' => $date], 'btn sm'); ?>
        </div>
    <?php else: ?>
        <div class="table-wrap attendance-table-wrap" role="region" aria-label="Daily attendance register. Scroll horizontally to view all columns." tabindex="0">
            <table class="data attendance-table">
                <colgroup>
                    <col class="attendance-col-employee">
                    <col class="attendance-col-status">
                    <col class="attendance-col-time">
                    <col class="attendance-col-time">
                    <col class="attendance-col-time">
                    <col class="attendance-col-time">
                    <col class="attendance-col-hours">
                    <?php if ($canEdit): ?><col class="attendance-col-edit"><?php endif; ?>
                </colgroup>
                <thead>
                    <tr>
                        <th rowspan="2" scope="col">Employee</th>
                        <th rowspan="2" scope="col">Status</th>
                        <th colspan="2" scope="colgroup" class="attendance-shift-heading">Morning</th>
                        <th colspan="2" scope="colgroup" class="attendance-shift-heading attendance-afternoon-heading">Afternoon</th>
                        <th rowspan="2" scope="col">Hours</th>
                        <?php if ($canEdit): ?><th rowspan="2" scope="col"><span class="sr-only">Edit</span></th><?php endif; ?>
                    </tr>
                    <tr>
                        <th scope="col">Time in</th>
                        <th scope="col">Time out</th>
                        <th scope="col" class="attendance-afternoon-heading">Time in</th>
                        <th scope="col">Time out</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($pageRows['rows'] as [$person, $record, $onLeave]):
                    $name = employee_name($person);
                    $slots = attendance_day_slots((int) $person['id'], $date, $record);
                    [$regular, $overtime] = dtr_worked($slots);
                    $minutes = $regular + $overtime;
                    $early = dtr_early_outs($slots, $date, $state['settings']['workStart'] ?? '08:00', $state['settings']['workEnd'] ?? '17:00', $leaveParts[$person['id']] ?? '');
                    $away = '';
                    if (isset($leaveTypes[$person['id']])) $away = $leaveTypes[$person['id']];
                    elseif (isset($assigned[$person['id']])) $away = $orderLabel((int) $person['id']) ?: $labels[$assigned[$person['id']]];
                ?>
                    <tr>
                        <td class="att-name"><div class="who"><?= person_avatar($name) ?><span><strong><?= h($name) ?></strong><small><?= h($person['title']) ?></small></span></div></td>
                        <td class="att-status">
                            <?php if ($onLeave): ?><?php status_badge('leave'); ?>
                            <?php else: ?><?= h($labels[$assigned[$person['id']] ?? $record['status']] ?? $labels['']) ?><?php endif; ?>
                            <?php $source = $onLeave || $away !== '' ? ['from' => '', 'setAside' => []] : attendance_day_source((int) $person['id'], $date);
                            if ($source['from'] !== ''): // where the times came from; the scanner's win over the website's (attendance_punch_slots) ?>
                                <small class="attendance-source is-<?= h($source['from']) ?>"><?= $source['from'] === 'device' ? 'Biometric scanner' : 'Clocked on the website' ?></small>
                                <?php if ($source['setAside']): ?><small class="attendance-set-aside" title="The scanner’s times are recorded instead">Website clock-in<?= count($source['setAside']) === 1 ? '' : 's' ?> set aside: <?= h(implode(', ', array_map(function ($t) { return date('g:i A', strtotime($t)); }, $source['setAside']))) ?></small><?php endif; ?>
                            <?php endif; ?>
                        </td>
                        <?php if ($away !== ''): ?>
                            <td colspan="4" class="attendance-away"><span class="attendance-away-label"><?= h($away) ?></span></td>
                            <td class="att-hours" data-label="Hours"><span class="muted">—</span></td>
                        <?php else: ?>
                        <?php foreach (['amIn' => ATTENDANCE_AM_LATE, 'amOut' => null, 'pmIn' => ATTENDANCE_PM_LATE, 'pmOut' => null] as $key => $lateFrom): ?>
                            <td class="att-time" data-label="<?= ['amIn' => 'AM in', 'amOut' => 'AM out', 'pmIn' => 'PM in', 'pmOut' => 'PM out'][$key] ?>">
                                <?php if ($slots[$key]): ?>
                                    <?php $lateIn = $lateFrom !== null && !$onLeave && !$dayOff && ($halfOff['part'] ?? '') !== substr($key, 0, 2) && $slots[$key] >= $lateFrom; ?>
                                    <time<?= isset($early[$key]) ? ' class="attendance-early-out"' : ($lateIn ? ' class="attendance-log-late"' : '') ?> datetime="<?= h($slots[$key]) ?>"><?= h(date('g:i A', strtotime($slots[$key]))) ?></time>
                                    <?php if (isset($early[$key])): // timed out while still on duty ?>
                                        <div class="attendance-punctuality"><span class="badge bad" title="<?= h('Timed out during duty hours, ' . dtr_early_text($slots[$key], $early[$key])) ?>">Left early</span><small class="attendance-early-note"><?= h(dtr_early_text($slots[$key], $early[$key])) ?></small></div>
                                    <?php endif; ?>
                                    <?php if ($lateFrom !== null && !$onLeave && !$dayOff && ($halfOff['part'] ?? '') !== substr($key, 0, 2)): ?>
                                        <?php $late = $slots[$key] >= $lateFrom; ?>
                                        <div class="attendance-punctuality"><span class="badge <?= $late ? 'bad' : 'ok' ?>"><?= $late ? 'Late' : 'On time' ?></span></div>
                                    <?php endif; ?>
                                <?php else: ?>
                                    <span class="muted">—</span>
                                <?php endif; ?>
                            </td>
                        <?php endforeach; ?>
                        <td class="att-hours" data-label="Hours"><?= $minutes > 0 ? h(sprintf('%dh %02dm', intdiv((int) $minutes, 60), $minutes % 60)) : '—' ?></td>
                        <?php endif; ?>
                        <?php if ($canEdit): ?>
                            <td class="attendance-edit-cell">
                                <?php $employed = $date >= $person['startDate'] && (!$person['endDate'] || $date <= $person['endDate']);
                                if ((int) $person['id'] === $selfId): ?><span class="muted" title="Someone else in HR edits your attendance"><?= icon('lock', 13) ?></span>
                                <?php elseif ($employed):
                                    $dtrRow = dtr_card(['id' => (int) $person['id'], 'startDate' => $person['startDate'], 'endDate' => $person['endDate']], $day, $day, $state['today'])['rows'][0];
                                    $edit = $dtrRow['edited'] ?? null; ?>
                                    <button type="button" class="btn sm" data-attendance-edit="<?= h(json_encode([
                                        'empId' => (int) $person['id'], 'name' => $name, 'date' => $date, 'label' => $day->format('l, F j, Y'),
                                        'times' => array_intersect_key($dtrRow['slots'], array_flip(['amIn', 'amOut', 'pmIn', 'pmOut'])),
                                        'recorded' => array_intersect_key($dtrRow['recorded'], array_flip(['amIn', 'amOut', 'pmIn', 'pmOut'])),
                                        'reason' => $edit['reason'] ?? '', 'edited' => $edit !== null,
                                    ])) ?>" aria-label="<?= h('Edit ' . $name . '’s attendance') ?>"><?= icon('edit', 13) ?> Edit</button>
                                    <?php if ($edit): ?><small class="attendance-edited" title="<?= h('Edited by HR: ' . $edit['reason']) ?>">Edited</small><?php endif; ?>
                                <?php endif; ?>
                            </td>
                        <?php endif; ?>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php pagination($pageRows, 'attendance', ['date' => $date] + $filters, 'employees'); ?>
    <?php endif; ?>
    </div>
</section>
<?php hr_time_changes_card($attendanceTab === 'changes'); ?>
</section>
<?php if ($canEdit && !$future): ?>
<dialog class="modal attendance-edit-dialog" id="attendance-edit" aria-labelledby="attendance-edit-title">
    <form method="post" action="<?= h(page_url('attendance', ['date' => $date] + array_filter($filters))) ?>">
        <?php hidden_inputs(['_action' => 'dtr.edit', '_token' => $_SESSION['web_csrf'] ?? '', 'empId' => '', 'date' => '']); ?>
        <div class="modal-head"><div><h2 id="attendance-edit-title">Edit attendance</h2><p class="muted" data-edit-who></p></div></div>
        <div class="modal-body">
            <p class="attendance-edit-recorded" data-edit-recorded></p>
            <div class="attendance-edit-times">
                <label class="field"><span>Morning in</span><input class="input" type="time" name="amIn"></label>
                <label class="field"><span>Morning out</span><input class="input" type="time" name="amOut"></label>
                <label class="field"><span>Afternoon in</span><input class="input" type="time" name="pmIn"></label>
                <label class="field"><span>Afternoon out</span><input class="input" type="time" name="pmOut"></label>
            </div>
            <label class="field"><span>Reason</span><textarea class="input" name="reason" rows="2" maxlength="255" required placeholder="For example: scanner was down; confirmed with the supervisor"></textarea></label>
            <p class="hint">Leave a time blank to clear it. The scanner’s and website times are kept, so removing the edit brings them back. The employee is notified, and their DTR shows the change.</p>
        </div>
        <div class="modal-foot">
            <button class="btn danger" type="submit" name="remove" value="1" formnovalidate data-edit-remove hidden>Remove HR edit</button>
            <button class="btn" type="button" data-edit-close>Cancel</button>
            <button class="btn primary" type="submit">Save</button>
        </div>
    </form>
</dialog>
<script>
(function () {
    var dialog = document.getElementById('attendance-edit');
    if (!dialog || !dialog.showModal) return;
    var form = dialog.querySelector('form');
    var slots = ['amIn', 'amOut', 'pmIn', 'pmOut'];
    var clock = function (t) { if (!t) return '—'; var h = +t.slice(0, 2); return ((h % 12) || 12) + ':' + t.slice(3, 5) + (h < 12 ? ' AM' : ' PM'); };
    var show = function (t) { return clock(t.amIn) + ' – ' + clock(t.amOut) + ' · ' + clock(t.pmIn) + ' – ' + clock(t.pmOut); };
    document.addEventListener('click', function (event) {
        var button = event.target.closest('[data-attendance-edit]');
        if (!button) return;
        var day = JSON.parse(button.getAttribute('data-attendance-edit'));
        form.empId.value = day.empId;
        form.date.value = day.date;
        slots.forEach(function (k) { form[k].value = day.times[k] || ''; });
        form.reason.value = day.reason;
        dialog.querySelector('[data-edit-who]').textContent = day.name + ' · ' + day.label;
        dialog.querySelector('[data-edit-recorded]').textContent = 'Recorded: ' + show(day.recorded) + (day.edited ? '. Now shows the HR edit: ' + show(day.times) : '');
        dialog.querySelector('[data-edit-remove]').hidden = !day.edited;
        dialog.showModal();
        form.amIn.focus();
    });
    dialog.querySelector('[data-edit-close]').addEventListener('click', function () { dialog.close(); });
}());
</script>
<?php endif; ?>
<script>
(function () {
    var root = document.querySelector('[data-attendance-tabs]');
    if (!root) return;
    var tabs = Array.from(root.querySelectorAll('[data-attendance-tab]'));

    function activate(tab, moveFocus) {
        tabs.forEach(function (item) {
            var active = item === tab;
            item.setAttribute('aria-selected', String(active));
            item.tabIndex = active ? 0 : -1;
            var panel = document.getElementById(item.getAttribute('aria-controls'));
            if (panel) panel.hidden = !active;
        });
        if (moveFocus) tab.focus();
    }

    tabs.forEach(function (tab, index) {
        tab.addEventListener('click', function () { activate(tab, false); });
        tab.addEventListener('keydown', function (event) {
            var nextIndex;
            if (event.key === 'ArrowRight') nextIndex = (index + 1) % tabs.length;
            else if (event.key === 'ArrowLeft') nextIndex = (index - 1 + tabs.length) % tabs.length;
            else if (event.key === 'Home') nextIndex = 0;
            else if (event.key === 'End') nextIndex = tabs.length - 1;
            else return;
            event.preventDefault();
            activate(tabs[nextIndex], true);
        });
    });

    if (window.location.hash === '#attendance-directory') {
        var registerTab = tabs.find(function (tab) { return tab.id === 'attendance-tab-register'; });
        if (registerTab) {
            activate(registerTab, false);
            window.requestAnimationFrame(function () {
                document.getElementById('attendance-directory').scrollIntoView({ block: 'start' });
            });
        }
    }
}());
</script>
</div>
