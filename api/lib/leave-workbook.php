<?php
declare(strict_types=1);

/* Time off › Leave balances › Export Excel: the leave monitoring workbook, laid out like the office's own
   ("MONITORING OF LEAVE"), so HR can keep it in Excel and bring it back with Import (api/lib/leave-import.php reads the
   summary of monetized leave, the COC summary and the "… Log" sheets; the other summaries are for reading).

   Earned vacation and sick leave round-trips exactly: the import resets the credits to "earned as of" the workbook's
   date and deducts the leave from January 1 of that year, so "Earned Leave" here is earned to that date less the leave
   taken before that January 1 (all of it already counted). */

/* The leave types as the office's workbook writes them ("Mandatory/Forced Leave"); the import reads them in any case. */
const LEAVE_WORKBOOK_NAMES = [
    'Vacation leave' => 'Vacation Leave', 'Mandatory/forced leave' => 'Mandatory/Forced Leave', 'Sick leave' => 'Sick Leave',
    'Maternity leave' => 'Maternity Leave', 'Paternity leave' => 'Paternity Leave', 'Special privilege leave' => 'Special Privilege Leave',
    'Solo parent leave' => 'Solo Parent Leave', 'Study leave' => 'Study Leave', '10-day VAWC leave' => '10-Day VAWC Leave',
    'Rehabilitation privilege' => 'Rehabilitation Privilege', 'Special leave benefits for women' => 'Special Leave Benefits for Women',
    'Special emergency (calamity) leave' => 'Special Emergency (Calamity) Leave', 'Adoption leave' => 'Adoption Leave',
    'Wellness leave' => 'Wellness Leave', 'Compensatory day off (CDO)' => 'Compensatory Day Off (CDO)',
    'Compensatory time off (CTO)' => 'Compensatory Time Off (CTO)', 'Leave without pay' => 'Leave Without Pay',
];
// The summaries' groups, as in the office's workbook. Log sheets are always there for these; other types get one when used.
const LEAVE_WORKBOOK_NON_MONETIZED = ['Mandatory/forced leave', 'Special privilege leave', 'Compensatory day off (CDO)', 'Wellness leave'];
const LEAVE_WORKBOOK_ONE_TIME = ['Maternity leave', 'Paternity leave', 'Solo parent leave', 'Study leave', '10-day VAWC leave', 'Rehabilitation privilege',
    'Special leave benefits for women', 'Special emergency (calamity) leave', 'Adoption leave'];
const LEAVE_WORKBOOK_LOGS = ['Vacation leave', 'Sick leave', 'Mandatory/forced leave', 'Special privilege leave', 'Wellness leave',
    'Compensatory day off (CDO)', 'Compensatory time off (CTO)', 'Maternity leave'];
const LEAVE_WORKBOOK_BLANK_ROWS = 100; // empty rows on each log for leave added in Excel

/* "A" … "Z", "AA" …: the letters of column $n (1-based). */
function xl_col(int $n): string
{
    $s = '';
    for (; $n > 0; $n = intdiv($n - 1, 26)) $s = chr(65 + ($n - 1) % 26) . $s;
    return $s;
}

/* One worksheet's XML from [row => [col => [value, style]]], with merges, frozen rows/columns and dropdown rules. */
function leave_workbook_sheet(array $rows, array $widths, array $merges = [], int $freezeRows = 0, int $freezeCols = 0, string $rules = '', array $heights = []): string
{
    $xml = '';
    ksort($rows);
    foreach ($rows as $r => $cells) {
        ksort($cells);
        $xml .= '<row r="' . $r . '"' . (isset($heights[$r]) ? ' ht="' . $heights[$r] . '" customHeight="1"' : '') . '>';
        foreach ($cells as $c => [$value, $style]) {
            $ref = xl_col($c) . $r;
            if ($value === null || $value === '') $xml .= '<c r="' . $ref . '" s="' . $style . '"/>';
            elseif (is_int($value) || is_float($value)) $xml .= '<c r="' . $ref . '" s="' . $style . '"><v>' . (is_float($value) ? rtrim(rtrim(sprintf('%.3F', $value), '0'), '.') : $value) . '</v></c>';
            else $xml .= '<c r="' . $ref . '" s="' . $style . '" t="inlineStr"><is><t xml:space="preserve">'
                . htmlspecialchars(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', (string) $value), ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</t></is></c>';
        }
        $xml .= '</row>';
    }
    $cols = '';
    foreach ($widths as $c => $w) $cols .= '<col min="' . $c . '" max="' . $c . '" width="' . $w . '" customWidth="1"/>';
    $pane = '';
    if ($freezeRows || $freezeCols) {
        $top = xl_col($freezeCols + 1) . ($freezeRows + 1);
        $pane = '<pane' . ($freezeCols ? ' xSplit="' . $freezeCols . '"' : '') . ($freezeRows ? ' ySplit="' . $freezeRows . '"' : '') . ' topLeftCell="' . $top . '" activePane="'
            . ($freezeRows && $freezeCols ? 'bottomRight' : ($freezeRows ? 'bottomLeft' : 'topRight')) . '" state="frozen"/>';
    }
    $mergeXml = $merges ? '<mergeCells count="' . count($merges) . '">' . implode('', array_map(function ($m) { return '<mergeCell ref="' . $m . '"/>'; }, $merges)) . '</mergeCells>' : '';
    return '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetViews><sheetView workbookViewId="0">' . $pane . '</sheetView></sheetViews>'
        . '<sheetFormatPr defaultRowHeight="18"/>' . ($cols ? '<cols>' . $cols . '</cols>' : '') . '<sheetData>' . $xml . '</sheetData>' . $mergeXml . $rules
        . '<pageMargins left="0.4" right="0.4" top="0.5" bottom="0.5" header="0.2" footer="0.2"/><pageSetup orientation="landscape" paperSize="9"/></worksheet>';
}

/* Builds and sends the workbook for $employees (Leave balances' rows) and the year $year. */
function download_leave_workbook(array $state, array $employees, string $year): void
{
    $today = $state['today'];
    $asOf = min($today, $year . '-12-31'); // a past year: as of its December 31
    $yearStart = $year . '-01-01';
    $settings = settings();
    $leaves = $state['leaves'];
    usort($employees, function ($a, $b) { return [mb_strtolower($a['lastName']), mb_strtolower($a['firstName'])] <=> [mb_strtolower($b['lastName']), mb_strtolower($b['firstName'])]; });
    $name = function (array $e): string { return trim($e['lastName']) . ', ' . trim($e['firstName']); };
    $credits = leave_credit_records();
    $asOfText = 'AS OF ' . strtoupper(date('F j, Y', strtotime($asOf)));
    $num = function (float $n): float { return round($n, 3); };
    // Approved days of $type for $empId with a first day on or after $from.
    $usedFrom = function (int $empId, string $type, string $from) use ($leaves): float {
        $days = 0.0;
        foreach ($leaves as $l) if ($l['empId'] === $empId && $l['type'] === $type && $l['status'] === 'approved' && $l['start'] >= $from) $days += (float) $l['days'];
        return $days;
    };
    // Styles: 1 title, 2 heading, 3 sub-heading, 4 text, 5 number, 6 date, 7 note.
    $title = function (string $text, string $sub) { return [1 => [1 => [$text, 1]], 2 => [1 => [$sub, 7]]]; };
    $sheets = [];

    // Summary of monetized leave: vacation and sick leave earned, used this year and the balance.
    $rows = $title('SUMMARY OF MONETIZED LEAVE', $asOfText);
    $rows[3] = [1 => ['LIST OF EMPLOYEES', 2], 2 => ['POSITION', 2], 3 => ['Vacation Leave', 2], 4 => ['', 2], 5 => ['', 2], 6 => ['Sick Leave', 2], 7 => ['', 2], 8 => ['', 2]];
    $rows[4] = [1 => ['', 3], 2 => ['', 3]];
    foreach ([3, 6] as $c) foreach (['Earned Leave', 'No. of Used Leave', 'Balance'] as $i => $h) $rows[4][$c + $i] = [$h, 3];
    $r = 5;
    foreach ($employees as $e) {
        $id = (int) $e['id'];
        $rows[$r] = [1 => [$name($e), 4], 2 => [$e['title'], 4]];
        $credit = $credits[$id] ?? null;
        foreach (['Vacation leave' => 3, 'Sick leave' => 6] as $type => $c) {
            if (!$credit) { foreach ([0, 1, 2] as $i) $rows[$r][$c + $i] = ['', 5]; continue; }
            $earned = leave_credit_workbook_value($credit, $id, $type, $asOf, $leaves); // what the import compares against
            $used = $usedFrom($id, $type, $yearStart);
            $rows[$r] += [$c => [$num($earned), 5], $c + 1 => [$num($used), 5], $c + 2 => [$num($earned - $used), 5]];
        }
        $r++;
    }
    $rows[$r + 1] = [1 => ['Earned Leave: credits earned up to ' . date('F j, Y', strtotime($asOf)) . ', less leave taken before January 1, ' . $year . '. Blank: no credits on record yet in PEPS.', 7]];
    $sheets['SUMMARY OF MONITIZE LEAVE'] = leave_workbook_sheet($rows, [1 => 34, 2 => 30, 3 => 13, 4 => 13, 5 => 13, 6 => 13, 7 => 13, 8 => 13],
        ['C3:E3', 'F3:H3', 'A3:A4', 'B3:B4'], 4, 1, '', [3 => 22, 4 => 32]);

    // Summaries of non-monetized and one-time leave: the yearly allowance, used and remaining.
    foreach (['SUMMARY OF NON-MONITIZE LEAVE' => ['SUMMARY OF NON-MONETIZED LEAVE', LEAVE_WORKBOOK_NON_MONETIZED], 'SUMMARY OF ONE TIME LEAVE' => ['SUMMARY OF ONE-TIME LEAVE', LEAVE_WORKBOOK_ONE_TIME]] as $sheet => [$heading, $types]) {
        $rows = $title($heading, 'FOR ' . $year . ' · ' . $asOfText);
        $rows[3] = [1 => ['LIST OF EMPLOYEES', 2], 2 => ['POSITION', 2]];
        $rows[4] = [1 => ['', 3], 2 => ['', 3]];
        $merges = ['A3:A4', 'B3:B4'];
        $widths = [1 => 34, 2 => 30];
        foreach ($types as $i => $type) {
            $c = 3 + $i * 3;
            $rows[3] += [$c => [LEAVE_WORKBOOK_NAMES[$type], 2], $c + 1 => ['', 2], $c + 2 => ['', 2]];
            foreach (['No. of Allowed Leave', 'No. of Used Leave', 'No. Remaining Leave'] as $k => $h) { $rows[4][$c + $k] = [$h, 3]; $widths[$c + $k] = 12; }
            $merges[] = xl_col($c) . '3:' . xl_col($c + 2) . '3';
        }
        $r = 5;
        foreach ($employees as $e) {
            $rows[$r] = [1 => [$name($e), 4], 2 => [$e['title'], 4]];
            foreach ($types as $i => $type) {
                $b = leave_balance_for($settings, $leaves, (int) $e['id'], $type, $year, $asOf);
                $c = 3 + $i * 3;
                $rows[$r] += [$c => [$num($b['allowance']), 5], $c + 1 => [$num($b['used']), 5], $c + 2 => [$num($b['allowance'] - $b['used']), 5]];
            }
            $r++;
        }
        $sheets[$sheet] = leave_workbook_sheet($rows, $widths, $merges, 4, 1, '', [3 => 34, 4 => 32]);
    }

    // COC: the totals, then one group of columns per batch (each person's first batch in the first group, and so on).
    $allocations = [];
    $groups = 1;
    foreach ($employees as $e) {
        $allocations[(int) $e['id']] = coc_allocation((int) $e['id'], $leaves, $asOf)['batches'];
        usort($allocations[(int) $e['id']], function ($a, $b) { return [$a['from'], $a['until']] <=> [$b['from'], $b['until']]; });
        $groups = max($groups, count($allocations[(int) $e['id']]));
    }
    $rows = $title('SUMMARY OF COMPENSATORY TIME-OFF (COC)', $asOfText . ' · in hours');
    $rows[3] = [1 => ['LIST OF EMPLOYEES', 2], 2 => ['POSITION', 2], 3 => ['SUMMARY', 2], 4 => ['', 2], 5 => ['', 2], 6 => ['', 2]];
    $rows[4] = [1 => ['', 3], 2 => ['', 3], 3 => ['TOTAL COC EARNED', 3], 4 => ['TOTAL NO. OF USED COC', 3], 5 => ['TOTAL NO. OF EXPIRED COC', 3], 6 => ['TOTAL NUMBER OF REMAINING COC', 3]];
    $merges = ['A3:A4', 'B3:B4', 'C3:F3'];
    $widths = [1 => 34, 2 => 30, 3 => 12, 4 => 12, 5 => 12, 6 => 13];
    for ($g = 0; $g < $groups; $g++) {
        $c = 7 + $g * 5;
        $rows[3][$c] = ['Compensatory Time Off (CTO) - Batch ' . ($g + 1), 2];
        for ($k = 1; $k < 5; $k++) $rows[3][$c + $k] = ['', 2];
        foreach (['No. of COC Earned', 'No. of Used COC', 'No. Remaining COC', 'Validity', 'REMARKS'] as $k => $h) $rows[4][$c + $k] = [$h, 3];
        $merges[] = xl_col($c) . '3:' . xl_col($c + 4) . '3';
        $widths += [$c => 11, $c + 1 => 11, $c + 2 => 11, $c + 3 => 30, $c + 4 => 16];
    }
    $r = 5;
    foreach ($employees as $e) {
        $batches = $allocations[(int) $e['id']];
        $earned = $used = $expired = $left = 0.0;
        foreach ($batches as $b) { $earned += $b['hours']; $used += $b['used']; if ($b['expired']) $expired += $b['left']; else $left += $b['left']; }
        $rows[$r] = [1 => [$name($e), 4], 2 => [$e['title'], 4], 3 => [$num($earned), 5], 4 => [$num($used), 5], 5 => [$num($expired), 5], 6 => [$num($left), 5]];
        for ($g = 0; $g < $groups; $g++) {
            $c = 7 + $g * 5;
            $b = $batches[$g] ?? null;
            $rows[$r] += $b ? [
                $c => [$num($b['hours']), 5], $c + 1 => [$num($b['used']), 5], $c + 2 => [$num($b['expired'] ? 0 : $b['left']), 5],
                $c + 3 => [date('F j, Y', strtotime($b['from'])) . ' - ' . date('F j, Y', strtotime($b['until'])), 4], $c + 4 => [$b['expired'] && $b['left'] > 0 ? 'Expired' : '', 4],
            ] : [$c => ['', 5], $c + 1 => ['', 5], $c + 2 => ['', 5], $c + 3 => ['', 4], $c + 4 => ['', 4]];
        }
        $r++;
    }
    $rows[$r + 1] = [1 => ['To add a batch, put its hours under “No. of COC Earned” of an empty batch and its validity as “April 1, 2026 - March 31, 2027”.', 7]];
    $sheets['SUMMARY OF COMPENSATORY TIME-OF'] = leave_workbook_sheet($rows, $widths, $merges, 4, 1, '', [3 => 34, 4 => 44]);

    // The logs: approved leave with a first day in $year, one sheet per type.
    $byType = [];
    $ids = array_flip(array_map(function ($e) { return (int) $e['id']; }, $employees));
    $people = array_column($employees, null, 'id');
    foreach ($leaves as $l) {
        if ($l['status'] !== 'approved' || !isset($ids[$l['empId']]) || substr($l['start'], 0, 4) !== $year) continue;
        $byType[$l['type']][] = $l;
    }
    $dropdownRows = count($employees) + 1;
    foreach (LEAVE_TYPES as $type) {
        if (!in_array($type, LEAVE_WORKBOOK_LOGS, true) && empty($byType[$type])) continue;
        $list = $byType[$type] ?? [];
        usort($list, function ($a, $b) { return [$a['start'], $a['id']] <=> [$b['start'], $b['id']]; });
        $label = LEAVE_WORKBOOK_NAMES[$type];
        $rows = [1 => [1 => [strtoupper($label) . ' LOG · ' . $year, 1]],
            2 => [1 => ['LIST OF EMPLOYEES', 2], 2 => ['POSITION', 2], 3 => ['DATE OF LEAVE (FROM)', 2], 4 => ['DATE OF LEAVE (TO)', 2], 5 => ['NO. OF USED LEAVE', 2], 6 => ['TYPE OF LEAVE', 2]]];
        $r = 3;
        foreach ($list as $l) {
            $e = $people[$l['empId']];
            $rows[$r++] = [1 => [$name($e), 4], 2 => [$e['title'], 4], 3 => [leave_workbook_day($l['start']), 6], 4 => [leave_workbook_day($l['end']), 6],
                5 => [$num((float) $l['days']), 5], 6 => [$label, 4]];
        }
        $last = $r + LEAVE_WORKBOOK_BLANK_ROWS - 1;
        for (; $r <= $last; $r++) $rows[$r] = [1 => ['', 4], 2 => ['', 4], 3 => ['', 6], 4 => ['', 6], 5 => ['', 5], 6 => [$label, 4]];
        $rules = '<dataValidations count="3">'
            . '<dataValidation type="list" allowBlank="1" showErrorMessage="1" errorTitle="Employee" error="Pick a name from the list." sqref="A3:A' . $last . '"><formula1>DROPDOWN!$C$2:$C$' . $dropdownRows . '</formula1></dataValidation>'
            . '<dataValidation type="list" allowBlank="1" showErrorMessage="1" errorTitle="Type of leave" error="Pick a type of leave from the list." sqref="F3:F' . $last . '"><formula1>DROPDOWN!$A$2:$A$' . (count(LEAVE_TYPES) + 1) . '</formula1></dataValidation>'
            . '<dataValidation type="date" operator="greaterThan" allowBlank="1" showErrorMessage="1" errorTitle="Date of leave" error="Type a date, like 2026-03-15." sqref="C3:D' . $last . '"><formula1>1</formula1></dataValidation>'
            . '</dataValidations>';
        $sheetName = mb_substr(str_replace(['/', '\\', '?', '*', '[', ']', ':'], '', $label), 0, 27) . ' Log';
        $sheets[$sheetName] = leave_workbook_sheet($rows, [1 => 34, 2 => 30, 3 => 16, 4 => 16, 5 => 12, 6 => 30], [], 2, 0, $rules, [2 => 32]);
    }

    // The lists the dropdowns read: types of leave, and each person with their position.
    $rows = [1 => [1 => ['TYPE OF LEAVE', 2], 3 => ['LIST OF EMPLOYEES', 2], 4 => ['POSITION', 2]]];
    foreach (array_values(LEAVE_TYPES) as $i => $type) $rows[$i + 2][1] = [LEAVE_WORKBOOK_NAMES[$type], 4];
    foreach ($employees as $i => $e) $rows[$i + 2] = ($rows[$i + 2] ?? []) + [3 => [$name($e), 4], 4 => [$e['title'], 4]];
    $sheets['DROPDOWN'] = leave_workbook_sheet($rows, [1 => 34, 2 => 3, 3 => 34, 4 => 30]);

    $file = leave_workbook_zip($sheets);
    leave_workbook_note_version($asOf, 'exported', (string) (current_user()['name'] ?? '')); // the version Import compares files with
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="PSA-Leave-Monitoring-' . $year . '.xlsx"');
    header('Content-Length: ' . strlen($file));
    echo $file;
    exit;
}

/* A Y-m-d date as an Excel day number. */
function leave_workbook_day(string $date): int
{
    return (int) round(strtotime($date . ' UTC') / 86400) + 25569;
}

/* The .xlsx package for [sheet name => worksheet XML], with the styles the sheets use. */
function leave_workbook_zip(array $sheets): string
{
    $main = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    $office = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    $head = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
    $types = $list = $rels = '';
    $files = [];
    $n = 0;
    foreach ($sheets as $name => $xml) {
        $n++;
        $files['xl/worksheets/sheet' . $n . '.xml'] = $head . $xml;
        $types .= '<Override PartName="/xl/worksheets/sheet' . $n . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
        $list .= '<sheet name="' . htmlspecialchars($name, ENT_XML1 | ENT_QUOTES, 'UTF-8') . '" sheetId="' . $n . '" r:id="rId' . $n . '"/>';
        $rels .= '<Relationship Id="rId' . $n . '" Type="' . $office . '/worksheet" Target="worksheets/sheet' . $n . '.xml"/>';
    }
    $files['[Content_Types].xml'] = $head . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
        . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/>'
        . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>' . $types
        . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/></Types>';
    $files['_rels/.rels'] = $head . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="' . $office . '/officeDocument" Target="xl/workbook.xml"/></Relationships>';
    $files['xl/workbook.xml'] = $head . '<workbook xmlns="' . $main . '" xmlns:r="' . $office . '"><sheets>' . $list . '</sheets></workbook>';
    $files['xl/_rels/workbook.xml.rels'] = $head . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' . $rels
        . '<Relationship Id="rId' . ($n + 1) . '" Type="' . $office . '/styles" Target="styles.xml"/></Relationships>';
    $border = '<border><left style="thin"><color rgb="FFC9D3E0"/></left><right style="thin"><color rgb="FFC9D3E0"/></right><top style="thin"><color rgb="FFC9D3E0"/></top><bottom style="thin"><color rgb="FFC9D3E0"/></bottom><diagonal/></border>';
    $files['xl/styles.xml'] = $head . '<styleSheet xmlns="' . $main . '">'
        . '<numFmts count="1"><numFmt numFmtId="164" formatCode="mmm d, yyyy"/></numFmts>'
        . '<fonts count="5"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="14"/><color rgb="FF0038A8"/><name val="Calibri"/></font>'
        . '<font><b/><sz val="10"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font><font><b/><sz val="10"/><color rgb="FF243247"/><name val="Calibri"/></font>'
        . '<font><i/><sz val="10"/><color rgb="FF607086"/><name val="Calibri"/></font></fonts>'
        . '<fills count="4"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill>'
        . '<fill><patternFill patternType="solid"><fgColor rgb="FF0038A8"/><bgColor rgb="FF0038A8"/></patternFill></fill>'
        . '<fill><patternFill patternType="solid"><fgColor rgb="FFE8EEF8"/><bgColor rgb="FFE8EEF8"/></patternFill></fill></fills>'
        . '<borders count="2"><border><left/><right/><top/><bottom/><diagonal/></border>' . $border . '</borders>'
        . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs><cellXfs count="8">'
        . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
        . '<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
        . '<xf numFmtId="0" fontId="2" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center" wrapText="1"/></xf>'
        . '<xf numFmtId="0" fontId="3" fillId="3" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center" wrapText="1"/></xf>'
        . '<xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyBorder="1" applyAlignment="1"><alignment vertical="center"/></xf>'
        . '<xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
        . '<xf numFmtId="164" fontId="0" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>'
        . '<xf numFmtId="0" fontId="4" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
        . '</cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>';
    return zip_build($files);
}
