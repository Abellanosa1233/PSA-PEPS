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
    employee_directory($state, 'pds');
    record_change_hr_card((int) $state['user']['id']);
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
    echo '<dt><label for="' . h($id) . '">' . $itemLabel($field, $field['label']) . ($required ? ' *' : '') . '</label></dt><dd>';
    if ($type === 'select') {
        echo '<select class="input" id="' . h($id) . '" name="' . h($name) . '"><option value="">—</option>';
        foreach ($field['options'] as $option) echo '<option' . ($option === $value ? ' selected' : '') . '>' . h($option) . '</option>';
        echo '</select>';
    } elseif ($type === 'textarea') {
        echo '<textarea class="input" id="' . h($id) . '" name="' . h($name) . '" rows="2" maxlength="' . (int) $max . '">' . h($value) . '</textarea>';
    } else {
        echo '<input class="input" id="' . h($id) . '" name="' . h($name) . '" type="' . ($type === 'date' ? 'date' : 'text') . '" value="' . h($value) . '" maxlength="' . (int) $max . '"'
            . (isset($field['placeholder']) ? ' placeholder="' . h($field['placeholder']) . '"' : '') . $required . '>';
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
        . (isset($column['placeholder']) ? ' placeholder="' . h($column['placeholder']) . '"' : '') . '>';
};
/* A PDS table: its rows (or the rows it starts with), and in editing, inputs with Add row / Remove. */
$tableBlock = function (array $table, array $section) use ($editing, $values, $person, $display, $cellInput, $itemLabel): void {
    $rows = is_array($values[$table['key']] ?? null) ? array_values($values[$table['key']]) : [];
    if (!$rows && !isset($values[$table['key']])) $rows = pds_starter_rows($table, $person);
    if (isset($table['label'])) echo '<div class="pds-group-head"><h4 class="pds-subhead">' . $itemLabel($table, $table['label']) . '</h4>' . (isset($table['note']) ? '<span class="muted">' . h($table['note']) . '</span>' : '') . '</div>';
    echo '<div class="table-wrap"><table class="data pds-table' . ($editing ? ' is-editing' : '') . '"' . ($editing ? ' data-pds-table="' . h($table['key']) . '"' : '') . '><thead><tr>';
    foreach ($table['columns'] as $column) echo '<th scope="col">' . h($column['label']) . '</th>';
    if ($editing) echo '<th scope="col"><span class="sr-only">Remove</span></th>';
    echo '</tr></thead><tbody>';
    foreach ($rows as $i => $row) {
        echo '<tr>';
        foreach ($table['columns'] as $column) {
            echo '<td data-label="' . h($column['label']) . '">' . ($editing ? $cellInput($table, $column, $row[$column['key']] ?? '', $i) : h($display($column, $row[$column['key']] ?? ''))) . '</td>';
        }
        if ($editing) echo '<td class="actions"><button type="button" class="sq" data-pds-remove aria-label="Remove this row" title="Remove this row">' . icon('trash', 14) . '</button></td>';
        echo '</tr>';
    }
    if (!$rows && !$editing) echo '<tr><td colspan="' . count($table['columns']) . '" class="muted">' . h($table['empty']) . '</td></tr>';
    echo '</tbody></table></div>';
    if ($editing) {
        // The row Add row copies; __i__ becomes the next row number.
        echo '<template data-pds-row="' . h($table['key']) . '"><tr>';
        foreach ($table['columns'] as $column) echo '<td data-label="' . h($column['label']) . '">' . $cellInput($table, $column, '', '__i__') . '</td>';
        echo '<td class="actions"><button type="button" class="sq" data-pds-remove aria-label="Remove this row" title="Remove this row">' . icon('trash', 14) . '</button></td></tr></template>';
        echo '<button type="button" class="btn sm pds-add-row" data-pds-add="' . h($table['key']) . '" data-next="' . count($rows) . '">' . icon('plus', 14) . ' Add ' . h(strtolower($table['label'] ?? $section['title'])) . ' row</button>';
    }
};
?>
<div class="page-head pds-page-head">
    <div>
        <?php // A plain Back button above the title, for people who don't use the breadcrumbs. ?>
        <?php if ($isAdmin && !$editing): // back to the list, keeping its search and filters ?>
            <a class="btn sm pds-back" href="<?= h(page_url('pds', $listFilters)) ?>"><?= icon('arrowLeft', 15) ?> Back to all employees</a>
        <?php elseif (!$isAdmin && !$editing): // an employee reaches their PDS from My profile ?>
            <a class="btn sm pds-back" href="<?= h(page_url('my-profile') . '#pds') ?>"><?= icon('arrowLeft', 15) ?> Back to My profile</a>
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
    <?php foreach (pds_schema() as $section): ?>
        <section class="card pds-section" id="pds-<?= h($section['key']) ?>">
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
        // Add row: a copy of the table's empty row, numbered after the last one.
        form.addEventListener('click', function (event) {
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
                var body = form.querySelector('table[data-pds-table="' + key + '"] tbody');
                var next = Number(add.dataset.next || 0);
                body.insertAdjacentHTML('beforeend', template.innerHTML.replace(/__i__/g, String(next)));
                add.dataset.next = String(next + 1);
                changed = true;
                var first = body.lastElementChild.querySelector('input, select');
                if (first) first.focus();
                return;
            }
            var remove = event.target.closest('[data-pds-remove]');
            if (remove) { remove.closest('tr').remove(); changed = true; }
        });
        // Leaving with unsaved changes asks first.
        var changed = false;
        form.addEventListener('input', function () { changed = true; });
        form.addEventListener('submit', function () { changed = false; });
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
