<?php
declare(strict_types=1);

/* Printable leave form, filled in from a leave request, following the office's own templates:
   - Application for Leave (Civil Service Form No. 6, Revised 2020) with its page 2 of instructions;
   - for a Compensatory Day Off, the USE union's Application/Request for Non-Cumulative and Commutative CDO.
   HR can open any request; an employee only their own (their $state holds no others).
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
    $settings = settings(); // the signatories aren't in an employee's own $state
    $pds = pds_stored($employee['id'])['data'];
    $date = function (?string $at): string { return $at ? date('F j, Y', strtotime($at)) : ''; };
    $num = function ($n): string { return rtrim(rtrim(number_format((float) $n, 1, '.', ''), '0'), '.'); };
    $upper = function (string $s): string { return mb_strtoupper(trim($s), 'UTF-8'); };
    // "MARIA GUADA F. DOSDOS": as names are printed over a signature line.
    $printedName = function (int $empId, string $first, string $last) use ($upper): string {
        $middle = trim((string) (pds_stored($empId)['data']['middleName'] ?? ''));
        return $upper($first . ' ' . ($middle !== '' && strtoupper($middle) !== 'N/A' ? mb_substr($middle, 0, 1) . '. ' : '') . $last);
    };
    $type = $leave['type'];
    $cdo = $type === LEAVE_CDO;
    $detail = (string) ($leave['detail'] ?? '');
    $detailText = (string) ($leave['detailText'] ?? '');
    $position = $employee['title'] === 'Employee' ? '' : (string) $employee['title'];
    $applicant = $printedName($employee['id'], $employee['firstName'], $employee['lastName']);

    $approved = $leave['status'] === 'approved';
    $declined = $leave['status'] === 'rejected';

    // Nobody signs their own application: that space is left blank for whoever acts for them.
    $notSelf = function (?array $row, string $name) use ($employee): string { return $row && (int) $row['id'] === $employee['id'] ? '' : $name; };
    $head = office_head_employee();
    $headName = $notSelf($head, $upper(special_order_plain_text(special_order_defaults()['signatoryName'])));
    $hrHead = q("SELECT e.id, e.first_name, e.last_name, e.title FROM users u JOIN employees e ON e.id = u.employee_id WHERE u.staff_role = 'hr_head' AND e.status = 'Active' LIMIT 1")->fetch() ?: null;
    $hrName = $hrHead ? $notSelf($hrHead, $printedName((int) $hrHead['id'], $hrHead['first_name'], $hrHead['last_name'])) : '';
    $hrTitle = $hrName !== '' ? (string) $hrHead['title'] : '';
    $selfName = function (string $name) use ($applicant, $upper): string { return $upper($name) === $applicant ? '' : $upper($name); };
    $recommender = $selfName((string) ($settings['leaveRecommenderName'] ?? ''));
    $recommenderTitle = $recommender !== '' ? (string) ($settings['leaveRecommenderTitle'] ?? '') : '';
    $president = $selfName((string) ($settings['useChapterPresident'] ?? ''));

    $fill = function (string $text, string $label, string $class = ''): void {
        echo '<span class="fill ' . h($class) . '" contenteditable="true" role="textbox" spellcheck="false" aria-label="' . h($label) . '">' . h($text) . '</span>';
    };
    $tick = function (string $text, bool $on = false, string $note = ''): void {
        echo '<label class="tick"><input type="checkbox" autocomplete="off"' . ($on ? ' checked' : '') . '><span>' . h($text) . ($note !== '' ? ' <small>(' . h($note) . ')</small>' : '') . '</span></label>';
    };
    // A name over a line with the position under it, as the template's signatories are printed.
    $signatory = function (string $name, string $title, string $label, string $class = '') use ($fill): void {
        echo '<div class="sign ' . h($class) . '">';
        $fill($name, $label, 'center');
        echo '<span class="fill plain center under" contenteditable="true" role="textbox" spellcheck="false" aria-label="' . h($label . ', position') . '">' . h($title) . '</span></div>';
    };

    if ($cdo) {
        // Salary grade from the PDS's current job ("11-1" is SG 11, step 1).
        $grade = '';
        foreach ((array) ($pds['work'] ?? []) as $job) {
            if (preg_match('/^(\d{1,2})-/', (string) ($job['payGrade'] ?? ''), $m)) { $grade = 'SG ' . (int) $m[1]; break; }
        }
        $where = ['inregion' => 'WITHIN REGION X', 'outregion' => 'OUTSIDE REGION X'][$detail] ?? '';
        if ($where !== '' && $detailText !== '') $where .= ' – ' . $upper($detailText);
        $dates = $leave['start'] === $leave['end'] ? $date($leave['start']) : self_date_range($leave['start'], $leave['end']);
    } else {
        // 6.A: the box for this leave type; Wellness leave and leave without pay go under "Others".
        $boxes = [
            ['Vacation leave', 'Vacation Leave', 'Sec. 51'], ['Mandatory/forced leave', 'Mandatory/Forced Leave', 'Sec. 25'],
            ['Sick leave', 'Sick Leave', 'Sec. 43'], ['Maternity leave', 'Maternity Leave', 'R.A. No. 11210 / IRR issued by CSC, DOLE and SSS'],
            ['Paternity leave', 'Paternity Leave', 'R.A. No. 8187 / CSC MC No. 71, s. 1998, as amended'], ['Special privilege leave', 'Special Privilege Leave', 'Sec. 21'],
            ['Solo parent leave', 'Solo Parent Leave', 'RA No. 8972 / CSC MC No. 8, s. 2004'], ['Study leave', 'Study Leave', 'Sec. 68'],
            ['10-day VAWC leave', '10-Day VAWC Leave', 'RA No. 9262 / CSC MC No. 15, s. 2005'], ['Rehabilitation privilege', 'Rehabilitation Privilege', 'Sec. 55'],
            ['Special leave benefits for women', 'Special Leave Benefits for Women', 'RA No. 9710 / CSC MC No. 25, s. 2010'],
            ['Special emergency (calamity) leave', 'Special Emergency (Calamity) Leave', 'CSC MC No. 2, s. 2012, as amended'], ['Adoption leave', 'Adoption Leave', 'R.A. No. 8552'],
        ];
        $onForm = in_array($type, array_column($boxes, 0), true);
        $others = $onForm ? '' : (['Wellness leave' => 'Wellness Leave (General Break from Work)', 'Leave without pay' => 'Leave without pay'][$type] ?? $type);
        $unpaid = $type === 'Leave without pay';

        // 7.A: vacation and sick leave credits before this application: the year's allowance less what was approved before it.
        $year = substr($leave['start'], 0, 4);
        $credits = [];
        foreach (['Vacation leave', 'Sick leave'] as $t) {
            $earned = (float) ($settings['allowances'][$t] ?? 0);
            foreach ($state['leaves'] as $l) {
                if ($l['empId'] !== $employee['id'] || $l['type'] !== $t || $l['status'] !== 'approved' || $l['id'] === $id || substr($l['start'], 0, 4) !== $year) continue;
                if ($leave['status'] !== 'pending' && [(string) $l['decidedAt'], $l['id']] > [(string) $leave['decidedAt'], $id]) continue;
                $earned -= $l['days'];
            }
            $less = $t === $type ? (float) $leave['days'] : 0.0;
            $credits[$t] = [$earned, $less, $earned - $less];
        }
        $asOf = $date($leave['status'] === 'pending' ? $state['today'] : $leave['decidedAt']);
    }
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= $leave && $cdo ? 'CDO Request' : 'Application for Leave' ?><?= $leave ? ' · ' . h(employee_name($employee)) : '' ?></title>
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
  .sheet + .sheet { margin-top: 16px; }
  .sheet small { font-size: 6.6pt; }
  .top { display: grid; grid-template-columns: 1fr auto 1fr; align-items: start; gap: 8px; }
  .form-no { font: italic 700 7.5pt/1.3 Arial, sans-serif; }
  .annex { justify-self: end; display: grid; justify-items: end; gap: 4px; font-weight: 700; }
  .agency { display: flex; align-items: center; gap: 10px; text-align: center; }
  .agency img { width: 52px; height: 52px; }
  .agency strong { display: block; font-size: 10.5pt; }
  .agency span { display: block; font-size: 7.5pt; }
  .stamp { width: 44mm; height: 15mm; padding: 2px; border: 1px dashed #777; text-align: center; font-size: 6.5pt; font-weight: 400; color: #444; }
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
  .fill.under { font-weight: 400; }
  .fill + .fill { margin-top: 3px; }
  .fill.under, .sign .fill + .fill { margin-top: 1px; }
  .sign { width: 78%; margin: 16px auto 0; text-align: center; }
  .sign.wide { width: 52%; margin-top: 22px; }
  table.credits { width: 92%; margin: 5px auto 0; border-collapse: collapse; }
  .credits th, .credits td { padding: 2px 5px; border: 1px solid #000; text-align: center; font-weight: 400; }
  .credits th:first-child { text-align: left; font-style: italic; }
  .credits td .fill { border: 0; min-height: 12px; }
  .last { border-bottom: 0; }
  /* Page 2: instructions and requirements, in two columns */
  .instructions h1 { margin-top: 0; font-size: 11pt; }
  .instructions .cols { columns: 2; column-gap: 7mm; padding: 4mm; border: 1.5px solid #000; font-size: 7.3pt; line-height: 1.28; text-align: justify; }
  .instructions p, .instructions ul { margin: 0 0 4px; }
  .instructions ul { padding-left: 12px; }
  .instructions h3 { margin: 6px 0 1px; font-size: 7.3pt; break-after: avoid; }
  .instructions .foot { margin: 0; padding: 3mm 4mm; border: 1.5px solid #000; border-top: 0; font-size: 7.3pt; }
  /* CDO request (USE union form) */
  .cdo { font-size: 10pt; line-height: 1.35; }
  .cdo .logos { display: grid; grid-template-columns: 1fr auto 1fr; align-items: center; gap: 10px; margin-bottom: 8px; }
  .cdo .logos div { display: flex; flex-direction: column; align-items: center; gap: 4px; font-size: 8pt; font-weight: 700; text-align: center; }
  .cdo .logos img { height: 70px; width: auto; }
  .cdo .title { text-align: center; font-weight: 700; font-size: 12pt; line-height: 1.3; }
  .cdo .title small { display: block; font-size: 9pt; font-weight: 400; font-style: italic; }
  .cdo .head { margin-top: 14px; padding: 3px; border: 1.5px solid #000; background: #eee; text-align: center; font-weight: 700; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
  .cdo .grid { display: grid; border: 1.5px solid #000; border-top: 0; }
  .cdo .grid > div { min-width: 0; padding: 5px 8px; }
  .cdo .g3 { grid-template-columns: 33% 1fr 1fr; }
  .cdo .g3 > div + div, .cdo .g2 > div + div { border-left: 1px solid #000; }
  .cdo .g2 { grid-template-columns: 1fr 1fr; }
  .cdo .g2.wide { grid-template-columns: 64% 1fr; }
  .cdo .g1 > div { display: flex; align-items: flex-end; gap: 6px; }
  .cdo .grid small { display: block; font-size: 8pt; }
  .cdo .bt { border-top: 1px solid #000; }
  .cdo .inline, .cdo .g1 > div { display: flex; align-items: flex-end; gap: 6px; }
  .cdo .inline > span:first-child, .cdo .g1 > div > span:first-child { flex: none; }
  .cdo .sign { width: 62%; margin-top: 26px; }
  .cdo .sign-label { display: block; font-size: 8.5pt; font-style: italic; }
  .cdo .action { margin-top: 16px; padding: 8px; border: 1.5px solid #000; }
  .cdo .action > p { margin: 0; font-weight: 700; }
  .cdo .pair { display: grid; grid-template-columns: 1fr 1fr; gap: 24px; margin-top: 10px; }
  .cdo .pair .sign { width: 90%; margin-top: 24px; }
  .cdo .dated { display: flex; align-items: flex-end; gap: 5px; width: 90%; margin: 6px auto 0; }
  .cdo .action > .approve { margin-top: 26px; text-align: center; font-weight: 700; }
  .cdo .approve + .sign { width: 46%; margin-top: 24px; }
  .cdo .note { margin-top: 22px; font-size: 8.5pt; font-style: italic; }
  @media screen { .fill:hover, .fill:focus { background: #fff7d6; } .fill:focus { outline: 1px solid #c9a227; } .tick:hover { background: #f1f5fb; } }
  @media print { body { background: #fff; } .toolbar { display: none; } .sheet-wrap { padding: 0; overflow: visible; } .sheet { width: auto; padding: 0; box-shadow: none; } .sheet + .sheet { margin-top: 0; break-before: page; } }
</style>
<script src="<?= h(versioned_asset('assets/js/fit-paper.js')) ?>" defer></script>
</head>
<body>
<div class="toolbar">
    <a class="btn" href="<?= h($back) ?>"><?= $isAdmin ? 'Back to Time off' : 'Back to My time off' ?></a>
    <?php if ($leave): ?>
        <button class="btn primary" type="button" onclick="window.print()"><?= $cdo ? 'Print CDO form' : 'Print leave form' ?></button>
        <p><strong>Check it before you print.</strong> Click a box to tick it, or a line to type on it. Changes made here are for this printout only. Use A4 paper.</p>
    <?php endif; ?>
</div>
<?php if (!$leave): ?>
    <div class="empty"><strong>This leave request was not found.</strong><br>It may have been cancelled, or you don’t have access to it.</div>
<?php elseif ($cdo): ?>
<div class="sheet-wrap" data-fit-paper><article class="sheet cdo">
    <header class="logos">
        <div><img src="assets/psa-logo.svg" alt="">Philippine Statistics Authority</div>
        <p class="title">APPLICATION/REQUEST FOR NON-CUMULATIVE AND<br>COMMUTATIVE COMPENSATORY DAY OFF<small>(Per 2022 - 2025 USE Collective Negotiation Agreement)</small></p>
        <div><img src="assets/use-logo.png" alt="">Union of Statistics Employees</div>
    </header>
    <div class="head">MEMBER’S PROFILE</div>
    <div class="grid g3">
        <div><small>1. NAME (Last)</small><?php $fill($upper($employee['lastName']), 'Last name', 'plain'); ?></div>
        <div><small>(First)</small><?php $fill($upper($employee['firstName']), 'First name', 'plain'); ?></div>
        <div><small>(Middle)</small><?php $fill($upper((string) ($pds['middleName'] ?? '')), 'Middle name', 'plain'); ?></div>
    </div>
    <div class="grid g2 wide">
        <div class="inline"><span>2. Position/Designation:</span><?php $fill($upper($position), 'Position or designation', 'plain'); ?></div>
        <div class="inline"><span>3. Salary Grade:</span><?php $fill($grade, 'Salary grade', 'plain'); ?></div>
    </div>
    <div class="grid g1"><div><span>4. Office/Service/Division/RSSO/PSO:</span><?php $fill('RSSO X - MISAMIS ORIENTAL', 'Office', 'plain'); ?></div></div>
    <div class="head">DETAILS OF APPLICATION</div>
    <div class="grid g2">
        <div class="inline"><span>6. Date of Filing:</span><?php $fill($date($leave['createdAt']), 'Date of filing'); ?></div>
        <div class="inline"><span>7. Where Day-off will be spent:</span><?php $fill($where, 'Where the day off will be spent'); ?></div>
    </div>
    <div class="grid g2">
        <div class="inline"><span>8. No. of Days Availed:</span><?php $fill($num($leave['days']) . (['am' => ' (morning)', 'pm' => ' (afternoon)'][$leave['dayLength']] ?? ''), 'Number of days availed'); ?></div>
        <div class="inline"><span>9. Date/s Availed:</span><?php $fill($dates, 'Dates availed'); ?></div>
    </div>
    <div class="sign"><?php $fill($applicant, 'Name of the USE member', 'center'); ?><span class="sign-label">Signature over printed name of USE member</span></div>
    <section class="action">
        <p>10. ACTION TO TAKE/TAKEN</p>
        <div class="pair">
            <div><strong>VERIFIED BY:</strong>
                <?php $signatory($president, 'Chapter President', 'Chapter President'); ?>
                <div class="dated"><span>Date:</span><?php $fill('', 'Date verified'); ?></div>
            </div>
            <div><strong>NOTED BY:</strong>
                <?php $signatory($hrName, 'HR-Designate', 'HR-Designate'); ?>
                <div class="dated"><span>Date:</span><?php $fill('', 'Date noted'); ?></div>
            </div>
        </div>
        <p class="approve">APPROVED BY:</p>
        <?php $signatory($headName, $headName !== '' ? OFFICE_HEAD_POSITION : '', 'Approved by'); ?>
    </section>
    <p class="note">Note: To be availed of USE Member only<br>Per 2022 - 2025 CNA Section 8 of Article II</p>
</article></div>
<?php else: ?>
<div class="sheet-wrap" data-fit-paper><article class="sheet">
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
            <div>1. OFFICE/DEPARTMENT<?php $fill('PSA MISAMIS ORIENTAL', 'Office or department', 'plain'); ?></div>
            <div class="names"><span>2. NAME:</span>
                <div><small>(Last)</small><?php $fill($upper($employee['lastName']), 'Last name', 'plain'); ?></div>
                <div><small>(First)</small><?php $fill($upper($employee['firstName']), 'First name', 'plain'); ?></div>
                <div><small>(Middle)</small><?php $fill($upper((string) ($pds['middleName'] ?? '')), 'Middle name', 'plain'); ?></div>
            </div>
        </div>
        <div class="row r2" style="border-bottom:0">
            <div>3. DATE OF FILING<?php $fill($date($leave['createdAt']), 'Date of filing', 'plain'); ?></div>
            <div>4. POSITION<?php $fill($position, 'Position', 'plain'); ?></div>
            <div>5. SALARY<?php $fill('', 'Salary', 'plain'); ?></div>
        </div>
        <div class="band">6. DETAILS OF APPLICATION</div>
        <div class="row lines two">
            <div>
                <h2>6.A TYPE OF LEAVE TO BE AVAILED OF</h2>
                <?php
                foreach ($boxes as [$key, $label, $law]) $tick($label, $type === $key, strpos($law, 'Sec. ') === 0 ? $law . ', Rule XVI, Omnibus Rules Implementing E.O. No. 292' : $law);
                ?>
                <div class="with-line" style="margin-top:6px"><?php $tick('Others:', $others !== ''); $fill($others, 'Other leave type'); ?></div>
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
                <div class="with-line"><span>(Specify Illness)</span><?php $fill($detail === 'illness' ? $detailText : '', 'Illness, for special leave benefits for women'); ?></div>
                <p class="group">In case of Study Leave:</p>
                <?php $tick('Completion of Master’s Degree', $detail === 'masters'); $tick('BAR/Board Examination Review', $detail === 'bar'); ?>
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
                <?php $signatory($applicant, $position, 'Applicant'); ?>
                <div style="text-align:center"><small>(Signature of Applicant)</small></div>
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
                <?php $signatory($hrName, $hrTitle, 'Officer who certifies the credits'); ?>
            </div>
            <div>
                <h2>7.B RECOMMENDATION</h2>
                <?php $tick('For approval', $approved); ?>
                <div class="with-line"><?php $tick('For disapproval due to', $declined); $fill('', 'Reason for disapproval'); ?></div>
                <?php $fill('', 'Reason for disapproval, line 2'); $fill('', 'Reason for disapproval, line 3'); ?>
                <div style="margin-top:22px"><?php $signatory($recommender, $recommenderTitle, 'Officer who recommends'); ?></div>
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
        <div style="padding:0 7px 7px"><?php $signatory($headName, $headName !== '' ? OFFICE_HEAD_POSITION : '', 'Authorized official', 'wide'); ?></div>
    </div>
</article><article class="sheet instructions">
    <h1>INSTRUCTIONS AND REQUIREMENTS</h1>
    <div class="cols">
        <p>Application for any type of leave shall be made on this Form and to be accomplished at least in duplicate with documentary requirements, as follows:</p>
        <h3>1. Vacation leave*</h3>
        <p>It shall be filed five (5) days in advance, whenever possible, of the effective date of such leave. Vacation leave within in the Philippines or abroad shall be indicated in the form for purposes of securing travel authority and completing clearance from money and work accountabilities.</p>
        <h3>2. Mandatory/Forced leave</h3>
        <p>Annual five-day vacation leave shall be forfeited if not taken during the year. In case the scheduled leave has been cancelled in the exigency of the service by the head of agency, it shall no longer be deducted from the accumulated vacation leave. Availment of one (1) day or more Vacation Leave (VL) shall be considered for complying the mandatory/forced leave subject to the conditions under Section 25, Rule XVI of the Omnibus Rules Implementing E.O. No. 292.</p>
        <h3>3. Sick leave*</h3>
        <ul><li>It shall be filed immediately upon employee’s return from such leave.</li><li>If filed in advance or exceeding five (5) days, application shall be accompanied by a medical certificate. In case medical consultation was not availed of, an affidavit should be executed by an applicant.</li></ul>
        <h3>4. Maternity leave* – 105 days</h3>
        <ul><li>Proof of pregnancy e.g. ultrasound, doctor’s certificate on the expected date of delivery</li><li>Accomplished Notice of Allocation of Maternity Leave Credits (CS Form No. 6a), if needed</li><li>Seconded female employees shall enjoy maternity leave with full pay in the recipient agency.</li></ul>
        <h3>5. Paternity leave – 7 days</h3>
        <p>Proof of child’s delivery e.g. birth certificate, medical certificate and marriage contract</p>
        <h3>6. Special Privilege leave – 3 days</h3>
        <p>It shall be filed/approved for at least one (1) week prior to availment, except on emergency cases. Special privilege leave within the Philippines or abroad shall be indicated in the form for purposes of securing travel authority and completing clearance from money and work accountabilities.</p>
        <h3>7. Solo Parent leave – 7 days</h3>
        <p>It shall be filed in advance or whenever possible five (5) days before going on such leave with updated Solo Parent Identification Card.</p>
        <h3>8. Study leave* – up to 6 months</h3>
        <ul><li>Shall meet the agency’s internal requirements, if any;</li><li>Contract between the agency head or authorized representative and the employee concerned.</li></ul>
        <h3>9. VAWC leave – 10 days</h3>
        <ul><li>It shall be filed in advance or immediately upon the woman employee’s return from such leave.</li><li>It shall be accompanied by any of the following supporting documents:<br>a. Barangay Protection Order (BPO) obtained from the barangay;<br>b. Temporary/Permanent Protection Order (TPO/PPO) obtained from the court;<br>c. If the protection order is not yet issued by the barangay or the court, a certification issued by the Punong Barangay/Kagawad or Prosecutor or the Clerk of Court that the application for the BPO, TPO or PPO has been filed with the said office shall be sufficient to support the application for the ten-day leave; or<br>d. In the absence of the BPO/TPO/PPO or the certification, a police report specifying the details of the occurrence of violence on the victim and a medical certificate may be considered, at the discretion of the immediate supervisor of the woman employee concerned.</li></ul>
        <h3>10. Rehabilitation leave* – up to 6 months</h3>
        <ul><li>Application shall be made within one (1) week from the time of the accident except when a longer period is warranted.</li><li>Letter request supported by relevant reports such as the police report, if any,</li><li>Medical certificate on the nature of the injuries, the course of treatment involved, and the need to undergo rest, recuperation, and rehabilitation, as the case may be.</li><li>Written concurrence of a government physician should be obtained relative to the recommendation for rehabilitation if the attending physician is a private practitioner, particularly on the duration of the period of rehabilitation.</li></ul>
        <h3>11. Special leave benefits for women* – up to 2 months</h3>
        <ul><li>The application may be filed in advance, that is, at least five (5) days prior to the scheduled date of the gynecological surgery that will be undergone by the employee. In case of emergency, the application for special leave shall be filed immediately upon employee’s return but during confinement the agency shall be notified of said surgery.</li><li>The application shall be accompanied by a medical certificate filled out by the proper medical authorities, e.g. the attending surgeon accompanied by a clinical summary reflecting the gynecological disorder which shall be addressed or was addressed by the said surgery; the histopathological report; the operative technique used for the surgery; the duration of the surgery including the perioperative period (period of confinement around surgery); as well as the employees estimated period of recuperation for the same.</li></ul>
        <h3>12. Special Emergency (Calamity) leave – up to 5 days</h3>
        <ul><li>The special emergency leave can be applied for a maximum of five (5) straight working days or staggered basis within thirty (30) days from the actual occurrence of the natural calamity/disaster. Said privilege shall be enjoyed once a year, not in every instance of calamity or disaster.</li><li>The head of office shall take full responsibility for the grant of special emergency leave and verification of the employee’s eligibility to be granted thereof. Said verification shall include: validation of place of residence based on latest available records of the affected employee; verification that the place of residence is covered in the declaration of calamity area by the proper government agency; and such other proofs as may be necessary.</li></ul>
        <h3>13. Monetization of leave credits</h3>
        <p>Application for monetization of fifty percent (50%) or more of the accumulated leave credits shall be accompanied by letter request to the head of the agency stating the valid and justifiable reasons.</p>
        <h3>14. Terminal leave*</h3>
        <p>Proof of employee’s resignation or retirement or separation from the service.</p>
        <h3>15. Adoption Leave</h3>
        <ul><li>Application for adoption leave shall be filed with an authenticated copy of the Pre-Adoptive Placement Authority issued by the Department of Social Welfare and Development (DSWD).</li></ul>
    </div>
    <p class="foot">* For leave of absence for thirty (30) calendar days or more and terminal leave, application shall be accompanied by a clearance from money, property and work-related accountabilities (pursuant to CSC Memorandum Circular No. 2, s. 1985).</p>
</article></div>
<?php endif; ?>
</body>
</html>
