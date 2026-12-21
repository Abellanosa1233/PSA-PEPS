<?php
$currentMonth = new DateTimeImmutable(substr($state['today'], 0, 7) . '-01');
$selectedDate = $_GET['date'] ?? '';
if (!is_string($selectedDate) || !preg_match('/^([1-9]\d{3})-(\d{2})-(\d{2})$/D', $selectedDate, $parts)
    || !checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
    $selectedDate = '';
}
$month = $_GET['month'] ?? '';
if ($selectedDate !== '') $month = substr($selectedDate, 0, 7);
$first = is_string($month) && preg_match('/^[1-9]\d{3}-(0[1-9]|1[0-2])$/D', $month)
    ? new DateTimeImmutable($month . '-01') : $currentMonth;
$last = $first->modify('last day of this month');
$from = $first->format('Y-m-d');
$through = $last->format('Y-m-d');
$previousMonth = $first->modify('-1 month')->format('Y-m');
$nextMonth = $first->modify('+1 month')->format('Y-m');
$weekdays = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat']; // weeks start on Sunday, as in the office's calendars
$holidayYears = require __DIR__ . '/../../api/lib/philippine-holidays.php';
$holidays = $holidayYears[$first->format('Y')] ?? [];
$holidayTypes = [
    'regular' => 'Regular holiday',
    'non-working' => 'Special non-working day',
    'working' => 'Special working day',
];
$pickerDate = new DateTimeImmutable($selectedDate ?: ($first == $currentMonth ? $state['today'] : $from));
$eventFormError = is_array($formError['shared'] ?? null) && ($formError['shared']['action'] ?? '') === 'event.save'
    ? $formError['shared'] : [];
$eventFormValues = (array) ($eventFormError['values'] ?? []);
$eventErrorField = $eventFormError['field'] ?? '';
$eventErrorMessage = (string) ($eventFormError['message'] ?? '');
$eventGeneralError = $eventFormError && !in_array($eventErrorField, ['date', 'title', 'detail', 'start', 'end'], true)
    ? $eventErrorMessage : '';
$activities = q("SELECT r.id AS request_id, CONCAT(e.first_name, ' ', e.last_name) AS employee, r.request_type AS kind,
                         r.start_date AS starts, COALESCE(r.end_date, r.start_date) AS ends,
                         r.purpose, r.destination, r.details, r.status
                    FROM employee_requests r JOIN employees e ON e.id = r.emp_id
                    LEFT JOIN employee_documents d ON d.id = r.coe_document_id AND d.emp_id = r.emp_id
                   WHERE r.start_date <= ? AND COALESCE(r.end_date, r.start_date) >= ?
                     -- An SO shows once it's signed by the CSS (signed copy uploaded); a TO or memo once approved; a COE once released.
                     AND ((r.request_type = 'special_order' AND r.status = 'approved' AND r.signed_at IS NOT NULL)
                          OR (r.request_type IN ('travel_order', 'employment_memo') AND r.status = 'approved')
                          OR (r.request_type = 'coe' AND d.id IS NOT NULL))
                   UNION ALL
                  SELECT l.id, CONCAT(e.first_name, ' ', e.last_name), 'leave', l.start_date, l.end_date, NULL, NULL, NULL, 'approved'
                    FROM leave_requests l JOIN employees e ON e.id = l.emp_id
                   WHERE l.status = 'approved' AND l.start_date <= ? AND l.end_date >= ?
                   ORDER BY employee, starts", [$through, $from, $through, $from])->fetchAll();
$byDay = [];
$entryDetails = [];
// Urgent, then important events come first in a day (done ones last), so they stay in view when a day shows only its first entries.
$rank = array_flip(array_keys(EVENT_IMPORTANCE));
$calendarEvents = $state['events'];
usort($calendarEvents, function ($a, $b) use ($rank) {
    return [$a['date'], empty($a['noWork']), !empty($a['doneAt']), -($rank[$a['importance'] ?? 'normal'] ?? 0), $a['start']] <=> [$b['date'], empty($b['noWork']), !empty($b['doneAt']), -($rank[$b['importance'] ?? 'normal'] ?? 0), $b['start']];
});
foreach ($calendarEvents as $event) {
    if ($event['date'] >= $from && $event['date'] <= $through) {
        $timeRange = date('g:i A', strtotime($event['start'])) . '–' . date('g:i A', strtotime($event['end']));
        $detail = trim((string) $event['detail']);
        $detailId = 'work-calendar-event-' . (int) $event['id'];
        $facts = [
            ['label' => 'Date', 'value' => (new DateTimeImmutable($event['date']))->format('F j, Y')],
            ['label' => 'Time', 'value' => $timeRange],
        ];
        $importance = $event['importance'] ?? 'normal';
        $done = !empty($event['doneAt']);
        if ($done) $facts[] = ['label' => 'Status', 'value' => 'Done · marked ' . date('M j, Y, g:i A', strtotime($event['doneAt']))];
        $level = ($done ? 'Done · ' : '') . (!empty($event['noWork']) ? NO_WORK_LABELS[$event['noWork']] . ' · ' : '') . ($importance !== 'normal' ? EVENT_IMPORTANCE[$importance] . ' · ' : ''); // said in words too, not by color alone
        $facts[] = ['label' => 'Importance', 'value' => EVENT_IMPORTANCE[$importance]];
        if (!empty($event['noWork'])) $facts[] = ['label' => 'Attendance', 'value' => NO_WORK_LABELS[$event['noWork']] . ($event['noWork'] === 'full' ? ' on this day. Nobody is counted absent.' : '. The other half is a regular work day.')];
        if ($detail !== '') $facts[] = ['label' => 'Details', 'value' => $detail];
        $entryDetails[$detailId] = ['heading' => 'Company event details', 'name' => $event['title'], 'facts' => $facts, 'notes' => '',
            // HR's own events can be edited (event_editable); ones a Special Order added follow the SO.
            'event' => ($event['source'] ?? null) === null ? [
                'id' => (int) $event['id'], 'date' => $event['date'], 'start' => $event['start'], 'end' => $event['end'], 'title' => $event['title'],
                'detail' => (string) $event['detail'], 'importance' => $importance, 'noWork' => $event['noWork'] ?? '',
            ] : null,
            'done' => $done,
            'source' => $event['source'] ?? null];
        $byDay[$event['date']][] = [
            'label' => $event['title'],
            'detail' => $level . $timeRange . ($detail !== '' ? ' · ' . $detail : ''),
            'tooltip' => $level . $event['title'] . ' · ' . $timeRange . ($detail !== '' ? ' · ' . $detail : ''),
            'category' => 'event',
            'importance' => $importance,
            'noWork' => !empty($event['noWork']),
            'done' => $done,
            'detailDialogId' => $detailId,
        ];
    }
}
foreach ($activities as $item) {
    $start = new DateTimeImmutable(max($item['starts'], $from));
    $end = min($item['ends'], $through);
    $kind = $item['kind'] === 'leave' ? 'Approved leave' : employee_request_label($item['kind']);
    $purpose = trim((string) ($item['purpose'] ?? ''));
    $destination = trim((string) ($item['destination'] ?? ''));
    $period = self_date_range($item['starts'], $item['ends']);
    $detail = $kind . ' · ' . $period;
    $purposeLabel = $item['kind'] === 'coe' ? 'Project' : ($item['kind'] === 'travel_order' ? 'Purpose' : 'Activity');
    $destinationLabel = $item['kind'] === 'coe' ? 'Area' : ($item['kind'] === 'travel_order' ? 'Destination' : 'Venue');
    $facts = [];
    if ($item['kind'] !== 'leave' && $purpose !== '') $facts[] = ['label' => $purposeLabel, 'value' => $purpose];
    if ($item['kind'] !== 'leave' && $destination !== '') $facts[] = ['label' => $destinationLabel, 'value' => $destination];
    $tooltip = $item['employee'] . ' · ' . $detail;
    foreach ($facts as $fact) $tooltip .= ' · ' . $fact['label'] . ': ' . $fact['value'];
    $requestId = (int) $item['request_id'];
    $detailId = ($item['kind'] === 'leave' ? 'work-calendar-leave-' : 'work-calendar-request-') . $requestId;
    $facts[] = ['label' => 'Dates', 'value' => $period];
    $facts[] = ['label' => 'Status', 'value' => ucfirst($item['status'])];
    $entryDetails[$detailId] = [
        'heading' => $item['kind'] === 'leave' ? 'Out of office details' : $kind . ' details',
        'name' => $item['employee'],
        'facts' => $facts,
        'notes' => $item['kind'] === 'special_order' ? trim((string) $item['details']) : '',
    ];
    for ($date = $start; $date->format('Y-m-d') <= $end; $date = $date->modify('+1 day')) {
        $byDay[$date->format('Y-m-d')][] = [
            'label' => $item['employee'],
            'detail' => $detail,
            'tooltip' => $tooltip,
            'category' => $item['kind'] === 'leave' ? 'leave' : 'assignment',
            'detailDialogId' => $detailId,
        ];
    }
}
foreach ($holidays as $monthDay => [$name, $type]) {
    $day = $first->format('Y') . '-' . $monthDay;
    if ($day < $from || $day > $through) continue;
    $detailId = 'work-calendar-holiday-' . $day;
    $holidayDetail = $holidayTypes[$type];
    $entryDetails[$detailId] = [
        'heading' => 'Philippine holiday details',
        'name' => $name,
        'facts' => [
            ['label' => 'Date', 'value' => (new DateTimeImmutable($day))->format('F j, Y')],
            ['label' => 'Holiday type', 'value' => $holidayDetail],
        ],
        'notes' => '',
    ];
    $byDay[$day] = array_merge([
        [
            'label' => $name,
            'detail' => $holidayDetail,
            'tooltip' => $name . ' · ' . $holidayDetail,
            'holiday' => $type,
            'detailDialogId' => $detailId,
        ],
    ], $byDay[$day] ?? []);
}
$visibleCount = 2;
?>
<div class="page-head work-calendar-page-head">
    <div>
        <span class="work-calendar-kicker">TEAM PLANNER</span>
        <h1>Work calendar</h1>
        <p>Approved assignments, out-of-office days, holidays, and company events.</p>
    </div>
</div>
<section class="card work-calendar-card">
    <div class="card-head work-calendar-head">
        <div class="work-calendar-month-copy">
            <span class="work-calendar-month-label">MONTH VIEW</span>
            <h3><?= h($first->format('F Y')) ?></h3>
        </div>
        <div class="work-calendar-head-actions">
            <nav class="work-calendar-navigation" aria-label="Calendar month">
                <a class="sq" aria-label="Previous month" href="<?= h(page_url('work-calendar', ['month' => $previousMonth])) ?>"><?= icon('chevLeft', 16) ?></a>
                <a class="btn sm" href="<?= h(page_url('work-calendar')) ?>">This month</a>
                <a class="sq" aria-label="Next month" href="<?= h(page_url('work-calendar', ['month' => $nextMonth])) ?>"><?= icon('chevRight', 16) ?></a>
            </nav>
            <details class="work-date-picker"<?= ($_GET['picker'] ?? '') === '1' ? ' open' : '' ?>>
                <summary class="btn" aria-label="<?= h('Jump to date, ' . $pickerDate->format('F j, Y')) ?>">
                    <?= icon('calendar', 16) ?> <span><?= h($pickerDate->format('M j, Y')) ?></span> <?= icon('chevDown', 14) ?>
                </summary>
                <div class="work-date-panel">
                    <div class="work-date-nav">
                        <a class="btn sm" aria-label="Previous month" href="<?= h(page_url('work-calendar', ['month' => $previousMonth, 'picker' => 1])) ?>"><?= icon('chevLeft', 16) ?></a>
                        <strong><?= h($first->format('F Y')) ?></strong>
                        <a class="btn sm" aria-label="Next month" href="<?= h(page_url('work-calendar', ['month' => $nextMonth, 'picker' => 1])) ?>"><?= icon('chevRight', 16) ?></a>
                    </div>
                    <div class="work-date-grid">
                        <?php foreach ($weekdays as $weekday): ?>
                            <span class="work-date-weekday"><?= h($weekday) ?></span>
                        <?php endforeach; ?>
                        <?php for ($i = 0; $i < (int) $first->format('w'); $i++): // blanks before the 1st (Sunday-first) ?>
                            <span aria-hidden="true"></span>
                        <?php endfor; ?>
                        <?php for ($date = $first; $date <= $last; $date = $date->modify('+1 day')):
                            $day = $date->format('Y-m-d');
                            $holiday = $holidays[$date->format('m-d')] ?? null;
                            $label = $date->format('l, F j, Y') . ($holiday ? ' · ' . $holiday[0] : '');
                            ?>
                            <a href="<?= h(page_url('work-calendar', ['date' => $day])) ?>#calendar-selected"
                                class="work-date-day<?= $holiday ? ' has-holiday' : '' ?>"
                                aria-label="<?= h($label) ?>" title="<?= h($label) ?>"
                                <?= $day === $pickerDate->format('Y-m-d') ? ' aria-current="date"' : '' ?>><?= h($date->format('j')) ?></a>
                        <?php endfor; ?>
                    </div>
                    <div class="work-date-footer">
                        <span><i class="work-holiday-dot" aria-hidden="true"></i> Philippine holiday</span>
                        <a class="btn sm" href="<?= h(page_url('work-calendar', ['date' => $state['today']])) ?>#calendar-selected">Today</a>
                    </div>
                </div>
            </details>
        </div>
    </div>
    <div class="work-calendar-legend" aria-label="Calendar event types">
        <span><i class="work-calendar-key is-event" aria-hidden="true"></i> Company event</span>
        <span><i class="work-calendar-key is-important" aria-hidden="true"></i> Important event</span>
        <span><i class="work-calendar-key is-urgent" aria-hidden="true"></i> Urgent event</span>
        <span><i class="work-calendar-key is-leave" aria-hidden="true"></i> Approved leave</span>
        <span><i class="work-calendar-key is-assignment" aria-hidden="true"></i> Work assignment</span>
        <span><i class="work-calendar-key is-holiday" aria-hidden="true"></i> Philippine holiday</span>
        <span><i class="work-calendar-key is-no-work" aria-hidden="true"></i> No-work day</span>
    </div>
    <p class="work-calendar-scroll-note" aria-hidden="true">Swipe horizontally to see the full month.</p>
    <div class="table-wrap work-calendar-wrap" role="region" aria-label="<?= h($first->format('F Y') . ' work calendar. Scroll horizontally to view the whole month.') ?>" tabindex="0">
        <table class="data work-calendar" aria-label="<?= h($first->format('F Y') . ' work calendar') ?>">
            <thead><tr>
                <?php foreach ($weekdays as $weekday): ?>
                    <th scope="col"><?= h($weekday) ?></th>
                <?php endforeach; ?>
            </tr></thead>
            <tbody>
                <?php for ($week = $first->modify('-' . $first->format('w') . ' days'); $week <= $last; $week = $week->modify('+1 week')): // each row starts on a Sunday ?>
                    <tr>
                        <?php for ($offset = 0; $offset < 7; $offset++):
                            $date = $week->modify('+' . $offset . ' days');
                            $day = $date->format('Y-m-d');
                            $entries = $byDay[$day] ?? [];
                            ?>
                            <td class="<?= $day === $state['today'] ? 'work-calendar-today' : '' ?>"
                                <?= $date >= $first && $date <= $last
                                    ? 'tabindex="0" data-work-calendar-dialog="work-calendar-day-' . h($day) . '" aria-haspopup="dialog" aria-controls="work-calendar-day-' . h($day) . '" aria-label="' . h('View details for ' . $date->format('l, F j, Y') . ', ' . count($entries) . ' scheduled items') . '"'
                                    : '' ?>
                                <?= $day === $selectedDate ? 'id="calendar-selected"' : '' ?>>
                                <?php if ($date >= $first && $date <= $last): ?>
                                    <time datetime="<?= h($day) ?>"<?= $day === $state['today'] ? ' aria-current="date"' : '' ?>><?= h($date->format('j')) ?></time>
                                    <?php if ($entries): // On phones the day shows a dot per item instead of the items; tapping the day opens them. ?>
                                        <span class="work-calendar-dots" aria-hidden="true"><?php foreach (array_slice($entries, 0, 3) as $item): ?><i class="work-calendar-dot<?= isset($item['holiday']) ? ' work-calendar-holiday is-' . h($item['holiday']) : ' is-' . h($item['category'] ?? 'assignment') ?><?= !empty($item['importance']) && $item['importance'] !== 'normal' ? ' is-' . h($item['importance']) : '' ?><?= !empty($item['noWork']) ? ' is-no-work' : '' ?><?= !empty($item['done']) ? ' is-done' : '' ?>"></i><?php endforeach; ?><?php if (count($entries) > 3): ?><em>+<?= count($entries) - 3 ?></em><?php endif; ?></span>
                                    <?php endif; ?>
                                    <?php if ($entries): ?>
                                        <ul>
                                            <?php foreach (array_slice($entries, 0, $visibleCount) as $item): ?>
                                                <li class="work-calendar-item<?= isset($item['holiday']) ? ' work-calendar-holiday is-' . h($item['holiday']) : ' is-' . h($item['category'] ?? 'assignment') ?><?= !empty($item['importance']) && $item['importance'] !== 'normal' ? ' is-' . h($item['importance']) : '' ?><?= !empty($item['noWork']) ? ' is-no-work' : '' ?><?= !empty($item['done']) ? ' is-done' : '' ?>"
                                                    role="button" tabindex="0" data-work-calendar-entry="<?= h($item['detailDialogId']) ?>"
                                                    aria-haspopup="dialog" aria-controls="<?= h($item['detailDialogId']) ?>"
                                                    aria-label="<?= h('View details for ' . $item['label'] . (!empty($item['done']) ? ', done' : '')) ?>"
                                                    title="<?= h($item['tooltip'] ?? ($item['label'] . ' · ' . $item['detail'])) ?>">
                                                    <strong><?= h($item['label']) ?></strong><small><?= h($item['detail']) ?></small>
                                                </li>
                                            <?php endforeach; ?>
                                        </ul>
                                        <?php if (count($entries) > $visibleCount): ?>
                                            <span class="work-calendar-more" aria-hidden="true">+<?= count($entries) - $visibleCount ?> more</span>
                                        <?php endif; ?>
                                    <?php endif; ?>
                                <?php endif; ?>
                            </td>
                        <?php endfor; ?>
                    </tr>
                <?php endfor; ?>
            </tbody>
        </table>
    </div>
    <?php $agendaDays = array_filter($byDay, function ($entries, $day) use ($first, $last) { return $entries && $day >= $first->format('Y-m-d') && $day <= $last->format('Y-m-d'); }, ARRAY_FILTER_USE_BOTH); ksort($agendaDays); ?>
    <div class="work-calendar-agenda">
        <h4><?= h($first->format('F')) ?> schedule</h4>
        <?php if (!$agendaDays): ?><p class="muted work-calendar-agenda-empty">Nothing scheduled this month.</p><?php endif; ?>
        <?php $pastDays = count(array_filter(array_keys($agendaDays), function ($day) use ($state) { return $day < $state['today']; })); $shown = 0; ?>
        <?php if ($pastDays): // Days already over fold away, so the list starts at today. ?><details class="work-calendar-agenda-past"><summary>Earlier this month (<?= $pastDays ?> day<?= $pastDays === 1 ? '' : 's' ?>)</summary><div><?php endif; ?>
        <?php foreach ($agendaDays as $day => $entries): $date = new DateTimeImmutable($day); ?>
            <?php if ($pastDays && $day >= $state['today'] && $shown++ === 0): ?></div></details><?php endif; ?>
            <section class="work-calendar-agenda-day<?= $day === $state['today'] ? ' is-today' : '' ?><?= $day < $state['today'] ? ' is-past' : '' ?>"<?= $day === $state['today'] ? ' id="calendar-agenda-today"' : '' ?>>
                <time datetime="<?= h($day) ?>"><strong><?= h($date->format('j')) ?></strong><span><?= h($day === $state['today'] ? 'Today' : $date->format('D')) ?></span></time>
                <ul>
                    <?php foreach ($entries as $item): ?>
                        <li class="work-calendar-agenda-item<?= isset($item['holiday']) ? ' work-calendar-holiday is-' . h($item['holiday']) : ' is-' . h($item['category'] ?? 'assignment') ?><?= !empty($item['importance']) && $item['importance'] !== 'normal' ? ' is-' . h($item['importance']) : '' ?><?= !empty($item['noWork']) ? ' is-no-work' : '' ?><?= !empty($item['done']) ? ' is-done' : '' ?>" role="button" tabindex="0" data-work-calendar-entry="<?= h($item['detailDialogId']) ?>" aria-haspopup="dialog" aria-controls="<?= h($item['detailDialogId']) ?>">
                            <strong><?= h($item['label']) ?></strong><small><?= h($item['detail']) ?></small>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </section>
        <?php endforeach; ?>
        <?php if ($pastDays && !$shown): ?></div></details><p class="muted work-calendar-agenda-empty">Nothing else scheduled this month.</p><?php endif; ?>
    </div>
</section>
<?php for ($date = $first; $date <= $last; $date = $date->modify('+1 day')):
    $day = $date->format('Y-m-d');
    $entries = $byDay[$day] ?? [];
    ?>
    <dialog class="modal sign-out-dialog wide work-calendar-day" id="work-calendar-day-<?= h($day) ?>" aria-labelledby="work-calendar-title-<?= h($day) ?>">
        <div class="modal-head">
            <div>
                <span class="work-calendar-dialog-kicker">DAY SCHEDULE</span>
                <h2 id="work-calendar-title-<?= h($day) ?>"><?= h((new DateTimeImmutable($day))->format('l, F j, Y')) ?></h2>
            </div>
            <form method="dialog"><button type="submit" class="sq" aria-label="Close"><?= icon('x', 14) ?></button></form>
        </div>
        <div class="modal-body">
            <?php if ($entries): ?>
                <ul>
                    <?php foreach ($entries as $item): ?>
                        <li class="work-calendar-day-entry<?= isset($item['holiday']) ? ' work-calendar-holiday is-' . h($item['holiday']) : ' is-' . h($item['category'] ?? 'assignment') ?><?= !empty($item['importance']) && $item['importance'] !== 'normal' ? ' is-' . h($item['importance']) : '' ?><?= !empty($item['noWork']) ? ' is-no-work' : '' ?><?= !empty($item['done']) ? ' is-done' : '' ?>"<?= !empty($item['detailDialogId'])
                            ? ' role="button" tabindex="0" data-work-calendar-entry="' . h($item['detailDialogId']) . '" aria-haspopup="dialog" aria-controls="' . h($item['detailDialogId']) . '" aria-label="' . h('View details for ' . $item['label'] . (!empty($item['done']) ? ', done' : '')) . '"'
                            : '' ?>>
                            <strong><?= h($item['label']) ?></strong>
                            <?php if (!empty($item['detail'])): ?><small><?= h($item['detail']) ?></small><?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php else: ?>
                <div class="work-calendar-empty-day">
                    <span class="work-calendar-empty-icon" aria-hidden="true"><?= icon('calendar', 18) ?></span>
                    <div><strong>Nothing scheduled</strong><p>No calendar activity or approved leave is planned for this day.</p></div>
                </div>
            <?php endif; ?>
        </div>
        <?php if ($isAdmin): ?>
            <div class="modal-foot work-calendar-day-actions">
                <button type="button" class="btn primary" data-open-work-calendar-event data-event-date="<?= h($day) ?>"><?= icon('plus', 14) ?> Add event</button>
            </div>
        <?php endif; ?>
    </dialog>
<?php endfor; ?>
<?php foreach ($entryDetails as $detailId => $entryDetail): ?>
    <dialog class="modal sign-out-dialog wide work-calendar-entry-detail" id="<?= h($detailId) ?>" aria-labelledby="<?= h($detailId) ?>-title">
        <div class="modal-head">
            <div><h2 id="<?= h($detailId) ?>-title"><?= h($entryDetail['heading']) ?></h2><p><?= h($entryDetail['name']) ?></p></div>
            <button type="button" class="icon-btn" data-close-work-calendar-entry aria-label="Close">×</button>
        </div>
        <div class="modal-body">
            <dl class="work-calendar-entry-facts">
                <?php foreach ($entryDetail['facts'] as $fact): ?>
                    <div><dt><?= h($fact['label']) ?></dt><dd><?= h($fact['value']) ?></dd></div>
                <?php endforeach; ?>
            </dl>
            <?php if ($isAdmin && $entryDetail['notes'] !== ''): ?>
                <section class="work-calendar-entry-notes">
                    <h3>Notes</h3>
                    <p><?= nl2br(h($entryDetail['notes'])) ?></p>
                </section>
            <?php endif; ?>
        </div>
        <?php if ($isAdmin && !empty($entryDetail['source'])): ?>
            <p class="muted work-calendar-entry-source">Added by a Special Order. To change it, edit the Special Order.</p>
        <?php endif; ?>
        <div class="modal-foot work-calendar-entry-actions">
            <?php if ($isAdmin && !empty($entryDetail['event'])): ?>
                <?php post_form('event.delete', ['id' => $entryDetail['event']['id']], true); ?>
                    <button type="submit" class="btn danger" data-delete-work-calendar-event>Delete</button>
                </form>
                <button type="button" class="btn" data-edit-work-calendar-event="<?= h(json_encode($entryDetail['event'])) ?>">Edit</button>
                <?php post_form('event.done', ['id' => $entryDetail['event']['id'], 'done' => $entryDetail['done'] ? '' : '1'], true); ?>
                    <button type="submit" class="btn<?= $entryDetail['done'] ? '' : ' primary' ?>"><?= $entryDetail['done'] ? 'Mark as not done' : icon('check', 14) . ' Mark as done' ?></button>
                </form>
            <?php endif; ?>
            <form method="dialog"><button type="submit" class="btn" autofocus>Close</button></form>
        </div>
    </dialog>
<?php endforeach; ?>
<?php if ($isAdmin): ?>
    <dialog class="schedule-event-modal work-calendar-event-modal" id="work-calendar-event-modal" aria-labelledby="work-calendar-event-title">
        <?php post_form('event.save'); hidden_inputs(['_shared_form' => 'event.save', 'id' => (string) ($eventFormValues['id'] ?? '')]); ?>
        <div class="modal-head">
            <div><h2 id="work-calendar-event-title"><?= !empty($eventFormValues['id']) ? 'Edit company event' : 'Add company event' ?></h2><p id="work-calendar-event-date"></p></div>
            <button class="icon-btn" type="button" data-close-work-calendar-event aria-label="Close">×</button>
        </div>
        <div class="modal-body">
            <?php if ($eventGeneralError !== ''): ?><p class="form-error" role="alert"><?= h($eventGeneralError) ?></p><?php endif; ?>
            <div class="form-grid">
                <?php
                field('date', 'Event date', $eventFormValues['date'] ?? ($selectedDate ?: $state['today']), 'date', true, $eventErrorField === 'date' ? $eventErrorMessage : '');
                field('title', 'Event title', $eventFormValues['title'] ?? '', 'text', true, $eventErrorField === 'title' ? $eventErrorMessage : '', ['maxlength' => 160]);
                ?>
                <div class="full"><?php field('detail', 'Details', $eventFormValues['detail'] ?? '', 'text', false, $eventErrorField === 'detail' ? $eventErrorMessage : '', ['maxlength' => 255]); ?></div>
                <?php
                field('start', 'Start time', $eventFormValues['start'] ?? '', 'time', true, $eventErrorField === 'start' ? $eventErrorMessage : '');
                field('end', 'End time', $eventFormValues['end'] ?? '', 'time', true, $eventErrorField === 'end' ? $eventErrorMessage : '');
                event_no_work_field($state, (string) ($eventFormValues['noWork'] ?? ''));
                ?>
                <?php $chosenImportance = isset(EVENT_IMPORTANCE[$eventFormValues['importance'] ?? '']) ? $eventFormValues['importance'] : 'normal'; ?>
                <fieldset class="full event-importance">
                    <legend>Importance</legend>
                    <div class="event-importance-options">
                        <?php foreach (EVENT_IMPORTANCE as $value => $label): ?>
                            <label class="event-importance-option is-<?= h($value) ?>"><input type="radio" name="importance" value="<?= h($value) ?>"<?= $value === $chosenImportance ? ' checked' : '' ?>><i aria-hidden="true"></i><?= h($label) ?></label>
                        <?php endforeach; ?>
                    </div>
                </fieldset>
            </div>
        </div>
        <div class="modal-foot">
            <button class="btn" type="button" data-close-work-calendar-event>Cancel</button>
            <?php end_form('Save event'); ?>
        </div>
    </dialog>
<?php endif; ?>
<script>
document.querySelectorAll('[data-work-calendar-dialog]').forEach(function (button) {
    var dialog = document.getElementById(button.dataset.workCalendarDialog);
    function openDay() {
        if (dialog && !dialog.open) dialog.showModal();
    }
    button.addEventListener('click', openDay);
    button.addEventListener('keydown', function (event) {
        if (event.key === 'Enter' || event.key === ' ') {
            event.preventDefault();
            openDay();
        }
    });
});
document.querySelectorAll('[data-work-calendar-entry]').forEach(function (entry) {
    var dialog = document.getElementById(entry.dataset.workCalendarEntry);
    function openDetails() {
        if (dialog && !dialog.open) dialog.showModal();
    }
    entry.addEventListener('click', function (event) {
        event.stopPropagation();
        openDetails();
    });
    entry.addEventListener('keydown', function (event) {
        if (event.key === 'Enter' || event.key === ' ') {
            event.preventDefault();
            event.stopPropagation();
            openDetails();
        }
    });
});
document.querySelectorAll('[data-close-work-calendar-entry]').forEach(function (button) {
    button.addEventListener('click', function () { button.closest('dialog').close(); });
});
<?php if ($isAdmin): ?>
(function () {
    var eventModal = document.getElementById('work-calendar-event-modal');
    var eventForm = eventModal.querySelector('form');
    var eventDate = eventForm.elements.namedItem('date');
    var eventDateLabel = document.getElementById('work-calendar-event-date');
    var eventStart = eventForm.elements.namedItem('start');
    var eventEnd = eventForm.elements.namedItem('end');

    function setEventDate(date) {
        eventDate.value = date;
        eventEnd.setCustomValidity('');
        eventDateLabel.textContent = date
            ? new Date(date + 'T12:00:00').toLocaleDateString('en-US', {
                weekday: 'long', month: 'long', day: 'numeric', year: 'numeric'
            })
            : 'Select a valid event date';
    }

    setEventDate(eventDate.value);
    eventDate.addEventListener('change', function () { setEventDate(eventDate.value); });
    var eventHeading = document.getElementById('work-calendar-event-title');
    var eventId = eventForm.elements.namedItem('id');
    // One form adds and edits events: Edit fills it with the event, Add empties it.
    function fillEvent(values) {
        eventId.value = values.id || '';
        eventHeading.textContent = values.id ? 'Edit company event' : 'Add company event';
        eventForm.elements.namedItem('title').value = values.title || '';
        eventForm.elements.namedItem('detail').value = values.detail || '';
        eventStart.value = values.start || '';
        eventEnd.value = values.end || '';
        var level = eventForm.querySelector('input[name="importance"][value="' + (values.importance || 'normal') + '"]');
        if (level) level.checked = true;
        eventForm.elements.namedItem('noWork').value = values.noWork || '';
        setEventDate(values.date);
    }
    document.querySelectorAll('[data-edit-work-calendar-event]').forEach(function (button) {
        button.addEventListener('click', function () {
            fillEvent(JSON.parse(button.dataset.editWorkCalendarEvent));
            button.closest('dialog').close();
            eventModal.showModal();
        });
    });
    document.querySelectorAll('[data-delete-work-calendar-event]').forEach(function (button) {
        button.form.addEventListener('submit', function (event) {
            if (!window.confirm('Delete this event from the calendar? This can’t be undone.')) event.preventDefault();
        });
    });
    document.querySelectorAll('[data-open-work-calendar-event]').forEach(function (button) {
        button.addEventListener('click', function () {
            if (eventId.value) fillEvent({ date: button.dataset.eventDate }); // after an edit, start empty
            setEventDate(button.dataset.eventDate);
            button.closest('dialog').close();
            eventModal.showModal();
        });
    });
    eventModal.querySelectorAll('[data-close-work-calendar-event]').forEach(function (button) {
        button.addEventListener('click', function () { eventModal.close(); });
    });
    eventForm.addEventListener('submit', function (event) {
        eventEnd.setCustomValidity('');
        if (eventStart.value && eventEnd.value && eventEnd.valueAsNumber <= eventStart.valueAsNumber) {
            event.preventDefault();
            eventEnd.setCustomValidity('End time must be after start time.');
            eventEnd.reportValidity();
        }
    });
    [eventStart, eventEnd].forEach(function (input) {
        input.addEventListener('input', function () { eventEnd.setCustomValidity(''); });
    });
    eventModal.addEventListener('click', function (event) {
        if (event.target === eventModal) eventModal.close();
    });
    eventModal.addEventListener('cancel', function (event) {
        event.preventDefault();
        eventModal.close();
    });
    if (<?= $eventFormError ? 'true' : 'false' ?>) {
        eventModal.showModal();
        eventModal.querySelector('[aria-invalid="true"]')?.focus();
    }
}());
<?php endif; ?>
</script>
