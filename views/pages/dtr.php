<?php
declare(strict_types=1);

/* Printable Daily Time Record in the Civil Service Form No. 48 layout: A.M./P.M. arrival and
   departure and undertime per day. Leave and Special/Travel Order days show the leave or order
   instead of times, since the employee was not in the office.
   Employees can only open their own; HR can open anyone's, or every active employee.
   Authorized HR can edit a day (act_dtr_edit): on screen, a day's number opens the edit form. Edited days are
   shaded on screen and listed under the form with who edited them and why; the printed form is unchanged. */

$isAdmin = is_admin($user);
$people = array_column($state['employees'], null, 'id');
[$month, $half, $from, $to] = dtr_period((string) ($_GET['month'] ?? date('Y-m')), (string) ($_GET['half'] ?? ((int) date('j') <= 15 ? 'first' : 'second')));
$choice = $isAdmin ? (string) ($_GET['emp'] ?? '') : (string) $user['employeeId'];

$selected = [];
if ($choice === 'all') {
    foreach ($people as $p) {
        $employed = $p['startDate'] <= $to->format('Y-m-d') && (!$p['endDate'] || $p['endDate'] >= $from->format('Y-m-d'));
        if ($employed && ($p['status'] === 'Active' || $p['endDate'])) $selected[] = $p;
    }
} elseif (isset($people[(int) $choice])) {
    $selected[] = $people[(int) $choice];
}
if ($isAdmin && $selected) system_log_open($user, 'dtr', $choice === 'all' ? 0 : (int) $choice, ['period' => $from->format('M j') . '–' . $to->format('M j, Y')]);

// One CS Form 48 per employee (it lists days 1–31; days outside the chosen period stay blank), two per sheet.
$cards = [];
foreach ($selected as $p) $cards[] = dtr_card($p, $from, $to, $state['today']);
$sheets = array_chunk($cards, 2);
$monthDays = (int) $from->format('t');
$monthLabel = mb_strtoupper($half === 'month' ? $from->format('F Y') : $from->format('F j') . '–' . $to->format('j, Y'));
// 24-hour, like the biometric log; morning and afternoon on their own lines: 8:00–12:00 / 13:00–17:00
$officeHours = implode('<br>', array_map(function ($part) { return h(dtr_clock24($part[0]) . '–' . dtr_clock24($part[1])); }, office_hours_parts($state['settings'])));
$inCharge = special_order_plain_text((string) (special_order_defaults()['signatoryName'] ?? '')); // the SO editor stores it as formatted text
$utSplit = function (int $minutes): array { return $minutes > 0 ? [(string) intdiv($minutes, 60), (string) ($minutes % 60)] : ['', '']; };
$periodLabel = $from->format('F j') . '–' . $to->format('j, Y');
$titleWho = count($selected) === 1 ? employee_name($selected[0]) : (count($selected) . ' employees');
// Who may edit: HR roles with attendance access (not the COE/SO-only roles), never on their own DTR.
$canEdit = $isAdmin && !is_document_role($user);
$selfId = (int) ($user['selfEmployeeId'] ?? 0);
$today = $state['today'];
$editUrl = page_url('dtr', ['emp' => $choice, 'month' => $month, 'half' => $half]);
$back = $isAdmin ? ($choice !== '' && $choice !== 'all' ? page_url('pds', ['id' => (int) $choice, 'tab' => 'record']) : page_url('attendance')) : page_url('my-attendance');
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
  /* Editing (HR, on screen only) */
  .notice { max-width: 940px; width: 100%; margin: 0 auto; padding: 12px 16px; border-radius: 8px; font-weight: 600; }
  .notice.ok { background: #e8f6ee; color: #145c34; border: 1px solid #b7e2c7; }
  .notice.bad { background: #fdecec; color: #8a1c1c; border: 1px solid #f3c2c2; }
  .day-btn { display: block; width: 100%; height: 100%; padding: 0; border: 0; background: none; color: var(--accent); font: inherit; font-weight: 700; text-decoration: underline; text-underline-offset: 2px; cursor: pointer; }
  .day-btn:hover, .day-btn:focus-visible { background: #e9f0fc; outline: none; }
  .days tr.edited td { background: #fff6db; }
  .edits { margin-top: 12px; padding: 10px 12px; border: 1px solid #f0d58a; border-radius: 8px; background: #fffaeb; font: 12px/1.4 "Inter", "Segoe UI", Arial, sans-serif; }
  .edits strong { display: block; margin-bottom: 4px; }
  .edits ul { margin: 0; padding-left: 18px; }
  .edits li + li { margin-top: 4px; }
  .edits small { color: var(--soft); }
  .days td.early-out, .days td.late-in { color: #c01818; font-weight: 700; }
  .early-outs { margin-top: 12px; padding: 10px 12px; border: 1px solid #f3c2c2; border-radius: 8px; background: #fdf1f1; color: #8a1c1c; font: 12px/1.4 "Inter", "Segoe UI", Arial, sans-serif; }
  .early-outs strong { display: block; margin-bottom: 4px; }
  .early-outs ul { margin: 0; padding-left: 18px; }
  .edit-hint { margin: 10px 0 0; color: #52647a; font: 12px/1.4 "Inter", "Segoe UI", Arial, sans-serif; }
  dialog.dtr-edit { width: min(440px, calc(100% - 32px)); padding: 0; border: 1px solid var(--line); border-radius: 12px; color: var(--ui-text); box-shadow: 0 24px 60px rgba(15, 23, 42, .28); }
  dialog.dtr-edit::backdrop { background: rgba(15, 23, 42, .45); }
  .dtr-edit form { display: grid; gap: 12px; padding: 20px; }
  .dtr-edit h2 { margin: 0; font-size: 18px; }
  .dtr-edit p { margin: 0; color: #52647a; }
  .dtr-edit .times { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; }
  .dtr-edit label { display: flex; flex-direction: column; gap: 4px; font-size: 12px; font-weight: 600; }
  .dtr-edit input, .dtr-edit textarea { min-height: 38px; padding: 6px 10px; border: 1px solid var(--line); border-radius: 8px; font: inherit; color: var(--ui-text); }
  .dtr-edit textarea { min-height: 70px; resize: vertical; }
  .dtr-edit .recorded { padding: 8px 10px; border-radius: 8px; background: #f4f7fb; font-size: 12px; }
  .dtr-edit .actions { display: flex; flex-wrap: wrap; justify-content: space-between; gap: 8px; }
  .dtr-edit .actions span { display: flex; gap: 8px; margin-left: auto; }
  .dtr-edit .btn { min-height: 38px; display: inline-flex; align-items: center; padding: 0 14px; border: 1px solid var(--line); border-radius: 8px; background: #fff; color: var(--ui-text); font: inherit; font-size: 13px; font-weight: 600; cursor: pointer; }
  .dtr-edit .btn.primary { background: var(--accent); border-color: var(--accent); color: #fff; }
  .dtr-edit .btn.danger { color: #a11d1d; border-color: #f0c4c4; }
  .dtr-edit [hidden] { display: none; }
  @media print {
    .day-btn { color: inherit; text-decoration: none; }
    .days tr.edited td { background: none; }
    .days td.early-out, .days td.late-in { color: inherit; font-weight: inherit; } /* the printed form stays plain black */
  }
  /* Printed: each A4 page is two equal halves (105 mm each), one form centred in each, with a dashed cut line
     down the middle, so the page can be cut in half into two DTRs of the same size. No page margins, so the
     browser prints no date or address on the form; the halves keep their own white space. */
  @page { size: A4 portrait; margin: 0; }
  @media print {
    body { background: #fff; }
    .toolbar, .no-print { display: none !important; }
    .sheets { padding: 0; gap: 0; display: block; }
    .sheet { position: relative; display: grid; grid-template-columns: 105mm 105mm; align-items: start; width: 210mm; height: 296mm; overflow: hidden; gap: 0; break-after: page; page-break-after: always; }
    .sheet:last-child { break-after: auto; page-break-after: auto; }
    .card { width: 92mm; margin: 10mm auto 0; padding: 0; box-shadow: none; border: 0; }
    .sheet::before { content: ""; position: absolute; top: 0; bottom: 0; left: 105mm; border-left: .3mm dashed #9a9a9a; }
    .sheet::after { content: "�2"; position: absolute; top: 2mm; left: 105mm; transform: translateX(-50%) rotate(-90deg); padding: .5mm 0; background: #fff; color: #9a9a9a; font-size: 11pt; line-height: 1; }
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
                    <option value="<?= (int) $p['id'] ?>"<?= (string) $p['id'] === $choice ? ' selected' : '' ?>><?= h(employee_name($p)) ?></option>
                <?php endforeach; ?>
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
<?php if (!empty($error)): ?><p class="notice bad no-print" role="alert"><?= h($error) ?></p><?php endif; ?>
<?php if (!empty($notice)): ?><p class="notice ok no-print" role="status"><?= h($notice) ?></p><?php endif; ?>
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
            $editable = $canEdit && (int) $e['id'] !== $selfId;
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
                <span class="k">Regular days</span><b><?= $officeHours /* escaped above */ ?></b>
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
                    // Leave, official business, holidays and no-work days replace the times; weekends and absences stay blank, as on the paper form.
                    $label = '';
                    if ($r !== null && !$any) {
                        if ($r['kind'] === 'leave') $label = mb_strtoupper($r['note']);
                        elseif (in_array($r['kind'], ['no_work', 'holiday'], true)) $label = mb_strtoupper(dtr_day_off_text($r['kind'], $r['note']));
                        elseif ($r['kind'] !== '') $label = $r['note'];
                        elseif ($r['note'] === 'Remote work') $label = 'WORK FROM HOME';
                    }
                    [$h, $m] = $r !== null ? $utSplit((int) $r['undertime']) : ['', ''];
                ?>
                    <?php
                    $edit = $r['edited'] ?? null;
                    // A morning or an afternoon without work, or on leave, says so in that half, unless times were recorded in it.
                    $halfCells = ['am' => '', 'pm' => ''];
                    if ($label === '' && $r !== null && (int) date('N', strtotime($r['date'])) < 6) {
                        foreach ([['leaveHalf', null], ['halfOff', 'NO WORK']] as [$key, $text]) { // no work wins: leave isn't charged for it
                            $half = $r[$key] ?? null;
                            if (!$half || array_filter(array_intersect_key($s, array_flip($half['part'] === 'am' ? ['amIn', 'amOut'] : ['pmIn', 'pmOut', 'otIn', 'otOut'])))) continue;
                            $halfCells[$half['part']] = '<td class="note" colspan="2" title="' . h(($text ? 'No work: ' : 'On leave: ') . $half['name']) . '">' . h($text ?? mb_strtoupper($half['name'])) . '</td>';
                        }
                    }
                    $earlyCell = function (string $slot) use ($r, $s): string { // left during duty hours: red
                        return isset($r['early'][$slot]) ? ' class="early-out" title="' . h('Left early: ' . dtr_early_text($s[$slot], $r['early'][$slot])) . '"' : '';
                    };
                    $lateCell = function (string $slot) use ($r, $s): string { // arrived after 8:00 or 1:00: red
                        return $r !== null && attendance_late($slot, $s[$slot] ?? null, $r) ? ' class="late-in" title="Late"' : '';
                    };
                    $canDay = $editable && $r !== null && $r['date'] <= $today && $r['date'] >= $e['startDate'] && (!$e['endDate'] || $r['date'] <= $e['endDate']);
                    ?>
                    <tr<?= $edit ? ' class="edited" title="' . h('Edited by HR: ' . $edit['reason']) . '"' : '' ?>>
                        <td class="d"><?php if ($canDay): ?><button type="button" class="day-btn" aria-label="<?= h('Edit ' . date('M j', strtotime($r['date'])) . ' for ' . employee_name($e)) ?>" data-dtr-edit="<?= h(json_encode([
                            'empId' => (int) $e['id'], 'name' => employee_name($e), 'date' => $r['date'], 'label' => date('l, F j, Y', strtotime($r['date'])),
                            'times' => array_intersect_key($r['slots'], array_flip(['amIn', 'amOut', 'pmIn', 'pmOut'])),
                            'recorded' => array_intersect_key($r['recorded'], array_flip(['amIn', 'amOut', 'pmIn', 'pmOut'])),
                            'reason' => $edit['reason'] ?? '', 'edited' => $edit !== null,
                        ])) ?>"><?= $day ?></button><?php else: ?><?= $day ?><?php endif; ?></td>
                        <?php if ($label !== ''): ?>
                            <td class="note" colspan="4" title="<?= h($label) ?>"><?= h($label) ?></td>
                        <?php else: ?>
                            <?php if ($halfCells['am'] !== ''): ?><?= $halfCells['am'] ?><?php else: ?>
                            <td<?= $lateCell('amIn') ?>><?= h(dtr_clock24($s['amIn'] ?? null)) ?></td>
                            <td<?= $earlyCell('amOut') ?>><?= h(dtr_clock24($s['amOut'] ?? null)) ?></td>
                            <?php endif; ?>
                            <?php if ($halfCells['pm'] !== ''): ?><?= $halfCells['pm'] ?><?php else: ?>
                            <td<?= $lateCell('pmIn') ?>><?= h(dtr_clock24($s['pmIn'] ?? null)) ?></td>
                            <td<?= isset($s['otOut']) ? '' : $earlyCell('pmOut') ?>><?= h(dtr_clock24($s['otOut'] ?? $s['pmOut'] ?? null)) ?></td>
                            <?php endif; ?>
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
            <?php $earlyRows = array_filter($card['rows'], function ($row) { return !empty($row['early']); });
            if ($earlyRows): ?>
                <div class="early-outs no-print">
                    <strong>Timed out during duty hours (<?= count($earlyRows) ?>)</strong>
                    <ul>
                    <?php foreach ($earlyRows as $row): foreach ($row['early'] as $slot => $minutes): ?>
                        <li><b><?= h(date('M j', strtotime($row['date']))) ?></b>: out at <?= h(date('g:i A', strtotime($row['slots'][$slot])) . ', ' . dtr_early_text($row['slots'][$slot], $minutes)) ?></li>
                    <?php endforeach; endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>
            <?php $edited = array_values(array_filter($card['rows'], function ($row) { return !empty($row['edited']); }));
            if ($edited): ?>
                <div class="edits no-print">
                    <strong>Edited by HR (<?= count($edited) ?>)</strong>
                    <ul>
                    <?php foreach ($edited as $row): $x = $row['edited']; $fmt = function (array $s): string { $t = array_map(function ($v) { return $v ?? '—'; }, array_intersect_key($s, array_flip(['amIn', 'amOut', 'pmIn', 'pmOut']))); return $t['amIn'] . ' / ' . $t['amOut'] . ' · ' . $t['pmIn'] . ' / ' . $t['pmOut']; }; ?>
                        <li><b><?= h(date('M j', strtotime($row['date']))) ?></b>: <?= h($fmt($row['slots'])) ?> <small>(recorded <?= h($fmt($row['recorded'])) ?>)</small><br><small><?= h($x['reason']) ?> · <?= h(($x['by'] !== '' ? $x['by'] : 'HR') . ', ' . date('M j, Y g:i A', strtotime($x['at']))) ?></small></li>
                    <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>
            <?php if ($editable): ?><p class="edit-hint no-print">To edit a day, select its number.</p><?php endif; ?>
        </article>
    <?php endforeach; ?>
    </section>
<?php endforeach; ?>
</main>
<?php if ($canEdit && $cards): ?>
<dialog class="dtr-edit" id="dtr-edit" aria-labelledby="dtr-edit-title">
    <form method="post" action="<?= h($editUrl) ?>">
        <?php hidden_inputs(['_action' => 'dtr.edit', '_token' => $_SESSION['web_csrf'] ?? '', 'empId' => '', 'date' => '']); ?>
        <div><h2 id="dtr-edit-title">Edit DTR</h2><p data-edit-who></p></div>
        <div class="recorded" data-edit-recorded></div>
        <div class="times">
            <label>A.M. arrival <input type="time" name="amIn"></label>
            <label>A.M. departure <input type="time" name="amOut"></label>
            <label>P.M. arrival <input type="time" name="pmIn"></label>
            <label>P.M. departure <input type="time" name="pmOut"></label>
        </div>
        <label>Reason <textarea name="reason" maxlength="255" required placeholder="For example: scanner was down; confirmed with the supervisor"></textarea></label>
        <p>Leave a time blank to clear it. Your edit replaces the scanner’s and website times for this day. They’re kept, so removing the edit brings them back.</p>
        <div class="actions">
            <button class="btn danger" type="submit" name="remove" value="1" formnovalidate data-edit-remove hidden>Remove HR edit</button>
            <span><button class="btn" type="button" data-edit-close>Cancel</button><button class="btn primary" type="submit">Save</button></span>
        </div>
    </form>
</dialog>
<script>
(function () {
    var dialog = document.getElementById('dtr-edit');
    if (!dialog || !dialog.showModal) return;
    var form = dialog.querySelector('form');
    var show = function (t) { return ['amIn', 'amOut', 'pmIn', 'pmOut'].map(function (k) { return t[k] || '—'; }).join(' · '); };
    document.addEventListener('click', function (event) {
        var button = event.target.closest('[data-dtr-edit]');
        if (!button) return;
        var day = JSON.parse(button.getAttribute('data-dtr-edit'));
        form.empId.value = day.empId;
        form.date.value = day.date;
        ['amIn', 'amOut', 'pmIn', 'pmOut'].forEach(function (k) { form[k].value = day.times[k] || ''; });
        form.reason.value = day.reason;
        dialog.querySelector('[data-edit-who]').textContent = day.name + ' · ' + day.label;
        dialog.querySelector('[data-edit-recorded]').textContent = 'Recorded (scanner, website or correction): ' + show(day.recorded) + (day.edited ? '  ·  Now shows the HR edit: ' + show(day.times) : '');
        dialog.querySelector('[data-edit-remove]').hidden = !day.edited;
        dialog.showModal();
        form.amIn.focus();
    });
    dialog.querySelector('[data-edit-close]').addEventListener('click', function () { dialog.close(); });
}());
</script>
<?php endif; ?>
</body>
</html>
