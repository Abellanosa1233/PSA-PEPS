<?php
declare(strict_types=1);

/* Time off › Leave balances › Export Excel: the office's own leave monitoring workbook ("MONITORING OF LEAVE (REGULAR
   AND COTERM)"), copied sheet for sheet: the same sheets in the same order, headings, colours, column widths, tables,
   formulas and dropdowns, filled with PEPS's data. HR can keep it in Excel or Google Sheets and bring it back with Import
   (api/lib/leave-import.php reads the summary of monetized leave, the COC summary and the "… Log" sheets).

   The look comes from api/lib/leave-workbook-template/: the office workbook's styles, theme, sheet settings and heading
   rows, with every data row taken out. The data rows are written here with the same cell styles.

   Earned vacation and sick leave round-trips exactly: the import resets the credits to "earned as of" the workbook's
   date and deducts the leave from January 1 of that year, so "Earned Leave" here is earned to that date less the leave
   taken before that January 1 (all of it already counted). */

const LEAVE_WORKBOOK_TEMPLATE = __DIR__ . '/leave-workbook-template/';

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
// The summaries' column groups, in the office workbook's order.
const LEAVE_WORKBOOK_NON_MONETIZED = ['Mandatory/forced leave', 'Special privilege leave', 'Compensatory day off (CDO)', 'Wellness leave'];
const LEAVE_WORKBOOK_ONE_TIME = ['Maternity leave', 'Paternity leave', 'Solo parent leave', 'Study leave', '10-day VAWC leave', 'Rehabilitation privilege',
    'Special leave benefits for women', 'Special emergency (calamity) leave', 'Adoption leave'];
// The office workbook's log sheets: type => [sheet name, template sheet, template table]. Another type gets a log of the
// same look (after these) only when it was used.
const LEAVE_WORKBOOK_LOGS = [
    'Vacation leave' => ['Vacation Leave Log', 7, 2], 'Sick leave' => ['Sick Leave Log', 8, 3],
    'Mandatory/forced leave' => ['MandatoryForced Leave Log', 9, 4], 'Special privilege leave' => ['Special Privilege Leave Log', 10, 5],
    'Wellness leave' => ['Wellness Leave Log', 11, 6], 'Compensatory day off (CDO)' => ['Compensatory Day Off (CDO) Log', 12, 7],
    'Compensatory time off (CTO)' => ['Compensatory Time Off (CTO) Log', 13, 8], 'Maternity leave' => ['Maternity Leave Log', 14, 9],
];
const LEAVE_WORKBOOK_LOG_ROWS = 50; // rows on each log (as in the office workbook), more when the year has more leave

/* "A" … "Z", "AA" …: the letters of column $n (1-based). */
function xl_col(int $n): string
{
    $s = '';
    for (; $n > 0; $n = intdiv($n - 1, 26)) $s = chr(65 + ($n - 1) % 26) . $s;
    return $s;
}

function lw_xml(string $text): string
{
    return htmlspecialchars(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $text), ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function lw_num(float $n): string
{
    $text = rtrim(rtrim(sprintf('%.3F', round($n, 3)), '0'), '.');
    return $text === '-0' ? '0' : $text;
}

/* One cell: a value (number or text, null for none), with an optional formula whose last result is that value. */
function lw_cell(int $col, int $row, int $style, $value = null, ?string $formula = null): string
{
    $head = '<c r="' . xl_col($col) . $row . '" s="' . $style . '"';
    $f = $formula !== null ? '<f>' . lw_xml($formula) . '</f>' : '';
    if ($value === null || $value === '') return $formula === null ? $head . '/>' : $head . ' t="str">' . $f . '<v></v></c>';
    if (is_int($value) || is_float($value)) return $head . '>' . $f . '<v>' . lw_num((float) $value) . '</v></c>';
    if ($formula !== null) return $head . ' t="str">' . $f . '<v>' . lw_xml((string) $value) . '</v></c>';
    return $head . ' t="inlineStr"><is><t xml:space="preserve">' . lw_xml((string) $value) . '</t></is></c>';
}

function lw_row(int $r, string $cells, bool $tall = false): string
{
    return '<row r="' . $r . '"' . ($tall ? ' ht="22.5" customHeight="1"' : '') . '>' . $cells . '</row>';
}

/* A Google Sheets formula the way Google Sheets writes it into .xlsx: IFERROR(__xludf.DUMMYFUNCTION("…"), last result).
   Google Sheets turns it back into the live formula when the file is opened there; Excel shows the last result. */
function lw_google(string $formula, $cached): string
{
    $text = str_replace('"', '""', $formula);
    $parts = [];
    while (strlen($text) > 250) { // Excel takes at most 255 characters in one quoted text
        $cut = 250;
        $quotes = 0;
        while ($quotes < $cut && $text[$cut - 1 - $quotes] === '"') $quotes++;
        if ($quotes % 2) $cut--; // don't split a doubled quote
        $parts[] = substr($text, 0, $cut);
        $text = substr($text, $cut);
    }
    $parts[] = $text;
    if ($cached === null || $cached === '') $result = '""';
    elseif (is_int($cached) || is_float($cached)) $result = lw_num((float) $cached);
    else $result = '"' . str_replace('"', '""', (string) $cached) . '"';
    return 'IFERROR(__xludf.DUMMYFUNCTION("' . implode('"&"', $parts) . '"),' . $result . ')';
}

/* A template sheet with $rows (row number => row XML, replacing any template row of the same number) and $tokens. */
function lw_sheet(int $template, array $rows, array $tokens = []): string
{
    $xml = file_get_contents(LEAVE_WORKBOOK_TEMPLATE . 'sheet' . $template . '.xml');
    if (preg_match('~<sheetData>(.*)\{\{ROWS\}\}</sheetData>~s', $xml, $m)) {
        preg_match_all('~<row r="(\d+)"[^>]*?(?:/>|>.*?</row>)~s', $m[1], $found, PREG_SET_ORDER);
        foreach ($found as $row) $rows += [(int) $row[1] => $row[0]];
        ksort($rows);
        $xml = str_replace($m[0], '<sheetData>' . implode('', $rows) . '</sheetData>', $xml);
    }
    return strtr($xml, $tokens);
}

/* Builds and sends the workbook for $employees (Leave balances' rows) and the year $year. */
function download_leave_workbook(array $state, array $employees, string $year): void
{
    $today = $state['today'];
    $asOf = min($today, $year . '-12-31'); // a past year: as of its December 31
    $settings = settings();
    $leaves = $state['leaves'];
    usort($employees, function ($a, $b) { return [mb_strtolower($a['lastName']), mb_strtolower($a['firstName'])] <=> [mb_strtolower($b['lastName']), mb_strtolower($b['firstName'])]; });
    $employees = array_values($employees);
    $name = function (array $e): string { return trim($e['lastName']) . ', ' . trim($e['firstName']); };
    $credits = leave_credit_records();
    $count = count($employees);
    $last = max(5, 4 + $count); // the summaries' last row
    $namesEnd = max(4, 3 + $count); // DROPDOWN's last name

    // The logs: approved leave with a first day in $year, one sheet per type.
    $ids = array_flip(array_map(function ($e) { return (int) $e['id']; }, $employees));
    $people = array_column($employees, null, 'id');
    $byType = [];
    foreach ($leaves as $l) {
        if ($l['status'] !== 'approved' || !isset($ids[$l['empId']]) || substr($l['start'], 0, 4) !== $year) continue;
        $byType[$l['type']][] = $l;
    }
    $logs = LEAVE_WORKBOOK_LOGS;
    foreach (LEAVE_TYPES as $type) {
        if (isset($logs[$type]) || empty($byType[$type])) continue;
        $logs[$type] = [mb_substr(str_replace(['/', '\\', '?', '*', '[', ']', ':'], '', LEAVE_WORKBOOK_NAMES[$type]), 0, 27) . ' Log', 7, 2];
    }
    $logged = []; // [empId][type] => days on the logs
    $logSheets = [];
    $allLogged = [];
    foreach ($logs as $type => [$sheetName, $template, $table]) {
        $list = $byType[$type] ?? [];
        usort($list, function ($a, $b) { return [$a['start'], $a['id']] <=> [$b['start'], $b['id']]; });
        $label = LEAVE_WORKBOOK_NAMES[$type];
        $end = max(2 + LEAVE_WORKBOOK_LOG_ROWS, 2 + count($list) + 10);
        $rows = [];
        $r = 3;
        foreach ($list as $l) {
            $e = $people[$l['empId']];
            $from = leave_workbook_day($l['start']);
            $to = leave_workbook_day($l['end']);
            $days = round((float) $l['days'], 3);
            // Like the office's: days = to − from + 1, unless PEPS counted otherwise (weekends, half days).
            $daysCell = abs(($to - $from + 1) - $days) < 0.001 ? lw_cell(5, $r, 79, $days, 'D' . $r . '-C' . $r . '+1') : lw_cell(5, $r, 79, $days);
            $rows[$r] = lw_row($r, lw_cell(1, $r, 76, $name($e)) . lw_cell(2, $r, 77, $e['title']) . lw_cell(3, $r, 78, $from) . lw_cell(4, $r, 78, $to)
                . $daysCell . lw_cell(6, $r, 80, $label), true);
            $logged[$l['empId']][$type] = ($logged[$l['empId']][$type] ?? 0) + $days;
            $allLogged[] = ['empId' => (int) $l['empId'], 'from' => $from, 'to' => $to, 'days' => $days, 'label' => $label, 'title' => $e['title']];
            $r++;
        }
        for (; $r <= $end; $r++) {
            $rows[$r] = lw_row($r, lw_cell(1, $r, 82) . lw_cell(2, $r, 83) . lw_cell(3, $r, 84) . lw_cell(4, $r, 84)
                . lw_cell(5, $r, 79, 1, 'D' . $r . '-C' . $r . '+1') . lw_cell(6, $r, 80, $label), true);
        }
        $logSheets[] = [$sheetName, lw_sheet($template, $rows, ['{{LAST}}' => (string) $end, '{{NAMES_END}}' => (string) $namesEnd]), $table, 'A2:F' . $end];
    }
    $usedOf = function (int $empId, string $type) use ($logged): float { return (float) ($logged[$empId][$type] ?? 0); };
    $sumif = function (string $type, int $r, float $extra = 0.0) use ($logs): string { // $extra: days HR added as used, not on the logs
        $sheet = "'" . $logs[$type][0] . "'";
        return 'IF(A' . $r . '="","",SUMIF(' . $sheet . '!$A:$A,A' . $r . ',' . $sheet . '!$E:$E)' . ($extra > 0 ? '+' . lw_num($extra) : '') . ')';
    };

    // Summary of monetized leave: vacation and sick leave earned, used this year (from the logs) and the balance.
    $rows = [];
    $monetized = []; // [empId] => the six figures, for the consolidated sheet
    foreach ($employees as $i => $e) {
        $r = 5 + $i;
        $id = (int) $e['id'];
        $credit = $credits[$id] ?? null;
        $cells = lw_cell(1, $r, 57, $name($e)) . lw_cell(2, $r, 58, $e['title']);
        $values = [];
        foreach (['Vacation leave' => 3, 'Sick leave' => 6] as $type => $c) {
            $earned = $credit ? round(leave_credit_workbook_value($credit, $id, $type, $asOf, $leaves), 3) : null; // what the import compares against
            $used = $usedOf($id, $type);
            $style = $c === 3 ? 60 : 61;
            $balance = $earned === null ? null : $earned - $used; // no credits on record yet: blank, not a negative balance
            $minus = xl_col($c) . $r . '-' . xl_col($c + 1) . $r;
            $cells .= lw_cell($c, $r, $style, $earned) . lw_cell($c + 1, $r, 34, $used, $sumif($type, $r))
                . lw_cell($c + 2, $r, $style, $balance, $earned === null ? 'IF(' . xl_col($c) . $r . '="","",' . $minus . ')' : $minus);
            array_push($values, $earned, $used, $balance);
        }
        $monetized[$id] = $values;
        $rows[$r] = lw_row($r, $cells);
    }
    $monetizedSheet = lw_sheet(5, $rows, ['{{ASOF}}' => 'AS OF ' . strtoupper(date('F Y', strtotime($asOf)))]);

    // Summaries of non-monetized and one-time leave: the yearly allowance, used (from the logs) and remaining.
    $allowances = []; // [empId] => the non-monetized figures, for the consolidated sheet
    $summaries = [];
    foreach (['non' => [3, LEAVE_WORKBOOK_NON_MONETIZED], 'one' => [6, LEAVE_WORKBOOK_ONE_TIME]] as $key => [$template, $types]) {
        $rows = [];
        foreach ($employees as $i => $e) {
            $r = 5 + $i;
            $id = (int) $e['id'];
            $cells = lw_cell(1, $r, 3, $name($e)) . lw_cell(2, $r, 2, $e['title']);
            if ($key === 'non') $allowances[$id] = [];
            foreach ($types as $k => $type) {
                $c = 3 + $k * 3;
                $balance = leave_balance_for($settings, $leaves, $id, $type, $year, $asOf);
                $allowed = round((float) $balance['allowance'], 3);
                $extra = (float) ($balance['adjust']['used'] ?? 0); // HR's correction: used, not filed in the system
                $used = $usedOf($id, $type) + $extra;
                $cells .= lw_cell($c, $r, 31, $allowed);
                if (isset($logs[$type])) {
                    $cells .= lw_cell($c + 1, $r, 33, $used, $sumif($type, $r, $extra)) . lw_cell($c + 2, $r, 33, $allowed - $used, xl_col($c) . $r . '-' . xl_col($c + 1) . $r);
                } elseif ($extra > 0) {
                    $cells .= lw_cell($c + 1, $r, 33, $used) . lw_cell($c + 2, $r, 33, $allowed - $used, xl_col($c) . $r . '-' . xl_col($c + 1) . $r);
                } else $cells .= lw_cell($c + 1, $r, 33) . lw_cell($c + 2, $r, 33);
                if ($key === 'non') array_push($allowances[$id], $allowed, $used, $allowed - $used);
            }
            $rows[$r] = lw_row($r, $cells);
        }
        $summaries[$key] = lw_sheet($template, $rows, ['{{LAST}}' => (string) $last]);
    }

    // COC: the totals, then one group of columns per batch (each person's first batch in the first group, and so on).
    $allocations = [];
    $groups = 2; // as in the office workbook, at least two
    foreach ($employees as $e) {
        $batches = coc_allocation((int) $e['id'], $leaves, $asOf)['batches'];
        usort($batches, function ($a, $b) { return [$a['from'], $a['until']] <=> [$b['from'], $b['until']]; });
        $allocations[(int) $e['id']] = $batches;
        $groups = max($groups, count($batches));
    }
    $rows = [];
    $head3 = $head4 = $cols = $merges = '';
    for ($g = 0; $g < $groups; $g++) {
        $c = 7 + $g * 6;
        $months = [];
        foreach ($allocations as $batches) if (isset($batches[$g])) $months[strtoupper(date('F', strtotime($batches[$g]['from'])))] = true;
        $title = 'Compensatory Time Off (CTO) - ' . (count($months) === 1 ? key($months) : 'BATCH ' . ($g + 1));
        $head3 .= lw_cell($c, 3, 13, $title) . lw_cell($c + 1, 3, 11) . lw_cell($c + 2, 3, 11) . lw_cell($c + 3, 3, 11) . lw_cell($c + 4, 3, 14) . lw_cell($c + 5, 3, 17);
        foreach (['No. of COC Earned', 'No. of Used COC', 'No. Remaining COC', 'Validity', 'REMARKS'] as $k => $h) $head4 .= lw_cell($c + $k, 4, 24, $h);
        $head4 .= lw_cell($c + 5, 4, 25);
        $merges .= '<mergeCell ref="' . xl_col($c) . '3:' . xl_col($c + 4) . '3"/>';
        foreach ($g === 0 ? [18.75, 14.75, 16.13, 23.0, 9.25, 5.5] : [29.75, 14.75, 16.13, 26.88, 9.25, 5.5] as $k => $w) {
            $cols .= '<col customWidth="1" min="' . ($c + $k) . '" max="' . ($c + $k) . '" width="' . $w . '"/>';
        }
    }
    foreach ($employees as $i => $e) {
        $r = 5 + $i;
        $batches = $allocations[(int) $e['id']];
        $earned = $used = $expired = 0.0;
        $batchCells = '';
        for ($g = 0; $g < $groups; $g++) {
            $c = 7 + $g * 6;
            $b = $batches[$g] ?? null;
            $left = xl_col($c) . $r . '-' . xl_col($c + 1) . $r;
            if ($b) {
                $earned += $b['hours'];
                $used += $b['used'];
                if ($b['expired']) $expired += $b['left'];
                $batchCells .= lw_cell($c, $r, 33, round((float) $b['hours'], 3)) . lw_cell($c + 1, $r, 33, round((float) $b['used'], 3))
                    . lw_cell($c + 2, $r, 33, $b['hours'] - $b['used'], $left)
                    . lw_cell($c + 3, $r, 33, date('F j, Y', strtotime($b['from'])) . ' - ' . date('F j, Y', strtotime($b['until'])))
                    . lw_cell($c + 4, $r, 33, $b['expired'] ? 'EXPIRED' : 'ACTIVE');
            } else {
                $batchCells .= lw_cell($c, $r, 33) . lw_cell($c + 1, $r, 33) . lw_cell($c + 2, $r, 33, 0, $left) . lw_cell($c + 3, $r, 33) . lw_cell($c + 4, $r, 33);
            }
            $batchCells .= lw_cell($c + 5, $r, 34);
        }
        $sumOf = function (int $offset) use ($groups, $r): string {
            $refs = [];
            for ($g = 0; $g < $groups; $g++) $refs[] = xl_col(7 + $g * 6 + $offset) . $r;
            return 'SUM(' . implode('+', $refs) . ')';
        };
        $rows[$r] = lw_row($r, lw_cell(1, $r, 3, $name($e)) . lw_cell(2, $r, 2, $e['title']) . lw_cell(3, $r, 33, $earned, $sumOf(0))
            . lw_cell(4, $r, 33, $used, $sumOf(1)) . lw_cell(5, $r, 33, $expired > 0 ? round($expired, 3) : null)
            . lw_cell(6, $r, 33, $earned - $used - $expired, 'SUM(C' . $r . '-D' . $r . '-E' . $r . ')') . $batchCells);
    }
    $cocSheet = lw_sheet(4, $rows, ['{{COLS}}' => $cols, '{{MERGES}}' => $merges, '{{MERGE_COUNT}}' => (string) (3 + $groups)]);
    // The batch headings go after the template's A–F headings on rows 3 and 4.
    $cocSheet = preg_replace_callback('~(<row r="([34])"[^>]*>.*?)</row>~s', function ($m) use ($head3, $head4) { return $m[1] . ($m[2] === '3' ? $head3 : $head4) . '</row>'; }, $cocSheet, 2);

    // Consolidated leave per employee: one person's figures and leave. Google Sheets fills them in for whoever is
    // picked in B2; the file holds the first person's.
    $first = $employees[0] ?? null;
    $rows = [];
    $logRanges = array_map(function ($log) { return "'" . $log[0] . "'!A2:F7703"; }, array_values($logs));
    $query = "QUERY({\n" . implode(";\n", $logRanges) . "\n},\n\"SELECT * WHERE Col1 = '\"&B2&\"' ORDER BY Col3\",\n0)";
    $values = $first ? ($allowances[(int) $first['id']] ?? []) : [];
    $cells = '';
    for ($k = 0; $k < 12; $k++) {
        $v = $values[$k] ?? null;
        $formula = $k === 0 ? lw_google("IFERROR(FILTER('SUMMARY OF NON-MONITIZE LEAVE'!C:N,'SUMMARY OF NON-MONITIZE LEAVE'!A:A=\$B\$2),\"\")", $v) : lw_google('"COMPUTED_VALUE"', $v);
        $cells .= lw_cell(1 + $k, 9, $k === 0 ? 37 : ($k === 1 ? 38 : 39), $v, $formula);
    }
    for ($k = 13; $k <= 24; $k++) $cells .= lw_cell($k, 9, 40);
    $rows[9] = lw_row(9, $cells);
    $values = $first ? ($monetized[(int) $first['id']] ?? []) : [];
    $cells = '';
    for ($k = 0; $k < 6; $k++) {
        $v = $values[$k] ?? null;
        $formula = $k === 0 ? lw_google("IFERROR(FILTER('SUMMARY OF MONITIZE LEAVE'!C:H,'SUMMARY OF MONITIZE LEAVE'!A:A=\$B\$2),\"\")", $v) : lw_google('"COMPUTED_VALUE"', $v);
        $cells .= lw_cell(1 + $k, 14, $k < 2 ? 38 : 39, $v, $formula);
    }
    for ($k = 7; $k <= 24; $k++) $cells .= lw_cell($k, 14, 40);
    $rows[14] = lw_row(14, $cells);
    $mine = $first ? array_values(array_filter($allLogged, function ($l) use ($first) { return $l['empId'] === (int) $first['id']; })) : [];
    usort($mine, function ($a, $b) { return $a['from'] <=> $b['from']; });
    $end = max(119, 23 + count($mine) + 10);
    $r = 24;
    $computed = function ($v) { return lw_google('"COMPUTED_VALUE"', $v); };
    foreach ($mine as $k => $l) {
        $rows[$r] = lw_row($r, lw_cell(1, $r, 52, $name($first), $k === 0 ? lw_google($query, $name($first)) : $computed($name($first)))
            . lw_cell(2, $r, 53, $l['title'], $computed($l['title'])) . lw_cell(3, $r, 54, $l['from'], $computed($l['from']))
            . lw_cell(4, $r, 54, $l['to'], $computed($l['to'])) . lw_cell(5, $r, 55, $l['days'], $computed($l['days']))
            . lw_cell(6, $r, 55, $l['label'], $computed($l['label'])), true);
        $r++;
    }
    if (!$mine && $first) { // the query still goes in A24, with nothing to show yet
        $rows[$r] = lw_row($r, lw_cell(1, $r, 52, '', lw_google($query, '')) . lw_cell(2, $r, 53) . lw_cell(4, $r, 54), true);
        $r++;
    }
    for (; $r <= $end; $r++) $rows[$r] = lw_row($r, lw_cell(1, $r, $r >= $end - 1 ? 63 : 52) . lw_cell(2, $r, $r >= $end - 1 ? 63 : 53) . lw_cell(4, $r, 54), true);
    $consolidated = lw_sheet(1, $rows, ['{{ASOF}}' => lw_xml('AS OF ' . strtoupper(date('F j, Y', strtotime($asOf)))),
        '{{PERSON}}' => lw_xml($first ? $name($first) : ''), '{{LAST}}' => (string) $end, '{{NAMES_END}}' => (string) $namesEnd]);

    // The employees directory (hidden, as in the office workbook; its links to each person's own sheet stay blank).
    $rows = [];
    foreach ($employees as $i => $e) $rows[4 + $i] = lw_row(4 + $i, lw_cell(1, 4 + $i, 3, $name($e)) . lw_cell(2, 4 + $i, 12));
    $directory = lw_sheet(2, $rows);

    // The lists the dropdowns read: types of leave, and each person with their position.
    $rows = [];
    $types = array_values(LEAVE_TYPES);
    $highlight = ['Vacation leave', 'Sick leave', 'Maternity leave', 'Special emergency (calamity) leave']; // as the office's marks them
    for ($i = 0, $n = max(22, count($types), $count); $i < $n; $i++) {
        $r = 4 + $i;
        $type = $types[$i] ?? null;
        $e = $employees[$i] ?? null;
        $rows[$r] = lw_row($r, ($type ? lw_cell(1, $r, in_array($type, $highlight, true) ? 91 : 93, LEAVE_WORKBOOK_NAMES[$type]) : lw_cell(1, $r, 6)) . lw_cell(2, $r, 6)
            . ($e ? lw_cell(3, $r, 92, $name($e)) . lw_cell(4, $r, 92, $e['title']) : lw_cell(3, $r, 6) . lw_cell(4, $r, 6)) . lw_cell(5, $r, 6));
    }
    $dropdown = lw_sheet(15, $rows);

    $book = [
        ['CONSOLIDATED LEAVE PER EMPLOYEE', $consolidated, 1, 'A23:F' . $end],
        ['EMPLOYEES DIRECTORY', $directory, null, null],
        ['SUMMARY OF NON-MONITIZE LEAVE', $summaries['non'], null, null],
        ['SUMMARY OF COMPENSATORY TIME-OF', $cocSheet, null, null],
        ['SUMMARY OF MONITIZE LEAVE', $monetizedSheet, null, null],
        ['SUMMARY OF ONE TIME LEAVE', $summaries['one'], null, null],
    ];
    foreach ($logSheets as $log) $book[] = $log;
    $book[] = ['DROPDOWN', $dropdown, null, null];

    $file = leave_workbook_zip($book);
    leave_workbook_note_version($asOf, 'exported', (string) (current_user()['name'] ?? '')); // the version Import compares files with
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="MONITORING OF LEAVE (REGULAR AND COTERM) ' . $year . '.xlsx"');
    header('Content-Length: ' . strlen($file));
    echo $file;
    exit;
}

/* A Y-m-d date as an Excel day number. */
function leave_workbook_day(string $date): int
{
    return (int) round(strtotime($date . ' UTC') / 86400) + 25569;
}

/* The .xlsx package for [[sheet name, worksheet XML, template table or null, table range]], with the office workbook's
   styles and theme. EMPLOYEES DIRECTORY is hidden, as in the office's. */
function leave_workbook_zip(array $book): string
{
    $office = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    $relsNs = 'http://schemas.openxmlformats.org/package/2006/relationships';
    $head = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
    $types = $list = $rels = '';
    $files = [];
    $tableNames = [];
    $tableId = 0;
    foreach ($book as $i => [$name, $xml, $table, $range]) {
        $n = $i + 1;
        $files['xl/worksheets/sheet' . $n . '.xml'] = $xml;
        $types .= '<Override ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml" PartName="/xl/worksheets/sheet' . $n . '.xml"/>';
        $list .= '<sheet state="' . ($name === 'EMPLOYEES DIRECTORY' ? 'hidden' : 'visible') . '" name="' . lw_xml($name) . '" sheetId="' . $n . '" r:id="rId' . ($n + 2) . '"/>';
        $rels .= '<Relationship Id="rId' . ($n + 2) . '" Type="' . $office . '/worksheet" Target="worksheets/sheet' . $n . '.xml"/>';
        if ($table === null) continue;
        $tableId++;
        $tableXml = str_replace('{{REF}}', $range, file_get_contents(LEAVE_WORKBOOK_TEMPLATE . 'table' . $table . '.xml'));
        // A table name can be used once in a workbook: another log made from the same template gets its own.
        preg_match('~ name="([^"]*)"~', $tableXml, $m);
        $tableName = $m[1];
        if (isset($tableNames[$tableName])) {
            $tableName = trim(preg_replace('/[^A-Za-z0-9]+/', '_', $name), '_');
            $tableXml = preg_replace(['~ displayName="[^"]*"~', '~ name="[^"]*"~'], [' displayName="' . $tableName . '"', ' name="' . $tableName . '"'], $tableXml, 1);
        }
        $tableNames[$tableName] = true;
        $tableXml = preg_replace('~ id="\d+"~', ' id="' . $tableId . '"', $tableXml, 1);
        $files['xl/tables/table' . $tableId . '.xml'] = $tableXml;
        $files['xl/worksheets/_rels/sheet' . $n . '.xml.rels'] = $head . '<Relationships xmlns="' . $relsNs . '"><Relationship Id="rId1" Type="' . $office . '/table" Target="../tables/table' . $tableId . '.xml"/></Relationships>';
        $types .= '<Override ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.table+xml" PartName="/xl/tables/table' . $tableId . '.xml"/>';
    }
    $files['[Content_Types].xml'] = $head . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
        . '<Default ContentType="application/xml" Extension="xml"/><Default ContentType="application/vnd.openxmlformats-package.relationships+xml" Extension="rels"/>'
        . $types
        . '<Override ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml" PartName="/xl/workbook.xml"/>'
        . '<Override ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml" PartName="/xl/styles.xml"/>'
        . '<Override ContentType="application/vnd.openxmlformats-officedocument.theme+xml" PartName="/xl/theme/theme1.xml"/></Types>';
    $files['_rels/.rels'] = $head . '<Relationships xmlns="' . $relsNs . '"><Relationship Id="rId1" Type="' . $office . '/officeDocument" Target="xl/workbook.xml"/></Relationships>';
    $files['xl/workbook.xml'] = $head . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="' . $office . '"><workbookPr/><sheets>' . $list . '</sheets><definedNames/><calcPr/></workbook>';
    $files['xl/_rels/workbook.xml.rels'] = $head . '<Relationships xmlns="' . $relsNs . '"><Relationship Id="rId1" Type="' . $office . '/theme" Target="theme/theme1.xml"/>'
        . '<Relationship Id="rId2" Type="' . $office . '/styles" Target="styles.xml"/>' . $rels . '</Relationships>';
    $files['xl/styles.xml'] = file_get_contents(LEAVE_WORKBOOK_TEMPLATE . 'styles.xml');
    $files['xl/theme/theme1.xml'] = file_get_contents(LEAVE_WORKBOOK_TEMPLATE . 'theme1.xml');
    return zip_build($files);
}
