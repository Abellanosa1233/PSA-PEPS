<?php
declare(strict_types=1);

/* Printable Daily Time Record in the Civil Service Form No. 48 layout: A.M./P.M. arrival and
   departure and undertime per day. Leave and Special/Travel Order days show the leave or order
   instead of times, since the employee was not in the office.
   Employees can only open their own; HR can open anyone's, or every active employee. */

$isAdmin = is_admin($user);
$people = array_column($state['employees'], null, 'id');
[$month, $half, $from, $to] = dtr_period((string) ($_GET['month'] ?? date('Y-m')), (string) ($_GET['half'] ?? ((int) date('j') <= 15 ? 'first' : 'second')));
$department = $isAdmin ? (string) ($_GET['department'] ?? '') : '';
$choice = $isAdmin ? (string) ($_GET['emp'] ?? '') : (string) $user['employeeId'];

$selected = [];
if ($choice === 'all') {
    foreach ($people as $p) {
        $employed = $p['startDate'] <= $to->format('Y-m-d') && (!$p['endDate'] || $p['endDate'] >= $from->format('Y-m-d'));
        if ($employed && ($p['status'] === 'Active' || $p['endDate']) && ($department === '' || $p['department'] === $department)) $selected[] = $p;
    }
} elseif (isset($people[(int) $choice])) {
    $selected[] = $people[(int) $choice];
}

// One CS Form 48 per employee (it lists days 1–31; days outside the chosen period stay blank), two per sheet.
$cards = [];
foreach ($selected as $p) $cards[] = dtr_card($p, $from, $to, $state['today']);
$sheets = array_chunk($cards, 2);
$monthDays = (int) $from->format('t');
$monthLabel = mb_strtoupper($half === 'month' ? $from->format('F Y') : $from->format('F j') . '–' . $to->format('j, Y'));
$officeHours = dtr_clock24($state['settings']['workStart'] ?? '08:00') . ' – ' . dtr_clock24($state['settings']['workEnd'] ?? '17:00'); // 24-hour, like the biometric log
$inCharge = special_order_plain_text((string) (special_order_defaults()['signatoryName'] ?? '')); // the SO editor stores it as formatted text
$utSplit = function (int $minutes): array { return $minutes > 0 ? [(string) intdiv($minutes, 60), (string) ($minutes % 60)] : ['', '']; };
$periodLabel = $from->format('F j') . '–' . $to->format('j, Y');
$titleWho = count($selected) === 1 ? employee_name($selected[0]) : (count($selected) . ' employees');
$back = $isAdmin ? ($choice !== '' && $choice !== 'all' ? page_url('employees', ['id' => (int) $choice]) : page_url('attendance')) : page_url('my-attendance');
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= $selected ? 'DTR · ' . h($titleWho) . ' · ' . h($periodLabel) : 'Daily Time Record · HRMS' ?></title>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&amp;display=swap">
<style>
  /* Paper look: printed in black on white whatever the app theme. */
  :root { --ink: #111; --rule: #222; --soft: #6b6b6b; --paper: #fff; --desk: #eef2f7; --accent: #0038a8; --line: #d7e1ee; --ui-text: #172b46; }
  * { box-sizing: border-box; }
  body { margin: 0; background: var(--desk); color: var(--ink); font: 12px/1.35 "Inter", "Segoe UI", Arial, sans-serif; }
  .toolbar { position: sticky; top: 0; z-index: 2; background: #fff; border-bottom: 1px solid var(--line); color: var(--ui-text); }
  .toolbar-inner { max-width: 1320px; margin: auto; padding: 16px 24px; display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center; gap: 14px 24px; }
  .toolbar-title, .toolbar-actions, .toolbar-filters { display: flex; align-items: center; gap: 10px; }
  .toolbar-title img { flex: none; }
  .toolbar h1 { font-size: clamp(17px, 2vw, 22px); line-height: 1.2; margin: 0; }
  .toolbar-title p { margin: 4px 0 0; color: #52647a; overflow-wrap: anywhere; }
  .toolbar-filters { flex-wrap: wrap; align-items: end; }
  .toolbar label { display: flex; flex-direction: column; gap: 4px; min-width: 0; font-size: 12px; font-weight: 600; }
  .toolbar select, .toolbar input, .toolbar .btn { min-height: 38px; border: 1px solid var(--line); border-radius: 8px; background: #fff; color: var(--ui-text); font: inherit; }
  .toolbar select, .toolbar input { max-width: min(260px, 100%); padding: 0 10px; }
  .toolbar .btn { display: inline-flex; align-items: center; justify-content: center; gap: 7px; padding: 0 14px; font-size: 13px; font-weight: 600; text-decoration: none; cursor: pointer; }
  .toolbar .btn:hover { background: #f2f6fc; }
  .toolbar .btn.primary { background: var(--accent); border-color: var(--accent); color: #fff; }
  .toolbar .btn.primary:hover { background: #002b82; }
  .toolbar :focus-visible { outline: 2px solid var(--accent); outline-offset: 2px; }
  .sheets { display: flex; flex-direction: column; align-items: center; gap: 28px; padding: 28px 16px 48px; }
  .sheet { display: flex; gap: 10mm; justify-content: center; flex-wrap: wrap; }
  .empty { background: #fff; padding: 24px; border-radius: 8px; max-width: 520px; text-align: center; }

  /* Civil Service Form No. 48 */
  .card { width: 92mm; background: var(--paper); padding: 6mm 6mm 5mm; box-shadow: 0 1px 3px rgba(0,0,0,.15); font: 9pt/1.3 Arial, Helvetica, sans-serif; color: var(--ink); }
  .form-no { font-style: italic; font-size: 7.6pt; color: #333; }
  .form-title { text-align: center; font-weight: 700; font-size: 12pt; letter-spacing: .02em; margin: 2.5mm 0 0; }
  .form-orn { text-align: center; font-size: 7pt; color: #444; margin-bottom: 3mm; }
  .form-name { text-align: center; font-weight: 700; font-size: 10pt; border-bottom: 1px solid var(--rule); padding-bottom: .5mm; margin-top: 2mm; min-height: 5mm; }
  .form-cap { text-align: center; font-size: 7.6pt; margin-top: .3mm; }
  .form-line { display: grid; grid-template-columns: auto 1fr; gap: 2mm; align-items: end; margin-top: 2.2mm; font-style: italic; font-size: 8pt; }
  .form-line b { font-weight: 400; border-bottom: 1px solid var(--rule); text-align: center; padding: 0 1mm; }
  .form-hours { display: grid; grid-template-columns: 1fr auto 34mm; gap: .6mm 2mm; align-items: end; margin-top: 1.4mm; font-style: italic; font-size: 8pt; }
  .form-hours .lbl { grid-row: span 2; text-align: center; line-height: 1.25; }
  .form-hours .k { text-align: right; }
  .form-hours b { font-weight: 400; font-style: normal; border-bottom: 1px solid var(--rule); text-align: center; min-height: 4mm; }
  .days { border-collapse: collapse; width: 100%; margin-top: 3mm; font-size: 8.6pt; font-variant-numeric: tabular-nums; table-layout: fixed; }
  .days th, .days td { border: 1px solid var(--rule); text-align: center; padding: 0 .5mm; }
  .days th { font-size: 7.6pt; font-weight: 700; line-height: 1.1; height: 4.6mm; }
  .days th.grp { font-size: 8.4pt; }
  .days td { height: 4.75mm; }
  .days td.d, .days th.d { width: 8mm; font-weight: 700; }
  .days td.note { font-size: 8pt; letter-spacing: .01em; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
  .days tr.am-pm td:nth-child(3) { border-right-width: 1.5px; }
  .days tfoot td { height: 5.2mm; font-weight: 700; }
  .days tfoot td.lbl { text-align: right; padding-right: 2mm; font-weight: 400; }
  .cert { font-style: italic; font-size: 7.6pt; line-height: 1.3; margin: 3mm 0 0; }
  .sig-line { border-bottom: 1px solid var(--rule); height: 9mm; }
  .verified { font-style: italic; font-size: 7.6pt; margin-top: 1.2mm; }
  .in-charge { text-align: center; font-weight: 700; font-size: 9pt; border-bottom: 1px solid var(--rule); margin-top: 7mm; padding-bottom: .4mm; min-height: 5mm; }
  .in-charge-cap { text-align: center; font-style: italic; font-size: 7.6pt; margin-top: .3mm; }

  @media screen {
    .sheet { width: 100%; gap: 24px; }
    .card { width: min(100%, 470px); padding: clamp(16px, 3vw, 28px); border: 1px solid var(--line); border-radius: 10px; box-shadow: 0 12px 32px rgba(25, 46, 77, .10); font-size: 13px; }
    .form-title { font-size: 19px; }
    .form-name { font-size: 15px; }
    .days { font-size: 13px; }
    .days th { font-size: 11px; height: 22px; }
    .days th.grp { font-size: 12px; }
    .days td { height: 24px; }
    .days td.note { font-size: 12px; }
  }
  @media screen and (max-width: 760px) {
    .toolbar { position: static; }
    .toolbar-inner { padding: 14px 16px; }
    .toolbar-filters { order: 1; width: 100%; }
  }
  @page { size: A4 portrait; margin: 10mm; }
  @media print {
    body { background: #fff; }
    .toolbar, .no-print { display: none !important; }
    .sheets { padding: 0; gap: 0; display: block; }
    .sheet { break-after: page; page-break-after: always; flex-wrap: nowrap; }
    .sheet:last-child { break-after: auto; page-break-after: auto; }
    .card { box-shadow: none; }
  }
</style>
</head>
<body>
<header class="toolbar">
<div class="toolbar-inner">
    <div class="toolbar-title">
        <img src="assets/psa-logo.svg" alt="" width="38" height="38">
        <div><h1>Daily Time Record</h1><?php if ($cards): ?><p><?= h($titleWho . ' · ' . $periodLabel) ?></p><?php endif; ?></div>
    </div>
    <form class="toolbar-filters" method="get" action="<?= h(page_url('dtr')) ?>">
    <?php if ($isAdmin): ?>
        <label>Employee
            <select name="emp" required>
                <option value="">Choose…</option>
                <option value="all"<?= $choice === 'all' ? ' selected' : '' ?>>All employees</option>
                <?php foreach ($people as $p): if ($p['status'] !== 'Active') continue; ?>
                    <option value="<?= (int) $p['id'] ?>"<?= (string) $p['id'] === $choice ? ' selected' : '' ?>><?= h(employee_name($p) . ' · ' . $p['department']) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label>Department (for All employees)
            <select name="department">
                <option value="">All departments</option>
                <?php foreach (DEPARTMENTS as $dep): ?><option<?= $dep === $department ? ' selected' : '' ?>><?= h($dep) ?></option><?php endforeach; ?>
            </select>
        </label>
    <?php endif; ?>
    <label>Month <input type="month" name="month" value="<?= h($month) ?>" required></label>
    <label>Period
        <select name="half">
            <option value="first"<?= $half === 'first' ? ' selected' : '' ?>>1st–15th</option>
            <option value="second"<?= $half === 'second' ? ' selected' : '' ?>>16th–end of month</option>
            <option value="month"<?= $half === 'month' ? ' selected' : '' ?>>Whole month</option>
        </select>
    </label>
    <button class="btn" type="submit">Show record</button>
    </form>
    <div class="toolbar-actions">
        <a class="btn" href="<?= h($back) ?>"><?= icon('arrowLeft', 15) ?> Back</a>
        <?php if ($cards): ?><button class="btn primary" type="button" onclick="window.print()">Print record</button><?php endif; ?>
    </div>
</div>
</header>
<main class="sheets">
<?php if (!$cards): ?>
    <div class="empty"><?= $isAdmin
        ? 'Choose an employee (or All employees), a month and a period, then select <strong>Show</strong>.'
        : 'No record found for this period.' ?></div>
<?php endif; ?>
<?php foreach ($sheets as $sheet): ?>
    <section class="sheet">
    <?php foreach ($sheet as $card):
        $e = $card['employee'];
        $t = $card['totals'];
    ?>
        <?php
            $byDay = array_column($card['rows'], null, 'day');
            [$utH, $utM] = $utSplit((int) $t['undertime']);
        ?>
        <article class="card" aria-label="<?= h('DTR for ' . employee_name($e) . ', ' . $card['from']->format('M j') . '–' . $card['to']->format('j, Y')) ?>">
            <div class="form-no">Civil Service Form No. 48</div>
            <div class="form-title">DAILY TIME RECORD</div>
            <div class="form-orn">-----o0o-----</div>
            <div class="form-name"><?= h(mb_strtoupper(employee_name($e))) ?></div>
            <div class="form-cap">(Name)</div>
            <div class="form-line"><span>For the month of</span><b><?= h($monthLabel) ?></b></div>
            <div class="form-hours">
                <span class="lbl">Official hours for<br>arrival and departure</span>
                <span class="k">Regular days</span><b><?= h($officeHours) ?></b>
                <span class="k">Saturdays</span><b></b>
            </div>
            <table class="days">
                <colgroup><col style="width:12%"><col><col><col><col><col style="width:13%"><col style="width:13%"></colgroup>
                <thead>
                    <tr><th class="d" rowspan="2">Day</th><th class="grp" colspan="2">A.M.</th><th class="grp" colspan="2">P.M.</th><th class="grp" colspan="2">Undertime</th></tr>
                    <tr><th>Arrival</th><th>Depar-<br>ture</th><th>Arrival</th><th>Depar-<br>ture</th><th>Hours</th><th>Min-<br>utes</th></tr>
                </thead>
                <tbody>
                <?php for ($day = 1; $day <= $monthDays; $day++):
                    $r = $byDay[$day] ?? null;
                    $s = $r['slots'] ?? [];
                    $any = $r !== null && array_filter($s);
                    // Leave and official business replace the times; weekends and absences stay blank, as on the paper form.
                    $label = '';
                    if ($r !== null && !$any) {
                        if ($r['kind'] === 'leave') $label = mb_strtoupper($r['note']);
                        elseif ($r['kind'] !== '') $label = $r['note'];
                        elseif ($r['note'] === 'Remote work') $label = 'WORK FROM HOME';
                    }
                    [$h, $m] = $r !== null ? $utSplit((int) $r['undertime']) : ['', ''];
                ?>
                    <tr>
                        <td class="d"><?= $day ?></td>
                        <?php if ($label !== ''): ?>
                            <td class="note" colspan="4" title="<?= h($label) ?>"><?= h($label) ?></td>
                        <?php else: ?>
                            <td><?= h(dtr_clock24($s['amIn'] ?? null)) ?></td>
                            <td><?= h(dtr_clock24($s['amOut'] ?? null)) ?></td>
                            <td><?= h(dtr_clock24($s['pmIn'] ?? null)) ?></td>
                            <td><?= h(dtr_clock24($s['otOut'] ?? $s['pmOut'] ?? null)) ?></td>
                        <?php endif; ?>
                        <td><?= h($h) ?></td><td><?= h($m) ?></td>
                    </tr>
                <?php endfor; ?>
                </tbody>
                <tfoot><tr><td class="lbl" colspan="5">Total</td><td><?= h($utH) ?></td><td><?= h($utM) ?></td></tr></tfoot>
            </table>
            <p class="cert">I certify on my honor that the above is a true and correct report of the hours of work performed, record of which was made daily at the time of arrival and departure from office.</p>
            <div class="sig-line"></div>
            <div class="verified">VERIFIED as to the prescribed office hours:</div>
            <div class="in-charge"><?= h(mb_strtoupper($inCharge)) ?></div>
            <div class="in-charge-cap">In Charge</div>
        </article>
    <?php endforeach; ?>
    </section>
<?php endforeach; ?>
</main>
</body>
</html>
