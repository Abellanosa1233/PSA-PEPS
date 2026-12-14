<?php
/* Attendance calendar: a month at a glance.
   HR: everyone (each day counts who was present, late, absent, on leave or on official business; a day opens that
   day's register) or one employee. Employees: their own month only. One employee's days show their status and
   times, taken from the DTR (dtr_card), so scanner times, corrections and HR edits all show as on the DTR; a day
   opens the DTR for that half of the month (where HR can edit it). Holidays come from the work calendar's list. */

$isAdmin = is_admin($user);
$today = $state['today'];
$people = array_column($state['employees'], null, 'id');
$month = (string) ($_GET['month'] ?? substr($today, 0, 7));
if (!preg_match('/^[1-9]\d{3}-(0[1-9]|1[0-2])$/D', $month)) $month = substr($today, 0, 7);
$first = new DateTimeImmutable($month . '-01');
$last = $first->modify('last day of this month');
$choice = $isAdmin ? (string) ($_GET['emp'] ?? 'all') : (string) $user['employeeId'];
if ($choice !== 'all' && !isset($people[(int) $choice])) $choice = 'all';
if (!$isAdmin && $choice === 'all') $choice = (string) $user['employeeId'];
$single = $choice !== 'all' ? $people[(int) $choice] : null;
$employed = function (array $p) use ($first, $last): bool {
    return $p['startDate'] <= $last->format('Y-m-d') && (!$p['endDate'] || $p['endDate'] >= $first->format('Y-m-d'))
        && ($p['status'] === 'Active' || $p['endDate']);
};

$holidayYears = require __DIR__ . '/../../api/lib/philippine-holidays.php';
$holidays = [];
foreach ($holidayYears[$first->format('Y')] ?? [] as $md => [$name, $type]) {
    if ($type !== 'working' && substr($md, 0, 2) === $first->format('m')) $holidays[$first->format('Y-') . $md] = $name; // a working day isn't a day off
}

/* One day of one employee's DTR, as the calendar shows it: [status, label, times]. */
$dayStatus = function (array $row, array $p) use ($today): array {
    $s = $row['slots'];
    $arrive = $s['amIn'] ?? $s['pmIn'];
    $leave = $s['otOut'] ?? $s['pmOut'] ?? $s['amOut'];
    $times = $arrive !== null ? date('g:i A', strtotime($arrive)) . ($leave !== null && $leave !== $arrive ? ' – ' . date('g:i A', strtotime($leave)) : '') : '';
    $outside = $row['date'] < $p['startDate'] || ($p['endDate'] && $row['date'] > $p['endDate']);
    if ($outside) return ['outside', '', ''];
    if ($arrive !== null || $leave !== null) {
        $half = $row['halfOff']['part'] ?? ''; // no duty in that half, so nobody is late for it
        $late = $row['dayOff'] === null && (($half !== 'am' && $s['amIn'] !== null && $s['amIn'] >= ATTENDANCE_AM_LATE) || ($half !== 'pm' && $s['amIn'] === null && $s['pmIn'] !== null && $s['pmIn'] >= ATTENDANCE_PM_LATE));
        if ($row['date'] < $today && ($leave === null || $leave === $arrive)) return ['incomplete', 'No time-out', $times];
        if ($row['early']) return [$late ? 'late' : 'early', $late ? 'Late · left early' : 'Left early', $times]; // timed out during duty hours
        return [$late ? 'late' : 'present', $late ? 'Late' : 'On time', $times];
    }
    if ($row['kind'] === 'leave') return ['leave', $row['note'], ''];
    if ($row['kind'] === 'no_work') return ['nowork', $row['note'], ''];
    if ($row['kind'] === 'holiday') return ['holiday', $row['note'], ''];
    if ($row['kind'] !== '') return ['order', $row['note'], ''];
    if ($row['weekend']) return ['weekend', '', ''];
    if ($row['note'] === 'Remote work') return ['remote', 'Remote work', ''];
    if ($row['date'] > $today) return ['future', '', ''];
    if ($row['date'] === $today) return ['pending', 'No time-in yet', ''];
    return ['absent', 'Absent', ''];
};

$cards = [];
foreach ($single ? [$single] : array_filter($people, $employed) as $p) $cards[(int) $p['id']] = dtr_card($p, $first, $last, $today);

// Per day: the employee's status, or (everyone) how many people had each status.
$days = [];
$totals = ['present' => 0, 'late' => 0, 'early' => 0, 'incomplete' => 0, 'absent' => 0, 'leave' => 0, 'order' => 0];
foreach ($cards as $id => $card) {
    foreach ($card['rows'] as $row) {
        [$status, $label, $times] = $dayStatus($row, $people[$id]);
        if ($single) $days[$row['date']] = ['status' => $status, 'label' => $label, 'times' => $times, 'hours' => $row['total'], 'early' => $row['early'], 'edited' => $row['edited'] !== null];
        else $days[$row['date']][$status] = ($days[$row['date']][$status] ?? 0) + 1;
        if (isset($totals[$status])) $totals[$status]++;
    }
}
$worked = $single ? $cards[(int) $single['id']]['totals']['regular'] + $cards[(int) $single['id']]['totals']['overtime'] : 0;

$query = $isAdmin ? ['emp' => $choice] : [];
$names = ['present' => 'On time', 'late' => 'Late', 'early' => 'Left early', 'incomplete' => 'No time-out', 'absent' => 'Absent', 'leave' => 'On leave', 'order' => 'Official business'];
$weekdays = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat']; // weeks start on Sunday, like the work calendar
$lead = (int) $first->format('w');
$dtrLink = function (string $date) use ($single): string {
    return page_url('dtr', ['emp' => (int) $single['id'], 'month' => substr($date, 0, 7), 'half' => (int) substr($date, 8, 2) <= 15 ? 'first' : 'second']);
};
?>
<div class="attendance-calendar-page">
<header class="page-head">
    <div>
        <h1>Attendance calendar</h1>
        <p><?= $isAdmin ? 'See a month of attendance at a glance: for everyone, or for one person.' : 'Your attendance for the month, day by day.' ?></p>
    </div>
    <div class="actions">
        <a class="btn" href="<?= h(page_url($isAdmin ? 'attendance' : 'my-attendance')) ?>"><?= icon('clock') ?> <?= $isAdmin ? 'Daily register' : 'My attendance' ?></a>
        <?php if ($single): ?><a class="btn" href="<?= h(page_url('dtr', ['emp' => (int) $single['id'], 'month' => $month, 'half' => 'month'])) ?>"><?= icon('file') ?> <?= $isAdmin ? 'Month’s DTR' : 'My DTR' ?></a><?php endif; ?>
    </div>
</header>

<section class="card att-cal">
    <div class="att-cal-bar">
        <div class="att-cal-month" role="group" aria-label="Month">
            <a class="btn sq" href="<?= h(page_url('attendance-calendar', ['month' => $first->modify('-1 month')->format('Y-m')] + $query)) ?>" aria-label="Previous month"><?= icon('chevLeft') ?></a>
            <h2><?= h($first->format('F Y')) ?></h2>
            <a class="btn sq" href="<?= h(page_url('attendance-calendar', ['month' => $first->modify('+1 month')->format('Y-m')] + $query)) ?>" aria-label="Next month"><?= icon('chevRight') ?></a>
            <?php if ($month !== substr($today, 0, 7)): ?><a class="btn" href="<?= h(page_url('attendance-calendar', $query)) ?>">This month</a><?php endif; ?>
        </div>
        <?php if ($isAdmin): ?>
            <form class="att-cal-who" method="get" action="<?= h(page_url('attendance-calendar')) ?>">
                <input type="hidden" name="month" value="<?= h($month) ?>">
                <label for="att-cal-emp">Show</label>
                <select class="input" id="att-cal-emp" name="emp" onchange="this.form.submit()">
                    <option value="all"<?= $choice === 'all' ? ' selected' : '' ?>>Everyone</option>
                    <?php $sorted = $people; uasort($sorted, function ($a, $b) { return strcasecmp(employee_name($a), employee_name($b)); });
                    foreach ($sorted as $p): if (!$employed($p)) continue; ?>
                        <option value="<?= (int) $p['id'] ?>"<?= $choice === (string) $p['id'] ? ' selected' : '' ?>><?= h(employee_name($p)) ?></option>
                    <?php endforeach; ?>
                </select>
                <noscript><button class="btn">Show</button></noscript>
            </form>
        <?php endif; ?>
    </div>

    <dl class="att-cal-totals" aria-label="<?= h($first->format('F') . ' totals') ?>">
        <?php foreach ($names as $key => $name): ?>
            <div class="is-<?= h($key) ?>"><dt><?= h($name) ?></dt><dd><?= (int) $totals[$key] ?></dd></div>
        <?php endforeach; ?>
        <?php if ($single): ?><div><dt>Hours worked</dt><dd><?= h(sprintf('%d:%02d', intdiv($worked, 60), $worked % 60)) ?></dd></div><?php endif; ?>
    </dl>
    <div class="att-cal-legend" aria-label="What the colours mean">
        <?php foreach (['present' => 'On time', 'late' => 'Late or no time-out', 'absent' => 'Absent or left early', 'leave' => 'On leave', 'order' => 'Work assignment (Special or Travel Order)', 'holiday' => 'Philippine holiday', 'nowork' => 'No-work day'] as $key => $name): ?>
            <span class="is-<?= $key ?>"><i aria-hidden="true"></i> <?= h($name) ?></span>
        <?php endforeach; ?>
    </div>
    <p class="att-cal-note"><?= $single
        ? ($isAdmin ? 'Days count once each. Select a day to open its DTR, where you can edit it.' : 'Select a day to open your DTR. Something wrong? Request a correction from My attendance.')
        : 'Each total counts person-days. Select a day to open its daily register.' ?></p>

    <div class="att-cal-grid<?= $single ? ' is-single' : '' ?>" role="table" aria-label="<?= h(($single ? employee_name($single) : 'Everyone') . ', ' . $first->format('F Y')) ?>">
        <div class="att-cal-head" role="row"><?php foreach ($weekdays as $w): ?><span role="columnheader"><?= $w ?></span><?php endforeach; ?></div>
        <div class="att-cal-days" role="rowgroup">
        <?php for ($i = 0; $i < $lead; $i++): ?><span class="att-cal-blank" aria-hidden="true"></span><?php endfor; ?>
        <?php for ($d = $first; $d <= $last; $d = $d->modify('+1 day')):
            $date = $d->format('Y-m-d');
            $info = $days[$date] ?? [];
            $holiday = $holidays[$date] ?? '';
            $off = dtr_day_off($date);
            $noWork = ($off['kind'] ?? '') === 'no_work' ? $off['name'] : '';
            $half = dtr_half_off($date);
            if ($half) $noWork = ($half['part'] === 'am' ? 'Morning: ' : 'Afternoon: ') . $half['name'];
            $classes = ['att-cal-day'];
            if ((int) $d->format('N') >= 6) $classes[] = 'is-weekend';
            if ($date === $today) $classes[] = 'is-today';
            if ($date > $today) $classes[] = 'is-future';
            if ($single) $classes[] = 'is-' . $info['status'];
            $href = '';
            if ($single && !in_array($info['status'], ['outside'], true)) $href = $dtrLink($date);
            elseif (!$single && $isAdmin && $date <= $today) $href = page_url('attendance', ['date' => $date]);
            $tag = $href !== '' ? 'a' : 'div';
        ?>
            <<?= $tag ?> class="<?= h(implode(' ', $classes)) ?>" role="cell"<?= $href !== '' ? ' href="' . h($href) . '"' : '' ?> aria-label="<?= h($d->format('l, F j')) ?>">
                <span class="att-cal-date"><span class="att-cal-dow"><?= $d->format('D') ?></span><span class="att-cal-num"><?= $d->format('j') ?></span><?php if ($date === $today): ?><em>Today</em><?php endif; ?></span>
                <?php if ($noWork !== '' && (!$single || $info['status'] !== 'nowork')): ?><span class="att-cal-holiday is-nowork" title="<?= h($noWork) ?>"><?= h($noWork) ?></span><?php endif; ?>
                <?php if ($holiday !== '' && (!$single || $info['status'] !== 'holiday')): ?><span class="att-cal-holiday" title="<?= h($holiday) ?>"><?= h($holiday) ?></span><?php endif; ?>
                <?php if ($single): ?>
                    <?php if ($info['label'] !== ''): ?><span class="att-cal-status" title="<?= h($info['label']) ?>"><?= h($info['label']) ?></span><?php endif; ?>
                    <?php if ($info['times'] !== ''): ?><span class="att-cal-times<?= $info['early'] ? ' attendance-early-out' : '' ?>"><?= h($info['times']) ?></span><?php if ($info['hours'] !== ''): [$hh, $mm] = explode(':', $info['hours']); ?><span class="att-cal-times"><?= (int) $hh ?>h <?= $mm ?>m worked</span><?php endif; ?><?php endif; ?>
                    <?php if ($info['edited']): ?><span class="att-cal-edited">Edited by HR</span><?php endif; ?>
                <?php else: ?>
                    <?php if (array_diff_key($info, ['weekend' => 1, 'future' => 1, 'outside' => 1, 'holiday' => 1, 'nowork' => 1, 'remote' => 1])): ?>
                        <ul class="att-cal-counts">
                            <?php foreach ($names + ['pending' => 'Not in yet'] as $key => $name): if (empty($info[$key])) continue; ?>
                                <li class="is-<?= h($key) ?>"><b><?= (int) $info[$key] ?></b> <?= h($name) ?></li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                <?php endif; ?>
            </<?= $tag ?>>
        <?php endfor; ?>
        </div>
    </div>
</section>
</div>
