<?php
declare(strict_types=1);

/* The Special Order document (Misamis Oriental PSO template): the Special Order, the
   Request for Travel Authority and the list of official participants. One renderer draws it for
   printing and, with $edit, as HR's editor: the same pages, typed on in place, so what HR sees is
   exactly what prints. Styles: assets/css/special-order.css; editing: assets/js/so-editor.js. */

function so_document_assets(bool $edit = false): void
{
    echo '<link rel="stylesheet" href="' . h(versioned_asset('assets/css/special-order.css')) . '">';
    if ($edit) {
        echo '<script src="' . h(versioned_asset('assets/js/so-pdf.js')) . '" defer></script>';
        echo '<script src="' . h(versioned_asset('assets/js/so-export.js')) . '" defer></script>';
        echo '<script src="' . h(versioned_asset('assets/js/so-editor.js')) . '" defer></script>';
    }
}

/* $export: PDF, Word and Print, once the Secretary approved the SO for printing. */
function so_format_toolbar(bool $export = true): void
{
    if (!function_exists('icon')) require_once __DIR__ . '/icons.php';
    echo '<div class="so-format-toolbar" role="toolbar" aria-label="Text formatting">'
        . '<span class="so-tool-group" role="group" aria-label="History">'
        . '<button type="button" data-so-action="undo" aria-label="Undo" title="Undo">↶</button>'
        . '<button type="button" data-so-action="redo" aria-label="Redo" title="Redo">↷</button></span>'
        . '<span class="so-tool-group" role="group" aria-label="Text style">'
        . '<button type="button" data-so-action="bold" aria-label="Bold" title="Bold"><b>B</b></button>'
        . '<button type="button" data-so-action="italic" aria-label="Italic" title="Italic"><i>I</i></button>'
        . '<button type="button" data-so-action="underline" aria-label="Underline" title="Underline"><u>U</u></button>'
        . '<label class="so-color-control" title="Text color">A <input type="color" value="#000000" data-so-color="foreColor" aria-label="Text color"></label>'
        . '<label class="so-color-control" title="Highlight color">▰ <input type="color" value="#fff200" data-so-color="hiliteColor" aria-label="Highlight color"></label>'
        . '<button type="button" data-so-action="removeFormat" aria-label="Clear formatting" title="Clear formatting">Tx</button></span>'
        . '<span class="so-tool-group" role="group" aria-label="Insert">'
        . '<button type="button" data-so-action="link" aria-label="Insert link" title="Insert link">↗</button>'
        . '<button type="button" data-so-action="image" aria-label="Insert image" title="Insert image">▧</button></span>'
        . '<span class="so-tool-group" role="group" aria-label="Paragraph and lists">'
        . '<select data-so-align aria-label="Text alignment" title="Text alignment"><option value="justifyLeft">Align left</option><option value="justifyCenter">Center</option><option value="justifyRight">Align right</option><option value="justifyFull">Justify</option></select>'
        . '<select data-so-font-size aria-label="Font size" title="Font size"><option value="">Size</option>'
        . implode('', array_map(function ($pt) { return '<option value="' . $pt . '">' . $pt . ' pt</option>'; }, SO_FONT_SIZES)) . '</select>'
        . '<select data-so-line-height aria-label="Line spacing" title="Line spacing"><option value="1">1.0</option><option value="1.15" selected>1.15</option><option value="1.5">1.5</option><option value="2">2.0</option></select>'
        . '<button type="button" data-so-action="insertLineBreak" aria-label="Insert line break" title="Insert line break">↵</button>'
        . '<button type="button" data-so-action="insertParagraph" aria-label="Start a new paragraph" title="Start a new paragraph">¶</button>'
        . '<button type="button" data-so-action="checklist" aria-label="Insert checklist item" title="Insert checklist item">☐</button>'
        . '<button type="button" data-so-action="insertUnorderedList" aria-label="Bulleted list" title="Bulleted list">•≡</button>'
        . '<button type="button" data-so-action="insertOrderedList" aria-label="Numbered list" title="Numbered list">1≡</button>'
        . '<button type="button" data-so-action="outdent" aria-label="Decrease indent" title="Decrease indent">⇤</button>'
        . '<button type="button" data-so-action="indent" aria-label="Increase indent" title="Increase indent">⇥</button></span>'
        . (!$export ? '' : '<span class="so-tool-group" role="group" aria-label="Export and print">'
        . '<button type="button" data-so-export-pdf aria-label="Download as PDF" title="Download the current document as a PDF">PDF</button>'
        . '<button type="button" data-so-export-docx aria-label="Download Word document" title="Download Word document">DOCX</button>'
        . '<button type="button" data-so-print aria-label="Print preview" title="Print preview" class="so-tool-icon">' . icon('printer', 16) . '<span>Print</span></button></span>')
        . '<input type="file" accept="image/png,image/jpeg,image/webp" data-so-image hidden>'
        . '</div>';
}

function so_letterhead(string $company, string $office, bool $edit = false): void
{
    echo '<header class="letterhead"><img class="seal" src="assets/psa-logo.svg" alt="">'
        . '<div class="lh-text"><span class="lh-republic">Republic of the Philippines</span>'
        . '<span class="lh-name">' . h($company) . '</span>';
    // The office line is this system's office, Misamis Oriental (special_order_defaults): shown, not typed.
    if ($office !== '') echo '<span class="lh-office">' . special_order_rich_html($office) . '</span>';
    echo '</div><img class="bp" src="' . h(special_order_header_logo_source()) . '" alt="Administration logo"></header>';
}

function so_footer(string $text, bool $edit = false): void
{
    $fixedAddress = special_order_fixed_footer();
    echo '<footer class="foot"><img src="assets/coe-footer-certification.png" alt="PSA certification marks">'
        . '<div class="foot-text">' . nl2br(h($fixedAddress)) . '</div></footer>';
}

/* A piece of text on the document: plain when printing, typed on in place when editing. */
function so_text(bool $edit, string $name, string $value, string $tag = 'span', string $class = '', string $placeholder = ''): string
{
    if (!$edit) return '<' . $tag . ($class !== '' ? ' class="' . h($class) . '"' : '') . '>' . special_order_rich_html($value) . '</' . $tag . '>';
    return '<' . $tag . ' class="so-edit' . ($class !== '' ? ' ' . h($class) : '') . '" contenteditable="true" spellcheck="true" data-name="' . h($name) . '"'
        . ' data-placeholder="' . h($placeholder) . '" role="textbox" aria-label="' . h($placeholder ?: $name) . '">' . special_order_rich_html($value) . '</' . $tag . '>';
}

/* Screen-only pickers beside Plate Number and Driver/s: choosing one fills the field and ticks
   "With official vehicle". The field stays editable, so "see attached list" can still be typed. */
function so_vehicle_picker(): string
{
    $options = '';
    foreach (official_vehicles() as $v) {
        $options .= '<option value="' . h($v['plate']) . '">' . h($v['plate'] . ($v['name'] !== '' ? ' – ' . $v['name'] : '')) . '</option>';
    }
    return '<select class="so-pick" data-so-pick="plate" aria-label="Choose an official vehicle" title="Choose an official vehicle">'
        . '<option value="">' . ($options !== '' ? 'Choose vehicle…' : 'No vehicles listed yet') . '</option>' . $options . '</select>';
}

function so_driver_picker(): string
{
    $options = '';
    foreach (official_drivers() as $name) $options .= '<option value="' . h($name) . '">' . h($name) . '</option>';
    return '<select class="so-pick" data-so-pick="driver" aria-label="Add a driver" title="Add a driver">'
        . '<option value="">' . ($options !== '' ? 'Add driver…' : 'No drivers yet (position: AA IV – Driver)') . '</option>' . $options . '</select>';
}

function so_body_html(string $body): string
{
    if (preg_match('/<\/?(?:b|strong|i|em|u|br|p|div|span|ul|ol|li|a|img|font|blockquote)\b/i', $body)) return special_order_sanitize_rich_html($body);
    $paragraphs = preg_split('/\R{2,}/', trim($body));
    return implode('', array_map(function ($paragraph) {
        return '<p class="para">' . special_order_rich_html($paragraph) . '</p>';
    }, $paragraphs));
}

/* An RTA box: shows X when ticked; a real checkbox (or radio) when editing. */
function so_box(bool $edit, string $name, bool $on, string $value = '1', string $type = 'checkbox'): string
{
    if (!$edit) return '<span class="box">' . ($on ? 'X' : '') . '</span>';
    return '<label class="box so-box"><input type="' . $type . '" name="' . h($name) . '" value="' . h($value) . '"' . ($on ? ' checked' : '') . '><span>X</span></label>';
}

function so_recipient_block(bool $edit, string $value, bool $auto = false): string
{
    $rich = preg_match('/<\/?(?:b|strong|i|em|u|br|p|div|span|ul|ol|li|a|img|font|blockquote)\b/i', $value) === 1;
    if ($rich) {
        $class = 'so-recipient-list' . ($edit ? ' so-edit' : '');
        return '<div class="' . $class . '"' . ($edit ? ' contenteditable="true" spellcheck="true" data-name="to" data-auto-recipient="' . ($auto ? '1' : '0') . '" data-placeholder="Recipient name(s) or all concerned officials and personnel" role="textbox" aria-label="To"' : '') . '>'
            . special_order_sanitize_rich_html($value) . '</div>';
    }
    $entries = preg_split('/\n\s*\n/', trim($value));
    $parts = [];
    foreach ($entries as $entry) {
        $lines = preg_split('/\R/', trim($entry));
        if (count($lines) > 1 && trim($lines[0]) !== '') {
            $parts[] = '<b>' . h(trim(array_shift($lines))) . '</b><br><span>' . h(implode(' ', array_map('trim', $lines))) . '</span>';
        } elseif (trim($entry) !== '') {
            $parts[] = h(trim($entry));
        }
    }
    $class = 'so-recipient-list' . ($edit ? ' so-edit' : '');
    if (!$edit) return '<div class="' . $class . '">' . implode('<br><br>', $parts) . '</div>';
    return '<div class="' . $class . '" contenteditable="true" spellcheck="true" data-name="to"'
        . ' data-auto-recipient="' . ($auto ? '1' : '0') . '" data-placeholder="Recipient name(s) or all concerned officials and personnel" role="textbox" aria-label="To">'
        . implode('<br><br>', $parts) . '</div>';
}

/* The three pages. $edit adds the editing controls; $employees (edit only) are the people who can be added. */
/* An ACCOMMODATION or TRAVEL TIME cell in the editor: the person's single choice and, with two or more
   day groups, one choice for each day they are on in its place (so-editor.js syncDayChoices). */
function so_day_choice_cell(string $kind, string $class, array $values, string $value, string $label, array $p, array $editDays, array $dayKeys): void
{
    $multi = count($editDays) > 1;
    $id = (string) $p['empId'];
    $options = function (string $chosen) use ($values) { foreach ($values as $v) echo '<option', $v === $chosen ? ' selected' : '', '>', $v, '</option>'; };
    echo '<td class="', $class, '"><select class="so-select" data-', $kind, $multi ? ' hidden' : '', '>';
    $options($value);
    echo '</select>';
    foreach ($editDays as $k => $g) {
        $on = $multi && in_array($id, $g['people'], true);
        echo '<label class="so-day-choice" data-day-key="', h($dayKeys[$k]), '"', $on ? '' : ' hidden', '><span data-day-short>', $k + 1, '</span>',
            '<select class="so-select" data-', $kind, '-day aria-label="', $label, ' on day group ', $k + 1, '">';
        $options($g[$kind][$id] ?? $value);
        echo '</select></label>';
    }
    echo '</td>';
}

function so_pages(array $doc, bool $edit = false, array $employees = [], bool $editParticipants = true): void
{
    $m = $doc['meta'];
    $many = count($doc['participants']) > 1;
    $where = $doc['destination'] !== '' ? ', at ' . $doc['destination'] : '';
    $dates = special_order_dates_text($doc['start'], $doc['end']);
    $participantEdit = $edit && $editParticipants; // add/remove people: HR
    $travelEdit = $edit; // accommodation and travel time: anyone editing the SO
    $date = $m['issueDate'];
    $routing = [];
    foreach (preg_split('/\R/', (string) $m['routing']) as $line) {
        $parts = array_map('trim', explode('|', $line, 2));
        if ($parts[0] !== '') $routing[] = [$parts[0], $parts[1] ?? ''];
    }
    if ($edit) while (count($routing) < 3) $routing[] = ['', ''];
    $t = function (string $name, string $value, string $tag = 'span', string $class = '', string $placeholder = '') use ($edit) {
        return so_text($edit, $name, $value, $tag, $class, $placeholder);
    };
    // The signatory, mirrored on the RTA's FOR block while HR types it on page 1.
    $mirror = function (string $name, string $value) use ($edit) {
        return $edit ? '<span data-mirror="' . h($name) . '">' . special_order_rich_html($value) . '</span>' : special_order_rich_html($value);
    };
    ?>
    <article class="so-sheet so-p1">
        <?php so_letterhead($doc['company'], $doc['office'], $edit); ?>
        <?php if ($edit || $m['refNo'] !== ''): ?><p class="ref">Reference No. <?= $t('refNo', $m['refNo'], 'span', '', '27PSO43-TO-0001') ?></p><?php endif; ?>
        <p class="so-no">SPECIAL ORDER NO. <?= $t('soNumber', $doc['number'], 'span', '', '2027-0001') ?></p>
        <div class="lines">
            <span>TO</span><span>:</span><?= $edit ? '<div data-auto-recipient="1" data-home-office="' . h(system_office()) . '" data-all-concerned="' . h(special_order_all_concerned()) . '" title="Follows the list of participants: add or remove people there">' . so_recipient_block(false, $m['to']) . '</div>' : so_recipient_block(false, $m['to']) ?>
            <span>SUBJECT</span><span>:</span><?= $t('subject', $m['subject'], 'span', '', 'Subject') ?>
            <span>DATE</span><span>:</span><?= $edit ? $t('issueDate', $date, 'span', '', 'July 30, 2026') : '<span>' . special_order_rich_html($date) . '</span>' ?>
        </div>
        <?php if ($edit): ?>
            <div class="body"><?= $t('soBody', $doc['body'], 'div', 'so-body-edit', 'Order text') ?></div>
        <?php else: ?>
            <div class="body so-body-print"><?= so_body_html($doc['body']) ?></div>
        <?php endif; ?>
        <?php if ($m['forLine'] !== ''): ?><p class="for-line so-upper"><?= $t('forLine', $m['forLine'], 'span', '', 'FOR THE REGIONAL DIRECTOR') ?></p><?php endif; ?>
        <div class="signatory">
            <?php /* Locked to the CSS position (special_order_locked_signatory): shown, never typed. */ ?>
            <b class="so-upper"><?= so_text(false, 'signatoryName', $doc['signatoryName']) ?></b>
            <span><?= so_text(false, 'signatoryTitle', $doc['signatoryTitle']) ?></span>
            <?php if ($m['signatoryDesignation'] !== ''): ?><?= so_text(false, 'signatoryDesignation', $m['signatoryDesignation']) ?><?php endif; ?>
        </div>
        <?php if ($edit || $m['initials'] !== ''): ?><p class="initials"><?= $t('initials', $m['initials'], 'span', '', 'Initials') ?></p><?php endif; ?>
        <?php so_footer($m['footer'], $edit); ?>
    </article>

    <article class="so-sheet memo">
        <?php so_letterhead($doc['company'], $doc['office']); ?>
        <p class="memo-title">MEMORANDUM</p>
        <div class="lines">
            <span>FOR</span><span>:</span>
            <span><b class="so-upper"><?= $mirror('signatoryName', $doc['signatoryName']) ?></b><br><?= $mirror('signatoryTitle', $doc['signatoryTitle']) ?><br><?= $mirror('signatoryDesignation', $m['signatoryDesignation']) ?></span>
            <span>SUBJECT</span><span>:</span><span class="u">Request for Travel Authority</span>
            <span>DATE</span><span>:</span><?= $mirror('issueDate', $date) ?>
        </div>
        <?php [$memoBefore, $memoAfter] = special_order_memo_parts($doc); ?>
        <div class="body"<?= $edit ? ' data-memo-before="' . h($memoBefore) . '" data-memo-after="' . h($memoAfter) . '"' : '' ?>><?= $t('memoBody', $m['memoBody'], $edit ? 'div' : 'p', 'para', 'Travel authority request') ?></div>
        <div class="checks vehicle">
            <div class="check"><?= so_box($edit, 'vehicle', $m['vehicle'] === 'official', 'official', 'radio') ?><span>With official vehicle (car/motorcycle)</span></div>
            <p class="vehicle-note">Plate Number: <?= $t('plate', $edit ? ($m['vehicle'] === 'official' ? $m['plate'] : '') : ($m['vehicle'] === 'official' ? ($m['plate'] ?: 'see attached list') : ''), 'span', '', 'see attached list') ?><?= $edit ? so_vehicle_picker() : '' ?><br>Driver/s: <?= $t('driver', $edit ? ($m['vehicle'] === 'official' ? $m['driver'] : '') : ($m['vehicle'] === 'official' ? ($m['driver'] ?: 'see attached list') : ''), 'span', '', 'see attached list') ?><?= $edit ? so_driver_picker() : '' ?></p>
            <div class="check"><?= so_box($edit, 'vehicle', $m['vehicle'] !== 'official', 'none', 'radio') ?><span>Without official vehicle (car/motorcycle)</span></div>
            <?php
            // Without an official vehicle: how they travel, and (optional) the plate and driver of a personal vehicle.
            $none = $m['vehicle'] !== 'official';
            $own = [
                'transport' => ['Mode of transportation', 'e.g. public utility vehicle / personal vehicle'],
                'personalPlate' => ['Plate Number', 'if personal vehicle'],
                'personalDriver' => ['Driver/s', 'if personal vehicle'],
            ];
            $lines = [];
            foreach ($own as $key => [$label, $hint]) {
                $value = $none ? (string) ($m[$key] ?? '') : '';
                if ($edit || $value !== '') $lines[] = $label . ': ' . $t($key, $value, 'span', '', $hint);
            }
            ?>
            <?php if ($lines): ?><p class="vehicle-note"><?= implode('<br>', $lines) ?></p><?php endif; ?>
        </div>
        <p class="para second">It is also requested that the concerned officials/employees be entitled to payment/reimbursement of the following chargeable to general fund:</p>
        <?php if (count(array_filter($doc['participants'], function ($p) { return $p['type'] === 'Regular'; }))): ?>
            <div class="checks allowances"><div class="check"><?= so_box($edit, 'allowances', (bool) $m['allowances']) ?><span>Traveling allowance as per EO No. 298 series of 2004 / EO No. 77 series of 2019</span></div></div>
            <div class="stack">
                <div class="check"><?= so_box($edit, 'meals', (bool) $m['meals']) ?><span>Meals</span></div>
                <div class="check"><?= so_box($edit, 'incidental', (bool) $m['incidental']) ?><span>Incidental Expenses</span></div>
                <div class="check"><?= so_box($edit, 'lodging', (bool) $m['lodging']) ?><span>Lodging (Hotel Accommodation)</span></div>
            </div>
        <?php endif; ?>
        <div class="checks expenses">
            <div class="check"><?= so_box($edit, 'expenses', (bool) $m['expenses']) ?><span>Traveling Expenses</span></div>
            <div class="check"><?= so_box($edit, 'otherExpenses', !empty($m['otherExpenses'])) ?><span>Other Expenses</span></div>
        </div>
        <div class="stack second">
            <div class="check"><?= so_box($edit, 'terminal', (bool) $m['terminal']) ?><span>Terminal Fees</span></div>
            <div class="check"><?= so_box($edit, 'fuel', (bool) $m['fuel']) ?><span>Fuel Expenses</span></div>
            <?php $othersOn = isset($m['othersOn']) ? (bool) $m['othersOn'] : $m['others'] !== ''; /* SOs saved before the box was clickable: ticked when "specify" was filled in. */ ?>
            <div class="check"><?= so_box($edit, 'othersOn', $othersOn) ?><span>Others, specify<?= $edit || $m['others'] !== '' ? ': ' : '' ?><?= $t('others', $m['others'], 'span', '', 'specify') ?></span></div>
        </div>
        <p class="para consider">For your consideration,</p>
        <div class="prepared">
            <b class="so-upper"><?= $t('preparedName', $edit ? $m['preparedName'] : ($m['preparedName'] ?: '____________________'), 'span', '', 'NAME OF THE REQUESTING OFFICER') ?></b>
            <?php if ($edit || $m['preparedTitle'] !== ''): ?><?= $t('preparedTitle', $m['preparedTitle'], 'span', '', 'Position, division') ?><?php endif; ?>
        </div>
        <?php if ($routing): ?>
            <table class="routing" <?= $edit ? 'data-routing' : '' ?>>
                <tr><th>DESIGNATION</th><th>INITIAL</th><th>DATE</th></tr>
                <?php foreach ($routing as [$designation, $initial]): ?>
                    <tr><td><?= $t('routingDesignation[]', $designation, 'span', '', 'ADAS III') ?></td><td><?= $t('routingInitial[]', $initial, 'span', '', 'KJC') ?></td><td><?= h($doc['issued']->format('m/d/Y')) ?></td></tr>
                <?php endforeach; ?>
            </table>
        <?php endif; ?>
        <?php so_footer($m['footer']); ?>
    </article>

    <article class="so-sheet participants-sheet">
        <?php so_letterhead($doc['company'], $doc['office']); ?>
        <p class="list-title">“LIST OF OFFICIAL PARTICIPANTS FOR <?= h(mb_strtoupper($doc['purpose'])) ?>”</p>
        <?php
        $days = $doc['days'] ?? [];
        // One table: in the editor always (with the days each person attends), on paper when there are no day groups.
        // With day groups, the paper list has one table per group, as on the regional SO No. 2026-530.
        $sections = !$travelEdit && $days
            ? array_map(function ($g) use ($doc) {
                $list = array_values(array_filter($doc['participants'], function ($p) use ($g) { return in_array((string) $p['empId'], $g['people'], true); }));
                foreach ($list as &$p) { // their own accommodation and travel time that day
                    $p['accommodation'] = $g['acc'][(string) $p['empId']] ?? $p['accommodation'];
                    $p['travelTime'] = $g['tt'][(string) $p['empId']] ?? $p['travelTime'];
                }
                unset($p);
                return [special_order_day_label($doc['start'], $g['start'], $g['end']), $list];
            }, $days)
            : [[mb_strtoupper($dates), $doc['participants']]];
        // The editor's day groups: the stored ones, or one covering the whole SO.
        $editDays = $days ?: [['start' => $doc['start'], 'end' => $doc['end'], 'people' => array_map('strval', array_column($doc['participants'], 'empId'))]];
        $dayKeys = array_map(function ($i) { return 'g' . $i; }, array_keys($editDays));
        ?>
        <?php if ($travelEdit): ?>
            <div class="so-days" data-so-days data-so-start="<?= h($doc['start']) ?>" data-so-end="<?= h((string) ($doc['end'] ?: $doc['start'])) ?>">
                <div class="so-days-head"><strong>Days</strong> <button class="so-days-add" type="button" data-day-add>+ Add day group</button></div>
                <ol class="so-days-list" data-day-list>
                    <?php foreach ($editDays as $i => $g): ?>
                        <li data-day-key="<?= h($dayKeys[$i]) ?>">
                            <span class="so-day-name" data-day-name><?= h(special_order_day_label($doc['start'], $g['start'], $g['end'])) ?></span>
                            <input type="date" data-day-start value="<?= h($g['start']) ?>" min="<?= h($doc['start']) ?>" max="<?= h((string) ($doc['end'] ?: $doc['start'])) ?>" aria-label="First day of this group">
                            <span>to</span>
                            <input type="date" data-day-end value="<?= h((string) ($g['end'] ?? '')) ?>" min="<?= h($doc['start']) ?>" max="<?= h((string) ($doc['end'] ?: $doc['start'])) ?>" aria-label="Last day of this group (if more than one)">
                            <button type="button" class="so-remove" data-day-remove title="Remove this day group" aria-label="Remove this day group">×</button>
                        </li>
                    <?php endforeach; ?>
                </ol>
                <small>One group: everyone travels on all the SO's dates and the list prints as one table. With two or more, tick each person's days in the DAYS column and choose their accommodation and travel time for each day (e.g. LIVE-IN, EXCLUSIVE on day 2); the printed list has one table per day group.</small>
            </div>
        <?php endif; ?>
        <?php foreach ($sections as [$heading, $list]): ?>
        <p class="day"><?= h($heading) ?>:</p>
        <table class="participants" <?= $travelEdit ? 'data-participants' : '' ?>>
            <colgroup><col class="c1"><col class="c2"><col class="c3"><col class="c4"><col class="c5"><?php if ($travelEdit): ?><col class="c6"><?php endif; ?></colgroup>
            <thead><tr><th>NAME</th><th>OFFICE/PSO</th><th>POSITION</th><th>ACCOMMODATION</th><th>TRAVEL TIME</th><?php if ($travelEdit): ?><th class="so-days-col">DAYS</th><?php endif; ?></tr></thead>
            <tbody>
            <?php
            $spans = [];
            for ($i = 0, $n = count($list); $i < $n; $i = $j) {
                for ($j = $i + 1; $j < $n && !$travelEdit && $list[$j]['travelTime'] === $list[$i]['travelTime']; $j++);
                $spans[$i] = $j - $i;
            }
            foreach ($list as $i => $p): ?>
                <tr data-emp="<?= h((string) $p['empId']) ?>" data-type="<?= h((string) ($p['type'] ?? '')) ?>"<?= $p['requester'] ? ' data-requester' : '' ?><?= !empty($p['guest']) ? ' data-guest data-guest-name="' . h($p['name']) . '" data-guest-office="' . h($p['office']) . '" data-guest-title="' . h($p['title']) . '"' : '' ?>>
                    <td><?= h($p['name']) ?><?php if ($participantEdit && !empty($p['guest'])): ?><button type="button" class="so-guest-edit" title="Change this person" aria-label="Change <?= h($p['name']) ?>">✎</button><?php endif; ?><?php if ($participantEdit && !$p['requester']): ?><button type="button" class="so-remove" title="Remove from this SO" aria-label="Remove <?= h($p['name']) ?>">×</button><?php endif; ?></td>
                    <td><?= h($p['office']) ?></td>
                    <td><?= h($p['title']) ?></td>
                    <?php if ($travelEdit): ?>
                        <?php so_day_choice_cell('acc', 'c', ['LIVE-OUT', 'LIVE-IN'], $p['accommodation'], 'Accommodation', $p, $editDays, $dayKeys); ?>
                        <?php so_day_choice_cell('tt', 'mid', ['INCLUSIVE', 'EXCLUSIVE'], $p['travelTime'], 'Travel time', $p, $editDays, $dayKeys); ?>
                        <td class="so-days-col" data-days-cell><?php foreach ($editDays as $k => $g): ?><label class="so-day-tick" data-day-key="<?= h($dayKeys[$k]) ?>"><input type="checkbox" data-day-check<?= in_array((string) $p['empId'], $g['people'], true) ? ' checked' : '' ?>><span data-day-short><?= $k + 1 ?></span></label><?php endforeach; ?></td>
                    <?php else: ?>
                        <td class="c"><?= h($p['accommodation']) ?></td>
                        <?php if (isset($spans[$i])): ?><td class="mid" rowspan="<?= $spans[$i] ?>"><?= h($p['travelTime']) ?></td><?php endif; ?>
                    <?php endif; ?>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php endforeach; ?>
        <?php if ($participantEdit): ?>
            <div class="so-add-participant">
                <label>Add a participant
                    <select data-add-participant>
                        <option value="">Choose an employee…</option>
                        <?php foreach ($employees as $e): ?>
                            <option value="<?= (int) $e['id'] ?>" data-name="<?= h($e['lastName'] . ', ' . $e['firstName']) ?>" data-office="<?= h(special_order_employee_office($e)) ?>" data-title="<?= h($e['title']) ?>" data-type="<?= h((string) ($e['type'] ?? '')) ?>"><?= h($e['lastName'] . ', ' . $e['firstName'] . ' — ' . $e['title']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <?php // A joint activity with another office: people who aren't employees here are typed in. ?>
                <fieldset class="so-add-guest" data-add-guest>
                    <legend>Add someone from another office or agency</legend>
                    <input type="text" data-guest-field="name" maxlength="120" placeholder="Name: Last, First M." aria-label="Name (Last, First M.)" aria-required="true">
                    <select data-guest-field="office" aria-label="Office/PSO">
                        <option value="">Office/PSO…</option>
                        <?php foreach (PSA_BRANCHES as $code => $branchLabel): if ($code === system_office()) continue; ?><option value="<?= h($code) ?>"><?= h($branchLabel) ?></option><?php endforeach; ?>
                        <option value="__other">Other (type it)…</option>
                    </select>
                    <select data-guest-field="title" aria-label="Position">
                        <option value="">Position…</option>
                        <?php foreach (psa_positions_by_rank() as $position): // highest rank first ?><option><?= h($position) ?></option><?php endforeach; ?>
                        <option value="__other">Other (type it)…</option>
                    </select>
                    <?php // "Other": someone from outside PSA, or a position not on the list, typed in. ?>
                    <input type="text" class="so-guest-other-office" data-guest-other="office" maxlength="120" placeholder="Office or agency, e.g. DepEd Misamis Oriental" aria-label="Office or agency (typed)" hidden>
                    <input type="text" class="so-guest-other-title" data-guest-other="title" maxlength="120" placeholder="Position, e.g. School Principal" aria-label="Position (typed)" hidden>
                    <button type="button" class="so-days-add" data-guest-add>Add to the list</button>
                    <button type="button" class="so-days-add so-guest-cancel" data-guest-cancel hidden>Cancel</button>
                    <small data-guest-message aria-live="polite">For people from the other PSA offices of the region, or from outside PSA: choose “Other” to type their office or position. Employees of this office are added from the list above.</small>
                </fieldset>
            </div>
        <?php endif; ?>
        <?php so_footer($m['footer']); ?>
    </article>
    <?php
}
