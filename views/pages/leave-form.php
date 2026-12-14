<?php
declare(strict_types=1);

/* Printable Application for Leave, laid out like Civil Service Form No. 6 (Revised 2020), filled in from a
   leave request. HR can open any request; an employee only their own (their $state holds no others).
   Boxes and blanks can still be ticked or typed on before printing; that isn't saved. */
$id = (int) ($_GET['id'] ?? 0);
$leave = null;
foreach ($state['leaves'] as $l) if ($l['id'] === $id) $leave = $l;
$employee = $leave ? (array_column($state['employees'], null, 'id')[$leave['empId']] ?? null) : null;
$isAdmin = is_admin($user);
$back = $isAdmin ? page_url('time-off', ['status' => '']) : page_url('my-time-off');
if (!$leave || !$employee) {
    http_response_code(404);
    $leave = null;
}
if ($leave) {
    system_log_open($user, 'leave-form', $id);
    $pds = pds_stored($employee['id'])['data'];
    $sex = (string) ($pds['sex'] ?? '');
    $date = function (?string $at): string { return $at ? date('F j, Y', strtotime($at)) : ''; };
    $num = function ($n): string { return rtrim(rtrim(number_format((float) $n, 1, '.', ''), '0'), '.'); };
    $type = $leave['type'];
    $detail = (string) ($leave['detail'] ?? '');
    $detailText = (string) ($leave['detailText'] ?? '');

    // Which box on the form each of the system's leave types is. Parental leave follows the PDS's sex at birth.
    $box = ['Annual leave' => 'vacation', 'Sick leave' => 'sick', 'Personal leave' => 'privilege'][$type] ?? '';
    if ($type === 'Parental leave') $box = ['Female' => 'maternity', 'Male' => 'paternity'][$sex] ?? '';
    $others = $box !== '' ? '' : ($type === 'Unpaid leave' ? 'Leave without pay' : $type);

    $approved = $leave['status'] === 'approved';
    $declined = $leave['status'] === 'rejected';
    $unpaid = $type === 'Unpaid leave';

    // Credits before this application: the year's allowance less what was approved before it.
    $year = substr($leave['start'], 0, 4);
    $credits = [];
    foreach (['Annual leave', 'Sick leave'] as $t) {
        $earned = (float) ($state['settings']['allowances'][$t] ?? 0);
        foreach ($state['leaves'] as $l) {
            if ($l['empId'] !== $employee['id'] || $l['type'] !== $t || $l['status'] !== 'approved' || $l['id'] === $id || substr($l['start'], 0, 4) !== $year) continue;
            if ($leave['status'] !== 'pending' && [(string) $l['decidedAt'], $l['id']] > [(string) $leave['decidedAt'], $id]) continue;
            $earned -= $l['days'];
        }
        $less = $t === $type ? (float) $leave['days'] : 0.0;
        $credits[$t] = [$earned, $less, $earned - $less];
    }
    $asOf = $date($leave['status'] === 'pending' ? $state['today'] : $leave['decidedAt']);

    // Nobody signs their own application: the space is left blank for whoever acts for them.
    $head = office_head_employee();
    $headName = $head && (int) $head['id'] === $employee['id'] ? '' : special_order_plain_text(special_order_defaults()['signatoryName']);
    $hrHead = q("SELECT e.id, e.first_name, e.last_name FROM users u JOIN employees e ON e.id = u.employee_id WHERE u.staff_role = 'hr_head' AND e.status = 'Active' LIMIT 1")->fetch();
    $hrName = $hrHead && (int) $hrHead['id'] !== $employee['id'] ? mb_strtoupper($hrHead['first_name'] . ' ' . $hrHead['last_name'], 'UTF-8') : '';

    $fill = function (string $text, string $label, string $class = ''): void {
        echo '<span class="fill ' . h($class) . '" contenteditable="true" role="textbox" spellcheck="false" aria-label="' . h($label) . '">' . h($text) . '</span>';
    };
    $tick = function (string $text, bool $on = false, string $note = ''): void {
        echo '<label class="tick"><input type="checkbox" autocomplete="off"' . ($on ? ' checked' : '') . '><span>' . h($text) . ($note !== '' ? ' <small>(' . h($note) . ')</small>' : '') . '</span></label>';
    };
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Application for Leave<?= $leave ? ' · ' . h(employee_name($employee)) : '' ?></title>
<style>
  @page { size: A4; margin: 8mm; }
  * { box-sizing: border-box; }
  body { margin: 0; background: #e9edf2; color: #000; font: 8.5pt/1.25 Arial, Helvetica, sans-serif; }
  .toolbar { position: sticky; top: 0; z-index: 2; display: flex; flex-wrap: wrap; align-items: center; gap: 8px 14px; padding: 10px 16px; background: #fff; border-bottom: 1px solid #cfd8e3; color: #405065; font: 12px/1.45 "Segoe UI", Arial, sans-serif; }
  .toolbar .btn { height: 32px; padding: 0 14px; border-radius: 6px; border: 1px solid #b9c5d4; background: #fff; font: 600 12px/30px "Segoe UI", Arial, sans-serif; color: #1b2a3d; text-decoration: none; cursor: pointer; }
  .toolbar .btn.primary { background: #1f4e8c; border-color: #1f4e8c; color: #fff; }
  .toolbar p { flex: 1 1 320px; margin: 0; }
  .empty { max-width: 520px; margin: 40px auto; padding: 24px; border-radius: 8px; background: #fff; text-align: center; font: 14px/1.5 "Segoe UI", Arial, sans-serif; }
  .sheet-wrap { overflow-x: auto; padding: 16px; }
  .sheet { width: 194mm; margin: 0 auto; padding: 5mm; background: #fff; box-shadow: 0 2px 10px rgba(0, 0, 0, .12); }
  .sheet small { font-size: 6.6pt; }
  .top { display: grid; grid-template-columns: 1fr auto 1fr; align-items: start; gap: 8px; }
  .form-no { font: italic 700 7.5pt/1.3 Arial, sans-serif; }
  .agency { display: flex; align-items: center; gap: 10px; text-align: center; }
  .agency img { width: 50px; height: 50px; }
  .agency strong { display: block; font-size: 10pt; }
  .stamp { justify-self: end; width: 44mm; height: 15mm; padding: 2px; border: 1px dashed #777; text-align: center; font-size: 7pt; color: #444; }
  h1 { margin: 8px 0 6px; text-align: center; font-size: 14pt; }
  .box { border: 1.5px solid #000; }
  .row { display: grid; border-bottom: 1px solid #000; }
  .row > div { min-width: 0; padding: 4px 7px; }
  .row.lines > div + div { border-left: 1px solid #000; }
  .r1 { grid-template-columns: 34% 1fr; }
  .r1 .names { display: grid; grid-template-columns: auto 1fr 1fr 1fr; gap: 0 10px; }
  .r1 .names small { display: block; }
  .r2 { grid-template-columns: 30% 1fr 28%; }
  .two { grid-template-columns: 55% 1fr; }
  .band { padding: 3px; border: solid #000; border-width: 1px 0; background: #eee; text-align: center; font-weight: 700; font-size: 9.5pt; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
  h2 { margin: 0 0 4px; font-size: 8.5pt; font-weight: 400; }
  .group { margin: 5px 0 1px; font-style: italic; }
  .tick { display: flex; align-items: flex-start; gap: 6px; margin: 2.5px 0; cursor: pointer; }
  .tick input { flex: none; display: grid; place-content: center; width: 11px; height: 11px; margin: 1px 0 0; border: 1px solid #000; border-radius: 0; background: #fff; appearance: none; -webkit-appearance: none; cursor: pointer; }
  .tick input:checked::after { content: "\2713"; font: 700 12px/9px "Segoe UI Symbol", Arial, sans-serif; }
  .with-line { display: flex; align-items: flex-end; gap: 5px; }
  .with-line .tick { flex: none; }
  .fill { display: block; flex: 1; min-width: 0; min-height: 14px; padding: 0 3px 1px; border-bottom: 1px solid #000; font-weight: 700; overflow-wrap: anywhere; }
  .fill.plain { border-bottom: 0; }
  .fill.center { text-align: center; }
  .fill.short { flex: 0 0 22mm; text-align: center; }
  .fill + .fill { margin-top: 3px; }
  .sign { width: 78%; margin: 16px auto 0; text-align: center; }
  .sign.wide { width: 52%; margin-top: 24px; }
  table.credits { width: 92%; margin: 5px auto 0; border-collapse: collapse; }
  .credits th, .credits td { padding: 2px 5px; border: 1px solid #000; text-align: center; font-weight: 400; }
  .credits th:first-child { text-align: left; font-style: italic; }
  .credits td .fill { border: 0; min-height: 12px; }
  .last { border-bottom: 0; }
  @media screen { .fill:hover, .fill:focus { background: #fff7d6; } .fill:focus { outline: 1px solid #c9a227; } .tick:hover { background: #f1f5fb; } }
  @media print { body { background: #fff; } .toolbar { display: none; } .sheet-wrap { padding: 0; overflow: visible; } .sheet { width: auto; padding: 0; box-shadow: none; } }
</style>
<script src="<?= h(versioned_asset('assets/js/fit-paper.js')) ?>" defer></script>
</head>
<body>
<div class="toolbar">
    <a class="btn" href="<?= h($back) ?>"><?= $isAdmin ? 'Back to Time off' : 'Back to My time off' ?></a>
    <?php if ($leave): ?>
        <button class="btn primary" type="button" onclick="window.print()">Print leave form</button>
        <p><strong>Check it before you print.</strong> Click a box to tick it, or a line to type on it. Changes made here are for this printout only. Use A4 paper.</p>
    <?php endif; ?>
</div>
<?php if (!$leave): ?>
    <div class="empty"><strong>This leave request was not found.</strong><br>It may have been cancelled, or you don’t have access to it.</div>
<?php else: ?>
<div class="sheet-wrap" data-fit-paper><article class="sheet">
    <header class="top">
        <div class="form-no">Civil Service Form No. 6<br>Revised 2020</div>
        <div class="agency">
            <img src="assets/psa-logo.svg" alt="">
            <div>Republic of the Philippines<strong>Philippine Statistics Authority</strong><?= h(system_office_letterhead()) ?></div>
        </div>
        <div class="stamp">Stamp of Date of Receipt</div>
    </header>
    <h1>APPLICATION FOR LEAVE</h1>
    <div class="box">
        <div class="row r1">
            <div>1. OFFICE/DEPARTMENT<?php $fill('PSA – ' . PSA_BRANCHES[employee_branch($employee)], 'Office or department', 'plain'); ?></div>
            <div class="names"><span>2. NAME:</span>
                <div><small>(Last)</small><?php $fill($employee['lastName'], 'Last name', 'plain'); ?></div>
                <div><small>(First)</small><?php $fill($employee['firstName'], 'First name', 'plain'); ?></div>
                <div><small>(Middle)</small><?php $fill((string) ($pds['middleName'] ?? ''), 'Middle name', 'plain'); ?></div>
            </div>
        </div>
        <div class="row r2" style="border-bottom:0">
            <div>3. DATE OF FILING<?php $fill($date($leave['createdAt']), 'Date of filing', 'plain'); ?></div>
            <div>4. POSITION<?php $fill($employee['title'] === 'Employee' ? '' : (string) $employee['title'], 'Position', 'plain'); ?></div>
            <div>5. SALARY<?php $fill((float) $employee['salary'] > 0 ? '₱' . number_format($employee['salary'] / 12, 2) . ' / month' : '', 'Salary', 'plain'); ?></div>
        </div>
        <div class="band">6. DETAILS OF APPLICATION</div>
        <div class="row lines two">
            <div>
                <h2>6.A TYPE OF LEAVE TO BE AVAILED OF</h2>
                <?php
                $omnibus = ', Rule XVI, Omnibus Rules Implementing E.O. No. 292';
                foreach ([
                    ['vacation', 'Vacation Leave', 'Sec. 51' . $omnibus],
                    ['forced', 'Mandatory/Forced Leave', 'Sec. 25' . $omnibus],
                    ['sick', 'Sick Leave', 'Sec. 43' . $omnibus],
                    ['maternity', 'Maternity Leave', 'R.A. No. 11210 / IRR issued by CSC, DOLE and SSS'],
                    ['paternity', 'Paternity Leave', 'R.A. No. 8187 / CSC MC No. 71, s. 1998, as amended'],
                    ['privilege', 'Special Privilege Leave', 'Sec. 21' . $omnibus],
                    ['solo', 'Solo Parent Leave', 'RA No. 8972 / CSC MC No. 8, s. 2004'],
                    ['study', 'Study Leave', 'Sec. 68' . $omnibus],
                    ['vawc', '10-Day VAWC Leave', 'RA No. 9262 / CSC MC No. 15, s. 2005'],
                    ['rehab', 'Rehabilitation Privilege', 'Sec. 55' . $omnibus],
                    ['women', 'Special Leave Benefits for Women', 'RA No. 9710 / CSC MC No. 25, s. 2010'],
                    ['calamity', 'Special Emergency (Calamity) Leave', 'CSC MC No. 2, s. 2012, as amended'],
                    ['adoption', 'Adoption Leave', 'R.A. No. 8552'],
                ] as [$key, $label, $law]) $tick($label, $box === $key, $law);
                ?>
                <div class="with-line" style="margin-top:8px"><em>Others:</em><?php $fill($others, 'Other leave type'); ?></div>
            </div>
            <div>
                <h2>6.B DETAILS OF LEAVE</h2>
                <?php
                $lines = function (string $group, array $rows) use ($tick, $fill, $detail, $detailText): void {
                    echo '<p class="group">' . h($group) . '</p>';
                    foreach ($rows as $key => $label) {
                        echo '<div class="with-line">';
                        $tick($label, $detail === $key);
                        $fill($detail === $key ? $detailText : '', $label);
                        echo '</div>';
                    }
                };
                $lines('In case of Vacation/Special Privilege Leave:', ['within' => 'Within the Philippines', 'abroad' => 'Abroad (Specify)']);
                $lines('In case of Sick Leave:', ['hospital' => 'In Hospital (Specify Illness)', 'outpatient' => 'Out Patient (Specify Illness)']);
                ?>
                <p class="group">In case of Special Leave Benefits for Women:</p>
                <div class="with-line"><span>(Specify Illness)</span><?php $fill('', 'Illness, for special leave benefits for women'); ?></div>
                <p class="group">In case of Study Leave:</p>
                <?php $tick('Completion of Master’s Degree'); $tick('BAR/Board Examination Review'); ?>
                <p class="group">Other purpose:</p>
                <?php $tick('Monetization of Leave Credits'); $tick('Terminal Leave'); ?>
            </div>
        </div>
        <div class="row lines two" style="border-bottom:0">
            <div>
                <h2>6.C NUMBER OF WORKING DAYS APPLIED FOR</h2>
                <?php $fill(days_label($leave['days']) . (['am' => ' (morning)', 'pm' => ' (afternoon)'][$leave['dayLength']] ?? ''), 'Number of working days'); ?>
                <h2 style="margin-top:6px">INCLUSIVE DATES</h2>
                <?php $fill(self_date_range($leave['start'], $leave['end']), 'Inclusive dates'); ?>
            </div>
            <div>
                <h2>6.D COMMUTATION</h2>
                <?php $tick('Not Requested'); $tick('Requested'); ?>
                <div class="sign"><?php $fill('', 'Space for the applicant’s signature', 'center'); ?>(Signature of Applicant)</div>
            </div>
        </div>
        <div class="band">7. DETAILS OF ACTION ON APPLICATION</div>
        <div class="row lines two">
            <div>
                <h2>7.A CERTIFICATION OF LEAVE CREDITS</h2>
                <div class="with-line" style="width:70%;margin:auto"><span>As of</span><?php $fill($asOf, 'As of', 'center'); ?></div>
                <table class="credits">
                    <tr><td></td><th scope="col">Vacation Leave</th><th scope="col">Sick Leave</th></tr>
                    <?php foreach (['Total Earned', 'Less this application', 'Balance'] as $i => $label): ?>
                        <tr><th scope="row"><?= h($label) ?></th><?php foreach ($credits as $t => $c): ?><td><?php $fill($i === 1 && !$c[1] ? '' : $num($c[$i]), $label . ', ' . $t); ?></td><?php endforeach; ?></tr>
                    <?php endforeach; ?>
                </table>
                <div class="sign"><?php $fill($hrName, 'Officer who certifies the credits', 'center'); ?>(Authorized Officer)</div>
            </div>
            <div>
                <h2>7.B RECOMMENDATION</h2>
                <?php $tick('For approval', $approved); ?>
                <div class="with-line"><?php $tick('For disapproval due to', $declined); $fill('', 'Reason for disapproval'); ?></div>
                <?php $fill('', 'Reason for disapproval, line 2'); $fill('', 'Reason for disapproval, line 3'); ?>
                <div class="sign" style="margin-top:34px"><?php $fill('', 'Officer who recommends', 'center'); ?>(Authorized Officer)</div>
            </div>
        </div>
        <div class="row two last">
            <div>
                <h2>7.C APPROVED FOR:</h2>
                <?php foreach ([['days with pay', $approved && !$unpaid ? $num($leave['days']) : ''], ['days without pay', $approved && $unpaid ? $num($leave['days']) : ''], ['others (Specify)', '']] as [$label, $value]): ?>
                    <div class="with-line"><?php $fill($value, $label, 'short'); ?><span><?= h($label) ?></span></div>
                <?php endforeach; ?>
            </div>
            <div>
                <h2>7.D DISAPPROVED DUE TO:</h2>
                <?php foreach ([1, 2, 3] as $n) $fill('', 'Disapproved due to, line ' . $n); ?>
            </div>
        </div>
        <div style="padding:0 7px 7px"><div class="sign wide"><?php $fill($headName, 'Authorized official', 'center'); ?><?= $headName !== '' ? h(OFFICE_HEAD_POSITION) . '<br>' : '' ?>(Authorized Official)</div></div>
    </div>
</article></div>
<?php endif; ?>
</body>
</html>
