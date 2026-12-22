<?php
/* Version 3 of the PDS page: the employee's PDS drawn exactly as HR's CS Form 212 (Revised 2026) template.

   api/lib/pds-form212.json is the template's own layout, generated from the workbook by
   tools/pds-form212-convert.php: for each sheet, its column widths and row heights, every cell with its
   style (assets/css/pds-form212.css) and text, and the tick boxes. Here the answers are written into
   their cells (pds_form212_answers()) and each sheet is drawn on its own A4 page, scaled to fit inside the
   template's margins. Pages 1–4 always; a continuation sheet (C5–C11) only when a table has more rows
   than its page holds, as the form says ("Continue on sheet C… if necessary"). */

function pds_form212_layout(): array
{
    static $layout = null;
    if ($layout === null) {
        $layout = json_decode((string) file_get_contents(__DIR__ . '/../../api/lib/pds-form212.json'), true) ?: [];
    }
    return $layout;
}

/* A date as the form writes it: dd/mm/yyyy. Anything else (Present, a year) as it is. */
function pds_form212_date(string $value): string
{
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    return $d && $d->format('Y-m-d') === $value ? $d->format('d/m/Y') : $value;
}

/* Where each answer goes: ['C1' => ['D10' => 'Santos', ...]], the ticked boxes by linked cell
   (['C1' => ['J13' => true]]), and the continuation sheets needed. $values as pds_values() gives them. */
function pds_form212_answers(array $values): array
{
    $text = [];
    $ticks = [];
    $sheets = ['C1', 'C2', 'C3', 'C4'];
    $v = function (string $key) use ($values): string { return trim((string) ($values[$key] ?? '')); };
    $put = function (string $sheet, string $cell, string $value) use (&$text): void { if ($value !== '') $text[$sheet][$cell] = $value; };
    $date = function (string $key) use ($v): string { return pds_form212_date($v($key)); };

    // I. Personal information (page 1)
    $cells = ['D10' => 'surname', 'D11' => 'firstName', 'N11' => 'nameExtension', 'D12' => 'middleName', 'D15' => 'birthPlace',
        'D22' => 'height', 'D24' => 'weight', 'D25' => 'bloodType', 'D27' => 'umid', 'D29' => 'pagibig', 'D31' => 'philhealth',
        'D32' => 'philsys', 'D33' => 'tin', 'D34' => 'agencyNo',
        'I17' => 'resHouse', 'L17' => 'resStreet', 'I19' => 'resSubdivision', 'L19' => 'resBarangay', 'I22' => 'resCity', 'L22' => 'resProvince', 'I24' => 'resZip',
        'I25' => 'permHouse', 'L25' => 'permStreet', 'I27' => 'permSubdivision', 'L27' => 'permBarangay', 'I29' => 'permCity', 'L29' => 'permProvince', 'I31' => 'permZip',
        'I32' => 'telephone', 'I33' => 'mobile', 'I34' => 'email',
        // II. Family background
        'D36' => 'spouseSurname', 'D37' => 'spouseFirstName', 'H37' => 'spouseExtension', 'D38' => 'spouseMiddleName', 'D39' => 'spouseOccupation',
        'D40' => 'spouseEmployer', 'D41' => 'spouseBusinessAddress', 'D42' => 'spouseTelephone',
        'D44' => 'fatherSurname', 'D45' => 'fatherFirstName', 'H45' => 'fatherExtension', 'D46' => 'fatherMiddleName',
        'D48' => 'motherSurname', 'D49' => 'motherFirstName', 'D50' => 'motherMiddleName'];
    foreach ($cells as $cell => $key) $put('C1', $cell, $v($key));
    $put('C1', 'D13', $date('birthDate'));
    $ticks['C1']['D16'] = $v('sex') === 'Male';
    $ticks['C1']['E16'] = $v('sex') === 'Female';
    $civil = $v('civilStatus');
    $ticks['C1']['D17'] = $civil === 'Single';
    $ticks['C1']['E17'] = $civil === 'Married';
    $ticks['C1']['D18'] = $civil === 'Widow/er';
    $ticks['C1']['E19'] = $civil === 'Separated';
    $ticks['C1']['D20'] = in_array($civil, ['Solo Parent', 'Others'], true); // the form's "Other/s:", with what it is
    if ($civil === 'Solo Parent') $put('C1', 'E20', 'Solo Parent');
    $ticks['C1']['J13'] = $v('citizenship') === 'Filipino';
    $ticks['C1']['K13'] = $v('citizenship') === 'Dual citizenship';
    $ticks['C1']['L14'] = $v('dualBy') === 'Birth';
    $ticks['C1']['M14'] = $v('dualBy') === 'Naturalization';
    $text['C1']['@J16'] = $v('dualCountry'); // the country box (a dropdown on the form)

    // A table of answers: its rows go into the page's rows, the rest onto its continuation sheet.
    $rowsOf = function (string $key) use ($values): array { return is_array($values[$key] ?? null) ? array_values($values[$key]) : []; };
    $table = function (array $rows, string $sheet, array $lines, array $columns, ?string $more, array $moreLines, array $moreColumns) use (&$text, &$sheets): void {
        foreach ($rows as $i => $row) {
            if ($i < count($lines)) { $page = $sheet; $line = $lines[$i]; $cols = $columns; }
            elseif ($more !== null && $i - count($lines) < count($moreLines)) { $page = $more; $line = $moreLines[$i - count($lines)]; $cols = $moreColumns; if (!in_array($more, $sheets, true)) $sheets[] = $more; }
            else break;
            foreach ($cols as $col => $make) {
                $value = trim((string) $make($row));
                if ($value !== '') $text[$page][$col . $line] = $value;
            }
        }
    };
    $field = function (string $key, bool $isDate = false) { return function ($row) use ($key, $isDate) { $x = trim((string) ($row[$key] ?? '')); return $isDate ? pds_form212_date($x) : $x; }; };

    // 23. Children (page 1, rows 37–49; more on C7)
    $table($rowsOf('children'), 'C1', range(37, 49), ['I' => $field('name'), 'M' => $field('birthDate', true)],
        'C7', range(4, 23), ['I' => $field('name'), 'L' => $field('birthDate', true)]);

    // 26. Education: one row per level on page 1 (rows 55–59); a second school of the same level goes to C8.
    $levels = ['Elementary' => 55, 'Secondary' => 56, 'Vocational / trade course' => 57, 'College' => 58, 'Graduate studies' => 59];
    $eduCols = ['D' => $field('school'), 'G' => $field('degree'), 'J' => $field('from'), 'K' => $field('to'), 'L' => $field('units'), 'M' => $field('graduated'), 'N' => $field('honors')];
    $extra = [];
    $used = [];
    foreach ($rowsOf('education') as $row) {
        $line = $levels[$row['level'] ?? ''] ?? null;
        if ($line !== null && empty($used[$line])) {
            $used[$line] = true;
            foreach ($eduCols as $col => $make) { $x = trim((string) $make($row)); if ($x !== '') $text['C1'][$col . $line] = $x; }
        } else {
            $extra[] = $row;
        }
    }
    $table($extra, 'C8', range(6, 42), ['A' => $field('level')] + $eduCols, null, [], []);
    if ($extra && !in_array('C8', $sheets, true)) $sheets[] = 'C8';

    // 27. Eligibility (page 2, rows 5–11; more on C9)
    $table($rowsOf('eligibility'), 'C2', range(5, 11),
        ['A' => $field('name'), 'F' => $field('rating'), 'G' => $field('examDate', true), 'I' => $field('examPlace'), 'L' => $field('licenseNo'), 'M' => $field('licenseValidity', true)],
        'C9', range(5, 28),
        ['A' => $field('name'), 'F' => $field('rating'), 'G' => $field('examDate', true), 'I' => $field('examPlace'), 'J' => $field('licenseNo'), 'K' => $field('licenseValidity', true)]);

    // 28. Work experience (page 2, rows 18–41; more on C6). Gov't service is Y / N on the form.
    $yn = function ($row) { $g = (string) ($row['government'] ?? ''); return $g === 'Yes' ? 'Y' : ($g === 'No' ? 'N' : ''); };
    $workCols = ['A' => $field('from', true), 'C' => $field('to', true), 'D' => $field('position'), 'G' => $field('office'), 'J' => $field('salary'),
        'K' => $field('payGrade'), 'L' => $field('appointment'), 'M' => $yn];
    $table($rowsOf('work'), 'C2', range(18, 41), $workCols, 'C6', range(7, 39), $workCols);

    // 29. Learning and development (page 3, rows 5–21; more on C5)
    $ldCols = ['A' => $field('title'), 'E' => $field('from', true), 'F' => $field('to', true), 'G' => $field('hours'), 'H' => $field('type'), 'I' => $field('sponsor')];
    $table($rowsOf('training'), 'C3', range(5, 21), $ldCols, 'C5', range(6, 49), $ldCols);

    // 30. Voluntary work (page 3, rows 27–35; more on C10)
    $volCols = ['A' => $field('organization'), 'E' => $field('from', true), 'F' => $field('to', true), 'G' => $field('hours'), 'H' => $field('position')];
    $table($rowsOf('voluntary'), 'C3', range(27, 35), $volCols, 'C10', range(6, 34), $volCols);

    // 31–33. Other information: one line each (page 3, rows 39–45; more on C11)
    $lines = function (string $key) use ($v): array { return array_values(array_filter(array_map('trim', preg_split('/\R/', $v($key))), 'strlen')); };
    $skills = $lines('skills'); $distinctions = $lines('distinctions'); $memberships = $lines('memberships');
    $other = [];
    for ($i = 0; $i < max(count($skills), count($distinctions), count($memberships)); $i++) {
        $other[] = ['s' => $skills[$i] ?? '', 'd' => $distinctions[$i] ?? '', 'm' => $memberships[$i] ?? ''];
    }
    $otherCols = ['A' => $field('s'), 'C' => $field('d'), 'I' => $field('m')];
    $table($other, 'C3', range(39, 45), $otherCols, 'C11', range(4, 34), $otherCols);

    // 34–40. Questions (page 4): Yes / No boxes and the details under them
    $questions = ['q34a' => ['H3', 'J3'], 'q34b' => ['H8', 'J8'], 'q35a' => ['H13', 'J13'], 'q35b' => ['H18', 'J18'], 'q36' => ['H23', 'J23'],
        'q37' => ['H27', 'J27'], 'q38a' => ['H31', 'J31'], 'q38b' => ['H34', 'J34'], 'q39' => ['H37', 'J37'],
        'q40a' => ['H43', 'J43'], 'q40b' => ['H45', 'J45'], 'q40c' => ['H47', 'J47']];
    foreach ($questions as $key => [$yes, $no]) {
        $ticks['C4'][$yes] = $v($key) === 'Yes';
        $ticks['C4'][$no] = $v($key) === 'No';
    }
    foreach (['I11' => 'q34Details', 'I15' => 'q35aDetails', 'L19' => 'q35bDetails', 'L21' => 'q35bStatus', 'I25' => 'q36Details',
        'I29' => 'q37Details', 'L32' => 'q38aDetails', 'L35' => 'q38bDetails', 'I39' => 'q39Country',
        'K44' => 'q40aSpecify', 'K46' => 'q40bId', 'K48' => 'q40cId',
        'D61' => 'govId', 'D62' => 'govIdNo', 'D64' => 'govIdIssued'] as $cell => $key) {
        $put('C4', $cell, $v($key));
    }
    $put('C4', 'L20', $date('q35bDateFiled'));
    $put('C4', 'G64', $date('dateAccomplished'));
    // 41. References: the form has three lines.
    $table($rowsOf('references'), 'C4', range(52, 54), ['A' => $field('name'), 'G' => $field('address'), 'H' => $field('contact')], null, [], []);

    $order = ['C1', 'C2', 'C3', 'C4', 'C7', 'C8', 'C9', 'C6', 'C5', 'C10', 'C11']; // the form's order: page 1–4, then the continuations
    return ['text' => $text, 'ticks' => $ticks, 'sheets' => array_values(array_intersect($order, $sheets))];
}

/* One sheet on an A4 page: the template's cells, the answers in their cells, the tick boxes on top. */
function pds_form212_page(array $page, array $text, array $ticks): string
{
    $mmPx = 96 / 25.4;
    $m = $page['margins'];
    $availW = 210 * $mmPx - ($m['l'] + $m['r']) * 96;
    $availH = 297 * $mmPx - ($m['t'] + $m['b']) * 96;
    $zoom = 0.995 * min($availW / max(1, $page['width']), $availH / max(1, $page['height'])); // a hair under, for rounding

    // widths of the visible columns, in order, to size merged cells
    $firstCol = (int) $page['firstCol'];
    $colW = [];
    foreach ($page['cols'] as $i => $w) $colW[$firstCol + $i] = (int) $w;
    $rows = $page['rows'];

    $html = '<div class="f212-sheet" style="zoom:' . round($zoom, 4) . ';width:' . (int) $page['width'] . 'px">';
    $html .= '<table class="f212-grid" style="width:' . (int) $page['width'] . 'px"><colgroup>';
    foreach ($page['cols'] as $w) if ($w > 0) $html .= '<col style="width:' . (int) $w . 'px">';
    $html .= '</colgroup><tbody>';
    foreach ($rows as $ri => $row) {
        $html .= '<tr style="height:' . $row['h'] . 'px">';
        foreach ($row['cells'] as $cell) {
            $classes = [];
            if (isset($cell['s'])) $classes[] = 'x' . $cell['s'];
            if (isset($cell['sr'])) $classes[] = 'er' . $cell['sr'];
            if (isset($cell['sb'])) $classes[] = 'eb' . $cell['sb'];
            $attrs = ($classes ? ' class="' . implode(' ', $classes) . '"' : '')
                . (isset($cell['rs']) ? ' rowspan="' . (int) $cell['rs'] . '"' : '') . (isset($cell['cs']) ? ' colspan="' . (int) $cell['cs'] . '"' : '');
            $answer = $text[$cell['ref']] ?? null;
            $content = $cell['t'] ?? '';
            if ($answer === null && $content === '') { $html .= '<td' . $attrs . '></td>'; continue; }
            // The cell's size: its content sits in a box exactly that tall, so text never makes a row taller
            // than the template's (a label may still run over into empty cells beside it, as in Excel).
            $w = 0; $c = (int) $cell['c']; $n = 0;
            while ($n < ($cell['cs'] ?? 1) && isset($colW[$c])) { if ($colW[$c] > 0) { $w += $colW[$c]; $n++; } $c++; }
            $h = 0; for ($k = 0; $k < ($cell['rs'] ?? 1) && isset($rows[$ri + $k]); $k++) $h += $rows[$ri + $k]['h'];
            if ($answer !== null) {
                // a long answer wraps and shrinks inside its box
                $fit = max(1, ($w - 4) / 6.2) * max(1, floor(($h - 2) / 12)); // about how many letters fit at the normal size
                $len = mb_strlen($answer);
                $size = $len <= $fit ? '' : ($len <= $fit * 1.6 ? ' f212-v-sm' : ' f212-v-xs');
                $html .= '<td' . $attrs . '><div class="f212-c f212-v' . $size . '" style="height:' . max(0, round($h - 2.5, 2)) . 'px">' . h($answer) . '</div></td>';
            } else {
                $html .= '<td' . $attrs . '><div class="f212-c" style="height:' . max(0, round($h - 2.5, 2)) . 'px"><div>' . $content . '</div></div></td>';
            }
        }
        $html .= '</tr>';
    }
    $html .= '</tbody></table>';
    foreach ($page['controls'] as $box) {
        $style = 'left:' . round($box['x']) . 'px;top:' . round($box['y']) . 'px;width:' . round($box['w']) . 'px;height:' . round($box['h']) . 'px';
        if ($box['type'] === 'drop') {
            // the country of a dual citizen, under "Pls. indicate country" (the template's dropdown is not drawn)
            $country = $text['@' . $box['link']] ?? '';
            if ($country !== '') $html .= '<div class="f212-drop" style="left:' . round($box['x']) . 'px;top:' . round($box['y']) . 'px;width:' . round($box['w']) . 'px">' . h($country) . '</div>';
            continue;
        }
        $on = !empty($ticks[$box['link']]);
        $html .= '<div class="f212-box' . ($on ? ' is-on' : '') . '" style="' . $style . '"><span class="f212-tick" aria-hidden="true"></span>'
            . '<span class="f212-box-label">' . h($box['label']) . '</span>'
            . '<span class="sr-only">' . ($on ? ' (ticked)' : ' (not ticked)') . '</span></div>';
    }
    return $html . '</div>';
}

/* The whole form: every sheet needed, one A4 page each. */
function pds_form212(array $values): string
{
    $layout = pds_form212_layout();
    if (!$layout) return '<div class="empty"><strong>Form layout missing</strong><span>api/lib/pds-form212.json wasn’t found. Run tools/pds-form212-convert.php.</span></div>';
    $answers = pds_form212_answers($values);
    $html = '<link rel="stylesheet" href="' . h(versioned_asset('assets/css/pds-form212.css')) . '"><script src="' . h(versioned_asset('assets/js/fit-paper.js')) . '" defer></script><div class="f212" data-fit-paper="always">';
    foreach ($answers['sheets'] as $key) {
        if (!isset($layout[$key])) continue;
        $m = $layout[$key]['margins'];
        $html .= '<section class="f212-page" aria-label="' . h($layout[$key]['name']) . '" style="padding:' . $m['t'] . 'in ' . $m['r'] . 'in ' . $m['b'] . 'in ' . $m['l'] . 'in">'
            . pds_form212_page($layout[$key], $answers['text'][$key] ?? [], $answers['ticks'][$key] ?? []) . '</section>';
    }
    return $html . '</div>';
}
