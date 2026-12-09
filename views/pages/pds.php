<?php
/* Personal Data Sheet: an employee's profile laid out like the CSC PDS (CS Form 212).
   DRAFT: the sections and fields are placeholders until HR confirms what the office's PDS holds.
   Only details the system already keeps are filled in; everything else shows "—".
   HR first sees the list of employees and opens one's PDS from it; an employee sees their own.
   Nothing here is edited yet. */
$people = array_column($state['employees'], null, 'id');
$isAdmin = is_admin($state['user']);
$pdsId = $isAdmin ? (int) ($_GET['id'] ?? 0) : (int) $state['user']['employeeId'];
$person = $people[$pdsId] ?? null;

if ($isAdmin && !$person) {
    // The same list as Employees (search, filters, Export, Import, Add employee); a name opens that employee's PDS.
    employee_directory($state, 'pds');
    return;
}

$value = function ($v): string { $v = trim((string) $v); return $v === '' ? '—' : $v; };
$date = function (?string $d): string { return $d ? date('F j, Y', strtotime($d)) : '—'; };
/* One labelled fact; a blank value shows "—". */
$fact = function (string $label, $v = null, bool $wide = false) use ($value): void {
    echo '<div' . ($wide ? ' class="wide"' : '') . '><dt>' . h($label) . '</dt><dd>' . h($value($v)) . '</dd></div>';
};
/* A PDS table with its column headings; no rows yet shows one empty-state row. */
$table = function (array $headers, array $rows, string $empty) {
    echo '<div class="table-wrap"><table class="data pds-table"><thead><tr>';
    foreach ($headers as $header) echo '<th scope="col">' . h($header) . '</th>';
    echo '</tr></thead><tbody>';
    foreach ($rows as $row) {
        echo '<tr>';
        foreach ($row as $i => $cell) echo '<td data-label="' . h($headers[$i] ?? '') . '">' . h(trim((string) $cell) === '' ? '—' : $cell) . '</td>';
        echo '</tr>';
    }
    if (!$rows) echo '<tr><td colspan="' . count($headers) . '" class="muted">' . h($empty) . '</td></tr>';
    echo '</tbody></table></div>';
};
$section = function (string $number, string $title, string $note = ''): void {
    echo '<div class="card-head pds-section-head"><h3><span class="pds-section-number">' . h($number) . '</span> ' . h($title) . '</h3>'
        . ($note !== '' ? '<span class="muted">' . h($note) . '</span>' : '') . '</div>';
};
?>
<div class="page-head">
    <div>
        <h1>Personal Data Sheet</h1>
        <p><?= $isAdmin ? 'This employee’s personal record, laid out like the CSC Personal Data Sheet.' : 'Your personal record, laid out like the CSC Personal Data Sheet.' ?></p>
    </div>
    <?php if ($isAdmin): // back to the list, keeping its search and filters ?>
        <a class="btn" href="<?= h(page_url('pds', array_intersect_key($_GET, array_flip(['q', 'status', 'type'])))) ?>"><?= icon('arrowLeft') ?> All employees</a>
    <?php endif; ?>
</div>

<div class="pds-draft-note" role="note">
    <?= icon('help', 16) ?>
    <div>
        <strong>Draft layout</strong>
        <span>The sections follow the CSC Personal Data Sheet (CS Form 212) for now and will change once HR confirms what the office’s PDS should hold. Only details already in the system are filled in; the rest show “—”.</span>
    </div>
</div>

<?php if (!$person): ?>
    <section class="card"><div class="empty"><strong>No employee record</strong><span>Your account isn’t linked to an employee record. Contact HR.</span></div></section>
<?php else: ?>
<div class="pds">
    <section class="card pds-identity">
        <div>
            <h2><?= h(employee_name($person)) ?></h2>
            <p class="muted"><?= h(implode(' · ', array_filter([$person['title'] === 'Employee' ? '' : $person['title'], $person['type'], PSA_BRANCHES[employee_branch($person)] ?? '']))) ?></p>
        </div>
        <span class="badge <?= $person['status'] === 'Active' ? 'ok' : 'bad' ?>"><?= h($person['status']) ?></span>
    </section>

    <section class="card">
        <?php $section('I', 'Personal information'); ?>
        <dl class="pds-facts">
            <?php
            $fact('Surname', $person['lastName']);
            $fact('First name', $person['firstName']);
            $fact('Middle name');
            $fact('Name extension (Jr., Sr.)');
            $fact('Date of birth');
            $fact('Place of birth');
            $fact('Sex');
            $fact('Civil status');
            $fact('Citizenship');
            $fact('Height (m)');
            $fact('Weight (kg)');
            $fact('Blood type');
            $fact('GSIS ID no.');
            $fact('Pag-IBIG ID no.');
            $fact('PhilHealth no.');
            $fact('SSS no.');
            $fact('TIN');
            $fact('Agency employee no.');
            $fact('Residential address', $person['homeAddress'] ?? '', true);
            $fact('Permanent address', '', true);
            $fact('Telephone no.');
            $fact('Mobile no.', $person['phone']);
            $fact('Email address', $person['personalEmail'] ?? '' ?: $person['email']);
            ?>
        </dl>
    </section>

    <section class="card">
        <?php $section('II', 'Family background'); ?>
        <dl class="pds-facts">
            <?php
            $fact('Spouse’s name');
            $fact('Spouse’s occupation');
            $fact('Spouse’s employer / business name');
            $fact('Spouse’s telephone no.');
            $fact('Father’s name');
            $fact('Mother’s maiden name');
            ?>
        </dl>
        <h4 class="pds-subhead">Children</h4>
        <?php $table(['Name', 'Date of birth'], [], 'No children listed.'); ?>
    </section>

    <section class="card">
        <?php $section('III', 'Educational background'); ?>
        <?php $table(['Level', 'Name of school', 'Degree / course', 'Period of attendance', 'Highest level / units earned', 'Year graduated', 'Honors received'], [
            ['Elementary', '', '', '', '', '', ''],
            ['Secondary', '', '', '', '', '', ''],
            ['Vocational / trade course', '', '', '', '', '', ''],
            ['College', '', '', '', '', '', ''],
            ['Graduate studies', '', '', '', '', '', ''],
        ], ''); ?>
    </section>

    <section class="card">
        <?php $section('IV', 'Civil service eligibility'); ?>
        <?php $table(['Eligibility', 'Rating', 'Date of exam', 'Place of exam', 'License no.', 'License valid until'], [], 'No eligibility listed.'); ?>
    </section>

    <section class="card">
        <?php $section('V', 'Work experience', 'Starting with the most recent'); ?>
        <?php $table(['From', 'To', 'Position title', 'Department / agency / office', 'Monthly salary', 'Status of appointment', 'Government service'], [
            [$date($person['startDate']), $person['endDate'] ? $date($person['endDate']) : 'Present', $person['title'] === 'Employee' ? '' : $person['title'],
                'Philippine Statistics Authority · ' . (PSA_BRANCHES[employee_branch($person)] ?? system_office()), '', $person['type'], 'Yes'],
        ], ''); ?>
    </section>

    <section class="card">
        <?php $section('VI', 'Voluntary work'); ?>
        <?php $table(['Organization', 'From', 'To', 'Number of hours', 'Position / nature of work'], [], 'No voluntary work listed.'); ?>
    </section>

    <section class="card">
        <?php $section('VII', 'Learning and development', 'Trainings and seminars attended'); ?>
        <?php $table(['Title of training', 'From', 'To', 'Number of hours', 'Type', 'Conducted / sponsored by'], [], 'No trainings listed.'); ?>
    </section>

    <section class="card">
        <?php $section('VIII', 'Other information'); ?>
        <dl class="pds-facts">
            <?php
            $fact('Special skills and hobbies', '', true);
            $fact('Non-academic distinctions / recognition', '', true);
            $fact('Membership in associations / organizations', '', true);
            ?>
        </dl>
    </section>

    <section class="card">
        <?php $section('IX', 'References and declaration'); ?>
        <?php $table(['Name', 'Address', 'Telephone no.'], [], 'No references listed.'); ?>
        <dl class="pds-facts">
            <?php
            $fact('Government-issued ID');
            $fact('ID / license / passport no.');
            $fact('Date / place of issuance');
            $fact('Emergency contact', trim(($person['emergencyName'] ?? '') . (($person['emergencyRelationship'] ?? '') !== '' ? ' (' . $person['emergencyRelationship'] . ')' : '') . (($person['emergencyPhone'] ?? '') !== '' ? ' · ' . $person['emergencyPhone'] : '')));
            ?>
        </dl>
    </section>
</div>
<?php endif; ?>
