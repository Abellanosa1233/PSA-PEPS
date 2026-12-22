<?php
/* Personal Data Sheet: an employee's profile laid out like the CSC PDS (CS Form 212).
   The sections and fields follow HR's CS Form 212 (Revised 2026) template; see api/lib/pds.php.
   Every field comes from pds_schema() (api/lib/pds.php): this page shows it, and HR edits all of it here
   (?pdsEdit=1). HR first sees the list of employees and opens one's PDS from it; an employee sees and edits their own
   (from here or My profile); HR confirms their edits before they are saved (api/lib/record-changes.php). */
$people = array_column($state['employees'], null, 'id');
$isAdmin = is_admin($state['user']);
$pdsId = $isAdmin ? (int) ($_GET['id'] ?? 0) : (int) $state['user']['employeeId'];
$person = $people[$pdsId] ?? null;

if ($isAdmin && !$person) {
    // The same list as Employees (search, filters, Export, Import, Add employee); a name opens that employee's PDS.
    // Its second tab is the latest changes to employees' details.
    employee_directory($state, 'pds');
    return;
}

$editing = $person && ($_GET['pdsEdit'] ?? '') === '1';
// Three layouts to present to HR, the choice remembered for the session:
//   Version 1 (cards): the record as cards.
//   Version 2 (paper): one A4-wide sheet ruled like the printed form; it can be edited on the sheet.
//   Version 3 (form): a 1:1 copy of HR's CS Form 212 template, page by page on A4 (views/partials/pds-form212.php).
//     Its boxes are too small to type in, so Edit PDS from it opens the Version 1 form.
// Print (Versions 2 and 3) prints the version on screen; from Version 1 it prints Version 2.
// Versions 1 and 2 are hidden for now, not removed: HR may ask for them. To bring them back, use ['cards', 'paper', 'form']
// here; the switch at the top of the page shows again with more than one. Editing uses the Version 1 form either way.
$layoutsShown = ['form'];
if (in_array($_GET['layout'] ?? '', $layoutsShown, true)) $_SESSION['pds_layout'] = $_GET['layout'];
$layout = $_SESSION['pds_layout'] ?? '';
if (!in_array($layout, $layoutsShown, true)) $layout = $layoutsShown[0]; // also for someone who had a hidden one open
$printing = $person && !$editing && ($_GET['print'] ?? '') === '1';
// HR's second tab, Employment & access (?tab=record): what the Employees page's profile had (employee-record.php).
$recordTab = $isAdmin && $person && !$editing && !$printing && ($_GET['tab'] ?? '') === 'record';
$form = !$editing && !$recordTab && $layout === 'form';
$paper = !$form && ($layout === 'paper' || $printing);
if ($form) require_once __DIR__ . '/../partials/pds-form212.php';
if ($printing) system_log_open($state['user'], 'pds-print', $pdsId); // HR only (system_log_access)
$listFilters = array_intersect_key($_GET, array_flip(['q', 'status', 'type']));
$stored = $person ? pds_stored($pdsId) : ['data' => [], 'updatedAt' => null, 'updatedBy' => null];
$values = $person ? pds_values($person, $stored['data']) : [];
// A save that was refused comes back here with what HR typed (index.php), so nothing is lost.
$draft = $_SESSION['pds_draft'] ?? null;
if ($editing && is_array($draft) && (int) ($draft['empId'] ?? 0) === $pdsId) {
    $values = array_merge($values, array_filter($draft['pds'], function ($v, $k) { return $k !== 'email'; }, ARRAY_FILTER_USE_BOTH));
}
unset($_SESSION['pds_draft']);

/* A label with the form's item number in front (1. Surname), as on CS Form 212. */
$itemLabel = function (array $entry, string $text): string {
    return (isset($entry['item']) ? '<span class="pds-item-no">' . h($entry['item']) . '.</span> ' : '') . h($text);
};
$display = function (array $field, $raw): string {
    $raw = trim((string) $raw);
    if ($raw === '') return '—';
    if (($field['type'] ?? '') === 'date' || preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw)) {
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $raw);
        if ($d) return $d->format('F j, Y');
    }
    return $raw;
};
/* One field: its label and value, or (editing) its input. $name is the posted name. */
$fieldCell = function (array $field, $raw, string $name, string $id) use ($editing, $display, $itemLabel, $isAdmin): void {
    if (!$isAdmin && ($field['source'] ?? '') === 'email') $field['readonly'] = 'Your sign-in email: change it in My profile, under Account.';
    if (!$editing && isset($field['detailOf']) && trim((string) $raw) === '') return; // a blank "If yes…" only while editing
    $wide = !empty($field['wide']) || ($field['type'] ?? '') === 'textarea';
    $classes = trim(($wide ? 'wide' : '') . (!empty($field['question']) ? ' wide pds-question' : '') . (isset($field['detailOf']) ? ' pds-detail' : ''));
    echo '<div' . ($classes !== '' ? ' class="' . $classes . '"' : '') . '>';
    if (!$editing || !empty($field['readonly'])) {
        echo '<dt>' . $itemLabel($field, $field['label']) . '</dt><dd>' . nl2br(h($display($field, $raw))) . '</dd>';
        if ($editing && !empty($field['readonly'])) echo '<small class="pds-hint">' . h($field['readonly']) . '</small>';
        echo '</div>';
        return;
    }
    $type = $field['type'] ?? 'text';
    $value = is_string($raw) ? $raw : '';
    $max = $field['max'] ?? ($type === 'textarea' ? PDS_LONG_MAX : PDS_TEXT_MAX);
    $required = !empty($field['required']) ? ' required' : '';
    $formats = ['pagibig' => 'groups-4-12', 'philsys' => 'groups-3-16', 'tin' => 'groups-3-12', 'mobile' => 'mobile'];
    $formatAttr = isset($formats[$field['key'] ?? '']) ? ' data-pds-format="' . h($formats[$field['key']]) . '"' : '';
    echo '<dt><label for="' . h($id) . '">' . $itemLabel($field, $field['label']) . ($required ? ' *' : '') . '</label></dt><dd>';
    if ($type === 'select') {
        echo '<select class="input" id="' . h($id) . '" name="' . h($name) . '"' . (($field['key'] ?? '') === 'dualBy' ? ' data-pds-dual-by' : '') . '><option value="">—</option>';
        if (($field['key'] ?? '') === 'dualBy') echo '<option value="N/A" disabled' . ($value === 'N/A' ? ' selected' : '') . '>N/A</option>';
        foreach ($field['options'] as $option) echo '<option' . ($option === $value ? ' selected' : '') . '>' . h($option) . '</option>';
        echo '</select>';
    } elseif ($type === 'textarea' && in_array($field['key'] ?? '', ['skills', 'distinctions', 'memberships'], true)) {
        $listConfig = [
            'skills' => ['entry' => 'Special skill or hobby', 'add' => 'special skill'],
            'distinctions' => ['entry' => 'Distinction or recognition', 'add' => 'distinction'],
            'memberships' => ['entry' => 'Association or organization', 'add' => 'membership'],
        ][$field['key']];
        $entries = array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', $value) ?: []), function ($entry) { return $entry !== ''; }));
        if (!$entries) $entries = [''];
        echo '<div class="pds-entry-editor" data-pds-entry-editor data-entry-label="' . h($field['label']) . '" data-entry-base="' . h($id) . '" data-entry-type="' . h($listConfig['entry']) . '"><div class="pds-entry-list" data-pds-entry-list data-next="' . (count($entries) + 1) . '">';
        foreach ($entries as $index => $entry) {
            $number = $index + 1;
            $entryId = $number === 1 ? $id : $id . '-entry-' . $number;
            echo '<div class="pds-entry-item" data-pds-entry-item><label class="pds-entry-field" for="' . h($entryId) . '"><span>' . h($listConfig['entry']) . ' ' . $number . '</span>'
                . '<input class="input" id="' . h($entryId) . '" type="text" value="' . h($entry) . '" maxlength="' . (int) $max . '" data-pds-entry-input data-pds-uppercase></label>'
                . '<button type="button" class="sq pds-entry-remove" data-pds-entry-remove aria-label="Remove ' . h(strtolower($listConfig['entry'])) . ' ' . $number . '" title="Remove this entry">' . icon('trash', 14) . '</button></div>';
        }
        echo '</div><div class="pds-entry-actions"><button type="button" class="btn sm" data-pds-entry-add>' . icon('plus', 14) . ' Add ' . h($listConfig['add']) . '</button>'
            . '<small>Enter one item per entry.</small></div><textarea class="pds-entry-value" id="' . h($id) . '-value" name="' . h($name) . '" maxlength="' . (int) $max . '" data-pds-entry-value hidden>' . h($value) . '</textarea>'
            . '<template data-pds-entry-template><div class="pds-entry-item" data-pds-entry-item><label class="pds-entry-field" for="' . h($id) . '-entry-__n__"><span>' . h($listConfig['entry']) . ' __n__</span>'
            . '<input class="input" id="' . h($id) . '-entry-__n__" type="text" maxlength="' . (int) $max . '" data-pds-entry-input data-pds-uppercase></label>'
            . '<button type="button" class="sq pds-entry-remove" data-pds-entry-remove aria-label="Remove ' . h(strtolower($listConfig['entry'])) . ' __n__" title="Remove this entry">' . icon('trash', 14) . '</button></div></template></div>';
    } elseif ($type === 'textarea') {
        echo '<textarea class="input" id="' . h($id) . '" name="' . h($name) . '" rows="2" maxlength="' . (int) $max . '" data-pds-uppercase>' . h($value) . '</textarea>';
    } else {
        echo '<input class="input" id="' . h($id) . '" name="' . h($name) . '" type="' . ($type === 'date' ? 'date' : 'text') . '" value="' . h($value) . '" maxlength="' . (int) $max . '"'
            . (isset($field['placeholder']) ? ' placeholder="' . h($field['placeholder']) . '"' : '')
            . (($type === 'date' || !empty($field['readonly'])) ? '' : ' data-pds-uppercase' . $formatAttr)
            . (($field['key'] ?? '') === 'dualCountry' ? ' data-pds-dual-country' : '') . $required . '>';
    }
    echo '</dd></div>';
};
/* A section's fields: a grid of fields, a new one under each sub-heading. A heading can show the address on
   record while its parts are blank, or (editing) copy another group's answers (Same as residential). */
$fieldList = function (array $fields, callable $placeTable) use ($editing, $values, $person, $fieldCell, $itemLabel): void {
    $open = false;
    foreach ($fields as $field) {
        if (isset($field['tableAt'])) {
            if ($open) echo '</dl>';
            $open = false;
            $placeTable($field['tableAt']);
            continue;
        }
        if (isset($field['heading'])) {
            if ($open) echo '</dl>';
            echo '<div class="pds-group-head"><h4 class="pds-subhead">' . $itemLabel($field, $field['heading']) . '</h4>';
            if ($editing && isset($field['copyFrom'])) {
                echo '<button type="button" class="btn sm" data-pds-copy-from="' . h($field['copyFrom']) . '" data-pds-copy-to="' . h($field['copyTo']) . '">' . icon('file', 14) . ' Same as residential</button>';
            }
            echo '</div>';
            if (isset($field['recordFallback']) && trim((string) ($person[$field['recordFallback']] ?? '')) !== '') {
                // Until the parts are filled in, the one-line address the employee record already has.
                $partsBlank = true;
                foreach ($fields as $part) if (($part['composes'] ?? '') !== '' && trim((string) ($values[$part['key']] ?? '')) !== '') $partsBlank = false;
                if ($partsBlank) echo '<p class="pds-hint pds-record-hint">On record: ' . h($person[$field['recordFallback']]) . ($editing ? '. Fill in the parts below; saving them replaces it.' : '') . '</p>';
            }
            echo '<dl class="pds-facts">';
            $open = true;
            continue;
        }
        if (!$open) { echo '<dl class="pds-facts">'; $open = true; }
        $fieldCell($field, $values[$field['key']] ?? '', 'pds[' . $field['key'] . ']', 'pds-' . $field['key']);
    }
    if ($open) echo '</dl>';
};
/* One table cell's input (editing) for row $i. */
$cellInput = function (array $table, array $column, $raw, $i) : string {
    $name = 'pds[' . $table['key'] . '][' . $i . '][' . $column['key'] . ']';
    $value = is_string($raw) ? $raw : '';
    $type = $column['type'] ?? 'text';
    $label = ' aria-label="' . h($column['label']) . '"';
    if ($type === 'select') {
        $html = '<select class="input" name="' . h($name) . '"' . $label . '><option value="">—</option>';
        foreach ($column['options'] as $option) $html .= '<option' . ($option === $value ? ' selected' : '') . '>' . h($option) . '</option>';
        return $html . '</select>';
    }
    return '<input class="input" name="' . h($name) . '"' . $label . ' type="' . ($type === 'date' ? 'date' : 'text') . '" value="' . h($value) . '" maxlength="' . (int) ($column['max'] ?? PDS_TEXT_MAX) . '"'
        . ($type === 'date' ? '' : ' data-pds-uppercase')
        . (isset($column['placeholder']) ? ' placeholder="' . h($column['placeholder']) . '"' : '') . '>';
};
/* A PDS table: its rows (or the rows it starts with), and in editing, inputs with Add row / Remove. */
$tableBlock = function (array $table, array $section) use ($editing, $values, $person, $display, $cellInput, $itemLabel): void {
    $rows = is_array($values[$table['key']] ?? null) ? array_values($values[$table['key']]) : [];
    if (!$rows && !isset($values[$table['key']])) $rows = pds_starter_rows($table, $person);
    if (isset($table['label'])) echo '<div class="pds-group-head"><h4 class="pds-subhead">' . $itemLabel($table, $table['label']) . '</h4>' . (isset($table['note']) ? '<span class="muted">' . h($table['note']) . '</span>' : '') . '</div>';
    if ($editing) {
        $entryTitle = ucfirst($table['label'] ?? $table['key']);
        echo '<div class="pds-record-list" data-pds-table="' . h($table['key']) . '" data-empty-message="' . h($table['empty']) . '">';
        if (!$rows) echo '<p class="pds-record-empty">' . h($table['empty']) . '</p>';
        foreach ($rows as $i => $row) {
            echo '<article class="pds-record-card" data-pds-record><div class="pds-record-card-head"><h5>' . h($entryTitle . ' ' . ($i + 1)) . '</h5>'
                . '<button type="button" class="sq" data-pds-remove aria-label="Remove this row" title="Remove this row">' . icon('trash', 14) . '</button></div><div class="pds-record-fields">';
            foreach ($table['columns'] as $column) {
                echo '<label class="pds-record-field"><span>' . h($column['label']) . '</span>' . $cellInput($table, $column, $row[$column['key']] ?? '', $i) . '</label>';
            }
            echo '</div></article>';
        }
        echo '</div>';
        // __i__ becomes the next row index; __n__ is its human-readable card number.
        echo '<template data-pds-row="' . h($table['key']) . '"><article class="pds-record-card" data-pds-record><div class="pds-record-card-head"><h5>' . h($entryTitle) . ' __n__</h5>'
            . '<button type="button" class="sq" data-pds-remove aria-label="Remove this row" title="Remove this row">' . icon('trash', 14) . '</button></div><div class="pds-record-fields">';
        foreach ($table['columns'] as $column) echo '<label class="pds-record-field"><span>' . h($column['label']) . '</span>' . $cellInput($table, $column, '', '__i__') . '</label>';
        echo '</div></article></template>';
        echo '<button type="button" class="btn sm pds-add-row" data-pds-add="' . h($table['key']) . '" data-next="' . count($rows) . '">' . icon('plus', 14) . ' Add ' . h(strtolower($table['label'] ?? $section['title'])) . ' row</button>';
    } else {
        echo '<div class="table-wrap"><table class="data pds-table"><thead><tr>';
        foreach ($table['columns'] as $column) echo '<th scope="col">' . h($column['label']) . '</th>';
        echo '</tr></thead><tbody>';
        foreach ($rows as $row) {
            echo '<tr>';
            foreach ($table['columns'] as $column) echo '<td data-label="' . h($column['label']) . '">' . h($display($column, $row[$column['key']] ?? '')) . '</td>';
            echo '</tr>';
        }
        if (!$rows) echo '<tr><td colspan="' . count($table['columns']) . '" class="muted">' . h($table['empty']) . '</td></tr>';
        echo '</tbody></table></div>';
    }
};
?>
<div class="page-head pds-page-head">
    <div>
        <?php // A plain Back button above the title, for people who don't use the breadcrumbs. ?>
        <?php if ($isAdmin && !$editing): // back to the list, keeping its search and filters ?>
            <a class="btn sm pds-back" href="<?= h(page_url('pds', $listFilters)) ?>"><?= icon('arrowLeft', 15) ?> Back to all employees</a>
        <?php elseif (!$isAdmin && !$editing): // an employee reaches their PDS from My profile ?>
            <a class="btn sm pds-back" href="<?= h(page_url('my-profile', ['tab' => 'pds']) . '#pds') ?>"><?= icon('arrowLeft', 15) ?> Back to My profile</a>
        <?php endif; ?>
        <h1>Personal Data Sheet</h1>
        <p><?= $editing ? ($isAdmin ? 'Editing this employee’s Personal Data Sheet. Save when you’re done.' : 'Editing your Personal Data Sheet. Save when you’re done.') : ($isAdmin ? 'This employee’s personal record, laid out like the CSC Personal Data Sheet.' : 'Your personal record, laid out like the CSC Personal Data Sheet.') ?></p>
    </div>
    <div class="page-head-actions">
        <?php if (count($layoutsShown) > 1 && $person && !$recordTab && !($editing && $layout === 'form')): // while editing from Version 3, the form is Version 1's
            $here = array_intersect_key($_GET, array_flip(['id', 'pdsEdit', 'q', 'status', 'type'])); ?>
            <div class="pds-layout-switch" role="group" aria-label="Layout">
                <?php foreach (['cards' => ['Version 1', 'Cards'], 'paper' => ['Version 2', 'A4 paper'], 'form' => ['Version 3', 'CS Form 212']] as $key => [$name, $note]):
                    if (!in_array($key, $layoutsShown, true)) continue;
                    $on = $key === ($form ? 'form' : ($paper ? 'paper' : 'cards')); ?>
                    <a href="<?= h(page_url('pds', $here + ['layout' => $key])) ?>"<?= $on ? ' class="active" aria-current="true"' : '' ?>><?= h($name) ?> <small><?= h($note) ?></small></a>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
</div>

<?php if (!$person): ?>
    <section class="card"><div class="empty"><strong>No employee record</strong><span>Your account isn’t linked to an employee record. Contact HR.</span></div></section>
<?php else: ?>
<?php
$personName = employee_name($person);
$position = $person['title'] === 'Employee' ? '' : $person['title'];
$viewUrl = page_url('pds', ['id' => $pdsId] + $listFilters);
?>
<?php if (!$printing) record_change_pending_note($pdsId, $isAdmin); ?>
<?php if ($editing): ?><form method="post" action="<?= h(page_url('pds', ['id' => $pdsId, 'pdsEdit' => 1] + $listFilters)) ?>" class="pds is-editing<?= $paper ? ' is-paper' : '' ?>" id="pds-form" data-pds-form><?php hidden_inputs(['_action' => 'pds.save', '_token' => $_SESSION['web_csrf'] ?? '', 'empId' => $pdsId]); ?>
<?php else: ?><div class="pds<?= $paper ? ' is-paper' : '' ?><?= $form ? ' is-form' : '' ?>"><?php endif; ?>
    <section class="card pds-hero">
        <div class="pds-hero-person">
            <?= person_avatar($personName, 'lg', $isAdmin ? null : ($state['user']['avatarUrl'] ?? null), $personName) ?>
            <div class="pds-hero-name">
                <span class="pds-hero-eyebrow">CS Form 212 · Personal Data Sheet</span>
                <h2><?= h($personName) ?></h2>
                <p><?= h($position !== '' ? $position : 'No position set') ?></p>
            </div>
        </div>
        <div class="pds-hero-side">
            <span class="badge <?= $person['status'] === 'Active' ? 'ok' : 'bad' ?>"><?= h($person['status'] === 'Active' ? 'Active' : 'Inactive') ?></span>
            <?php if ($editing): ?>
                <a class="btn" href="<?= h($viewUrl) ?>" data-pds-cancel>Cancel</a>
                <button class="btn primary" type="submit"><?= icon('check', 15) ?> <?= $isAdmin ? 'Save PDS' : 'Send to HR' ?></button>
            <?php elseif ($isAdmin): ?>
                <?php // Employment & sign-in: type, position, start date, biometric ID, and the login (employee-form.php). ?>
                <a class="btn" href="<?= h(page_url('pds', ['id' => $pdsId, 'edit' => $pdsId] + $listFilters)) ?>" data-edit-employee="<?= html_json($person + ['loginUsername' => ((array) ($state['accounts'] ?? []))[$pdsId]['username'] ?? '']) ?>">Employment &amp; sign-in</a>
                <a class="btn primary" href="<?= h(page_url('pds', ['id' => $pdsId, 'pdsEdit' => 1] + $listFilters)) ?>"><?= icon('edit', 15) ?> Edit PDS</a>
            <?php else: ?>
                <a class="btn primary" href="<?= h(page_url('pds', ['pdsEdit' => 1])) ?>"><?= icon('edit', 15) ?> Edit my PDS</a>
            <?php endif; ?>
            <?php if (($paper || $form) && !$editing): // Versions 2 and 3: the A4 pages as they print ?>
                <a class="btn" href="<?= h(page_url('pds', ($isAdmin ? ['id' => $pdsId] : []) + ['print' => 1] + $listFilters)) ?>" data-pds-print><?= icon('printer', 15) ?> Print</a>
            <?php endif; ?>
        </div>
        <dl class="pds-hero-facts">
            <div><dt>Employment type</dt><dd><?= h($person['type']) ?></dd></div>
            <div><dt>Office</dt><dd><?= h(PSA_BRANCHES[employee_branch($person)] ?? '—') ?></dd></div>
            <div><dt>In service since</dt><dd><?= h($display(['type' => 'date'], $person['startDate'])) ?></dd></div>
            <div><dt>Email</dt><dd><?= h($person['email'] ?: '—') ?></dd></div>
            <div><dt>Last updated</dt><dd><?= $stored['updatedAt'] ? h(date('M j, Y', strtotime($stored['updatedAt'])) . ($stored['updatedBy'] ? ' by ' . $stored['updatedBy'] : '')) : 'Not yet filled in' ?></dd></div>
        </dl>
    </section>

    <?php if ($isAdmin && !$editing && !$printing): // the employee's two tabs ?>
        <nav class="pds-tabs" aria-label="Employee record">
            <a href="<?= h(page_url('pds', ['id' => $pdsId] + $listFilters)) ?>"<?= $recordTab ? '' : ' class="active" aria-current="page"' ?>><?= icon('userCheck', 15) ?> Personal Data Sheet</a>
            <a href="<?= h(page_url('pds', ['id' => $pdsId, 'tab' => 'record'] + $listFilters)) ?>"<?= $recordTab ? ' class="active" aria-current="page"' : '' ?>><?= icon('users', 15) ?> Employment &amp; access</a>
        </nav>
    <?php endif; ?>
    <?php if ($recordTab): ?>
        <?php employee_record_panel($state, $person, ['id' => $pdsId, 'tab' => 'record'] + $listFilters); ?>
    <?php else: ?>
    <?php if ($form): // Version 3: the form itself, page by page ?>
        <?= pds_form212($values) ?>
    <?php else: ?>
    <?php if ($paper): // Version 2: the form's own heading, as on the printed copy ?>
    <div class="pds-sheet">
        <header class="pds-sheet-head">
            <div class="pds-sheet-form">CS Form No. 212<em>Revised 2026</em></div>
            <h2>Personal Data Sheet</h2>
            <span></span>
            <p class="pds-sheet-warning">WARNING: Any misrepresentation made in the Personal Data Sheet and the Work Experience Sheet shall cause the filing of administrative/criminal case/s against the person concerned.</p>
        </header>
    <?php endif; ?>
    <?php $pdsSections = pds_schema(); ?>
    <?php if ($editing): ?>
        <nav class="pds-step-nav" aria-label="Personal Data Sheet sections">
            <?php foreach ($pdsSections as $sectionIndex => $step): ?>
                <button type="button" class="pds-step-link" data-pds-step-target="<?= h($step['key']) ?>" aria-current="<?= $sectionIndex === 0 ? 'step' : 'false' ?>">
                    <span><?= h($step['no']) ?></span><?= h($step['title']) ?>
                </button>
            <?php endforeach; ?>
        </nav>
    <?php endif; ?>
    <?php foreach ($pdsSections as $sectionIndex => $section): ?>
        <section class="card pds-section" id="pds-<?= h($section['key']) ?>" data-pds-step="<?= h($section['key']) ?>"<?= $editing && $sectionIndex > 0 ? ' hidden' : '' ?>>
            <div class="card-head pds-section-head"><h3><span class="pds-section-number"><?= h($section['no']) ?></span> <?php $only = array_values(array_filter($section['tables'] ?? [], function ($t) { return !isset($t['label']); })); // a one-table section: the table's item number (26–30) ?><?= $itemLabel($only[0] ?? [], $section['title']) ?></h3><?php if (isset($section['note'])): ?><span class="muted"><?= h($section['note']) ?></span><?php endif; ?></div>
            <?php
            // Fields first, then tables; in References the table of references comes first, as on the form.
            $parts = $section['key'] === 'references' ? ['tables', 'fields'] : ['fields', 'tables'];
            foreach ($parts as $part):
                if ($part === 'fields' && !empty($section['fields'])): ?>
                    <?php $fieldList($section['fields'], function (string $key) use ($section, $tableBlock): void {
                        foreach ($section['tables'] ?? [] as $table) if ($table['key'] === $key) $tableBlock($table, $section);
                    }); ?>
                <?php elseif ($part === 'tables'):
                    $placed = array_column(array_filter($section['fields'] ?? [], function ($f) { return isset($f['tableAt']); }), 'tableAt');
                    foreach ($section['tables'] ?? [] as $table) if (!in_array($table['key'], $placed, true)) $tableBlock($table, $section);
                endif;
            endforeach; ?>
            <?php if ($editing): ?>
                <div class="pds-step-controls">
                    <?php if ($sectionIndex > 0): ?><button type="button" class="btn" data-pds-step-target="<?= h($pdsSections[$sectionIndex - 1]['key']) ?>">Previous: <?= h($pdsSections[$sectionIndex - 1]['title']) ?></button><?php else: ?><span></span><?php endif; ?>
                    <?php if ($sectionIndex + 1 < count($pdsSections)): ?><button type="button" class="btn primary" data-pds-step-target="<?= h($pdsSections[$sectionIndex + 1]['key']) ?>">Next: <?= h($pdsSections[$sectionIndex + 1]['title']) ?></button><?php endif; ?>
                </div>
            <?php endif; ?>
        </section>
    <?php endforeach; ?>
    <?php if ($paper): ?>
        <footer class="pds-sheet-foot"><span>CS FORM 212 (Revised 2026)</span><span><?= h($personName) ?></span></footer>
    </div>
    <?php endif; ?>
    <?php endif; ?>
    <?php endif; // Employment & access, or the PDS ?>

<?php if ($editing): ?>
    <div class="pds-savebar">
        <span class="muted"><?= $isAdmin ? 'Changes are saved for the whole Personal Data Sheet at once.' : 'HR checks your changes with you before they are saved.' ?></span>
        <a class="btn" href="<?= h($viewUrl) ?>" data-pds-cancel>Cancel</a>
        <button class="btn primary" type="submit"><?= icon('check', 15) ?> <?= $isAdmin ? 'Save PDS' : 'Send to HR' ?></button>
    </div>
</form>
<script>
    (function () {
        var form = document.querySelector('[data-pds-form]');
        if (!form) return;
        var changed = false;
        var sections = Array.prototype.slice.call(form.querySelectorAll('[data-pds-step]'));
        var stepLinks = form.querySelectorAll('.pds-step-link');
        function showStep(key, scroll) {
            var active = null;
            sections.forEach(function (section) {
                var on = section.dataset.pdsStep === key;
                section.hidden = !on;
                if (on) active = section;
            });
            stepLinks.forEach(function (link) {
                link.setAttribute('aria-current', link.dataset.pdsStepTarget === key ? 'step' : 'false');
            });
            if (active && scroll) active.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }
        // Capitals and number groups are applied while typing only: values already saved stay as they are.
        function formatDigits(input) {
            var format = input.dataset.pdsFormat;
            if (!format || input.value.trim().toUpperCase() === 'N/A') return;
            var start = input.selectionStart || 0;
            var digitsBefore = input.value.slice(0, start).replace(/\D/g, '').length;
            var limits = { 'groups-4-12': [4, 12], 'groups-3-16': [3, 16], 'groups-3-12': [3, 12], mobile: [0, 11] };
            var setting = limits[format];
            if (!setting) return;
            var digits = input.value.replace(/\D/g, '');
            if (format === 'mobile') {
                digits = digits.replace(/^63(?=9)/, '0'); // +63 917… is saved for 0917…
                if (!/^(0|09\d*)$/.test(digits)) return; // a landline or another country's number: as typed
            }
            digits = digits.slice(0, setting[1]);
            var formatted;
            if (format === 'mobile') {
                formatted = digits.replace(/^(\d{4})(\d{0,3})(\d{0,4}).*/, function (_, a, b, c) {
                    return a + (b ? '-' + b : '') + (c ? '-' + c : '');
                });
            } else {
                var size = setting[0];
                formatted = digits.match(new RegExp('.{1,' + size + '}', 'g'));
                formatted = formatted ? formatted.join('-') : '';
            }
            input.value = formatted;
            var cursor = 0, counted = 0;
            while (cursor < formatted.length && counted < digitsBefore) {
                if (/\d/.test(formatted.charAt(cursor))) counted++;
                cursor++;
            }
            input.setSelectionRange(cursor, cursor);
        }
        var entryEditors = Array.from(form.querySelectorAll('[data-pds-entry-editor]'));
        function syncEntryValue(editor, changedInput) {
            if (!editor) return;
            var valueField = editor.querySelector('[data-pds-entry-value]');
            var inputs = Array.from(editor.querySelectorAll('[data-pds-entry-input]'));
            var value = inputs.map(function (input) { return input.value.trim(); }).filter(Boolean).join('\n');
            valueField.value = value;
            inputs.forEach(function (input) { input.setCustomValidity(''); });
            if (value.length > valueField.maxLength && inputs.length) {
                (changedInput && changedInput.isConnected ? changedInput : inputs[inputs.length - 1])
                    .setCustomValidity(editor.dataset.entryLabel + ' must fit within ' + valueField.maxLength + ' characters total.');
            }
        }
        function renumberEntries(editor) {
            var list = editor.querySelector('[data-pds-entry-list]');
            var items = Array.from(list.querySelectorAll('[data-pds-entry-item]'));
            items.forEach(function (item, index) {
                var number = index + 1;
                var entryId = number === 1 ? editor.dataset.entryBase : editor.dataset.entryBase + '-entry-' + number;
                var input = item.querySelector('[data-pds-entry-input]');
                var label = item.querySelector('.pds-entry-field');
                var remove = item.querySelector('[data-pds-entry-remove]');
                input.id = entryId;
                label.htmlFor = entryId;
                label.querySelector('span').textContent = editor.dataset.entryType + ' ' + number;
                remove.setAttribute('aria-label', 'Remove ' + editor.dataset.entryType.toLowerCase() + ' ' + number);
            });
            list.dataset.next = String(items.length + 1);
        }
        entryEditors.forEach(function (editor) { syncEntryValue(editor); });
        var pagibigInput = form.querySelector('[data-pds-format="groups-4-12"]');
        if (pagibigInput && !pagibigInput.value.trim()) pagibigInput.value = 'N/A';
        var citizenship = form.querySelector('[name="pds[citizenship]"]');
        var dualBy = form.querySelector('[data-pds-dual-by]');
        var dualCountry = form.querySelector('[data-pds-dual-country]');
        function updateDualCitizenship() {
            var isFilipino = citizenship && citizenship.value === 'Filipino';
            [dualBy, dualCountry].forEach(function (input) {
                if (!input) return;
                var mirror = form.querySelector('[data-pds-hidden-mirror="' + input.name + '"]');
                if (isFilipino) {
                    if (!input.disabled && input.value !== 'N/A') input.dataset.previousValue = input.value;
                    input.value = 'N/A';
                    input.disabled = true;
                    if (!mirror) {
                        mirror = document.createElement('input');
                        mirror.type = 'hidden';
                        mirror.name = input.name;
                        mirror.dataset.pdsHiddenMirror = input.name;
                        form.appendChild(mirror);
                    }
                    mirror.value = 'N/A';
                } else {
                    input.disabled = false;
                    if (mirror) mirror.remove();
                    if (input.value === 'N/A') input.value = input.dataset.previousValue || '';
                }
            });
        }
        updateDualCitizenship();
        if (citizenship) citizenship.addEventListener('change', updateDualCitizenship);
        if (pagibigInput) {
            pagibigInput.addEventListener('focus', function () {
                if (this.value === 'N/A') this.value = '';
            });
            pagibigInput.addEventListener('blur', function () {
                if (!this.value.trim()) this.value = 'N/A';
            });
        }
        form.addEventListener('invalid', function (event) {
            var section = event.target.closest('[data-pds-step]');
            if (section) showStep(section.dataset.pdsStep, false);
        }, true);
        form.addEventListener('input', function (event) {
            var input = event.target;
            if (input.matches('[data-pds-uppercase]')) {
                var start = input.selectionStart, end = input.selectionEnd;
                input.value = input.value.toLocaleUpperCase();
                if (start !== null && end !== null) input.setSelectionRange(start, end);
                formatDigits(input);
            }
            if (input.matches('[data-pds-entry-input]')) syncEntryValue(input.closest('[data-pds-entry-editor]'), input);
            changed = true;
        });
        // Add row: a copy of the table's empty row, numbered after the last one.
        form.addEventListener('click', function (event) {
            var addEntry = event.target.closest('[data-pds-entry-add]');
            if (addEntry) {
                var editor = addEntry.closest('[data-pds-entry-editor]');
                var list = editor.querySelector('[data-pds-entry-list]');
                var template = editor.querySelector('template[data-pds-entry-template]');
                var next = Number(list.dataset.next || 1);
                list.insertAdjacentHTML('beforeend', template.innerHTML.replace(/__n__/g, String(next)));
                list.dataset.next = String(next + 1);
                var addedInput = list.lastElementChild.querySelector('[data-pds-entry-input]');
                changed = true;
                renumberEntries(editor);
                syncEntryValue(editor, addedInput);
                addedInput.focus();
                return;
            }
            var removeEntry = event.target.closest('[data-pds-entry-remove]');
            if (removeEntry) {
                var editorForRemove = removeEntry.closest('[data-pds-entry-editor]');
                var entryList = editorForRemove.querySelector('[data-pds-entry-list]');
                var entryItem = removeEntry.closest('[data-pds-entry-item]');
                var entryInputs = entryList.querySelectorAll('[data-pds-entry-input]');
                if (entryInputs.length === 1) {
                    entryInputs[0].value = '';
                    entryInputs[0].focus();
                } else {
                    entryItem.remove();
                    renumberEntries(editorForRemove);
                    entryList.querySelector('[data-pds-entry-input]').focus();
                }
                changed = true;
                syncEntryValue(editorForRemove);
                return;
            }
            var step = event.target.closest('[data-pds-step-target]');
            if (step) {
                showStep(step.dataset.pdsStepTarget, true);
                return;
            }
            var copy = event.target.closest('[data-pds-copy-from]');
            if (copy) {
                // Same as residential: each permanent address part gets the residential one.
                var from = copy.dataset.pdsCopyFrom, to = copy.dataset.pdsCopyTo;
                form.querySelectorAll('[name^="pds[' + from + '"]').forEach(function (input) {
                    var target = form.querySelector('[name="' + input.name.replace('pds[' + from, 'pds[' + to) + '"]');
                    if (target) target.value = input.value;
                });
                changed = true;
                return;
            }
            var add = event.target.closest('[data-pds-add]');
            if (add) {
                var key = add.dataset.pdsAdd;
                var template = form.querySelector('template[data-pds-row="' + key + '"]');
                var list = form.querySelector('[data-pds-table="' + key + '"]');
                var next = Number(add.dataset.next || 0);
                var empty = list.querySelector('.pds-record-empty');
                if (empty) empty.remove();
                list.insertAdjacentHTML('beforeend', template.innerHTML.replace(/__i__/g, String(next)).replace(/__n__/g, String(next + 1)));
                add.dataset.next = String(next + 1);
                changed = true;
                var first = list.lastElementChild.querySelector('input, select');
                if (first) first.focus();
                return;
            }
            var remove = event.target.closest('[data-pds-remove]');
            if (remove) {
                var record = remove.closest('[data-pds-record]');
                var recordList = remove.closest('[data-pds-table]');
                record.remove();
                if (recordList && !recordList.querySelector('[data-pds-record]')) {
                    var message = document.createElement('p');
                    message.className = 'pds-record-empty';
                    message.textContent = recordList.dataset.emptyMessage || 'No entries yet.';
                    recordList.appendChild(message);
                }
                changed = true;
            }
        });
        // Leaving with unsaved changes asks first.
        form.addEventListener('submit', function () {
            entryEditors.forEach(function (editor) { syncEntryValue(editor); });
            if (pagibigInput && !pagibigInput.value.trim()) pagibigInput.value = 'N/A';
            updateDualCitizenship();
            changed = false;
        });
        window.addEventListener('beforeunload', function (event) { if (changed) { event.preventDefault(); event.returnValue = ''; } });
    }());
</script>
<?php else: ?>
    <?php if (!$printing) record_change_card($pdsId, $isAdmin); ?>
</div>
<?php if ($printing): ?>
<script>
    // Opened with Print: show the browser's print window once, and take ?print off the address so a reload doesn't print again.
    (function () {
        var url = new URL(window.location.href);
        url.searchParams.delete('print');
        window.history.replaceState(null, '', url.toString());
        window.addEventListener('load', function () { window.print(); });
    }());
</script>
<?php endif; ?>
<?php endif; ?>
<?php endif; ?>
