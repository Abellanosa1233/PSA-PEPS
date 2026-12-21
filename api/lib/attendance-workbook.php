<?php
declare(strict_types=1);

/* The attendance Excel export: sheet 1 is the month of the chosen date (everyone, one column per day), sheet 2 its week
   (Sunday to Saturday, like the calendars) with each day's times. Taken from the DTR, so corrections and HR edits show. */

function attendance_workbook_cell(string $address, $value, int $style): string
{
    if (is_int($value) || is_float($value)) {
        return '<c r="' . $address . '" s="' . $style . '"><v>' . json_encode($value) . '</v></c>';
    }
    $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', (string) $value);
    if ($value === '') return '<c r="' . $address . '" s="' . $style . '"/>';
    $value = htmlspecialchars($value, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    return '<c r="' . $address . '" s="' . $style . '" t="inlineStr"><is><t xml:space="preserve">' . $value . '</t></is></c>';
}

function attendance_workbook_column(int $number): string
{
    return ($number > 26 ? chr(64 + intdiv($number - 1, 26)) : '') . chr(65 + ($number - 1) % 26);
}

/* The mark for each day on the monthly sheet: status (attendance_day_status) => [mark, cell style, meaning]. */
const ATTENDANCE_MARKS = [
    'present' => ['P', 8, 'Present'], 'late' => ['L', 9, 'Late'], 'early' => ['E', 9, 'Left early'], 'incomplete' => ['N', 9, 'No time-out'],
    'absent' => ['A', 10, 'Absent'], 'leave' => ['LV', 11, 'On leave'], 'order' => ['OB', 11, 'Special or Travel Order'], 'remote' => ['R', 8, 'Remote work'],
    'holiday' => ['H', 7, 'Holiday'], 'nowork' => ['NW', 7, 'No-work day'], 'weekend' => ['', 7, ''],
];

/* A worksheet: the office heading, then $rows from row 6 as [[value, style], …]. $freeze is the first cell that scrolls. */
function attendance_workbook_sheet(string $title, array $rows, array $widths, string $freeze, string $filter = ''): string
{
    $last = attendance_workbook_column(count($widths));
    $xml = $merges = '';
    foreach ([['Philippine Statistics Authority', 1, 23], ['Northern Mindanao', 2, 17], ['Misamis Oriental, Cagayan de Oro City', 2, 17], [$title, 2, 20]] as $i => [$text, $style, $height]) {
        $row = $i + 1;
        $xml .= '<row r="' . $row . '" ht="' . $height . '" customHeight="1">' . attendance_workbook_cell('B' . $row, $text, $style) . '</row>';
        $merges .= '<mergeCell ref="B' . $row . ':' . $last . $row . '"/>';
    }
    foreach ($rows as $i => $cells) {
        $xml .= '<row r="' . ($i + 6) . '"' . ($i === 0 ? ' ht="32" customHeight="1"' : '') . '>';
        foreach ($cells as $column => [$value, $style]) $xml .= attendance_workbook_cell(attendance_workbook_column($column + 1) . ($i + 6), $value, $style);
        $xml .= '</row>';
    }
    $columns = '';
    foreach ($widths as $i => $width) $columns .= '<col min="' . ($i + 1) . '" max="' . ($i + 1) . '" width="' . $width . '" customWidth="1"/>';
    $x = ord($freeze[0]) - 65;
    $y = (int) substr($freeze, 1) - 1;
    return '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
        . '<sheetPr><pageSetUpPr fitToPage="1"/></sheetPr>'
        . '<sheetViews><sheetView workbookViewId="0"><pane ' . ($x ? 'xSplit="' . $x . '" ' : '') . 'ySplit="' . $y . '" topLeftCell="' . $freeze . '" activePane="' . ($x ? 'bottomRight' : 'bottomLeft') . '" state="frozen"/></sheetView></sheetViews>'
        . '<cols>' . $columns . '</cols><sheetData>' . $xml . '</sheetData>'
        . ($filter !== '' ? '<autoFilter ref="' . $filter . '"/>' : '')
        . '<mergeCells count="4">' . $merges . '</mergeCells>'
        . '<pageMargins left="0.4" right="0.4" top="0.5" bottom="0.5" header="0.3" footer="0.3"/><pageSetup paperSize="9" orientation="landscape" fitToWidth="1" fitToHeight="0"/>'
        . '<drawing r:id="rId1"/></worksheet>';
}

function attendance_workbook(array $state, string $date): string
{
    $today = $state['today'];
    $day = new DateTimeImmutable($date);
    $first = $day->modify('first day of this month');
    $last = $day->modify('last day of this month');
    $sunday = $day->modify('-' . $day->format('w') . ' days');
    $saturday = $sunday->modify('+6 days');
    $from = min($first, $sunday);
    $to = max($last, $saturday);
    $people = array_filter($state['employees'], function ($p) use ($from, $to) {
        return $p['startDate'] <= $to->format('Y-m-d') && (!$p['endDate'] || $p['endDate'] >= $from->format('Y-m-d')) && ($p['status'] === 'Active' || $p['endDate']);
    });
    usort($people, function ($a, $b) { return strcasecmp(employee_name($a), employee_name($b)); });

    // Sheet 1, the month.
    $head = [['Employee', 3]];
    for ($d = $first; $d <= $last; $d = $d->modify('+1 day')) $head[] = [$d->format('D') . "\n" . $d->format('j'), 6];
    foreach (['Days present', 'Late', 'Left early', 'No time-out', 'Absent', 'On leave', 'On order', 'Hours'] as $label) $head[] = [$label, 6];
    $monthly = [$head];
    $week = [];
    foreach ($people as $p) {
        $cells = [[employee_name($p), 12]];
        $count = ['present' => 0, 'late' => 0, 'early' => 0, 'incomplete' => 0, 'absent' => 0, 'leave' => 0, 'order' => 0];
        $minutes = 0;
        $employed = false;
        foreach (dtr_card($p, $from, $to, $today)['rows'] as $row) {
            [$status, $label] = attendance_day_status($row, $p, $today);
            $worked = (int) array_sum(dtr_worked($row['slots']));
            if ($row['date'] >= $sunday->format('Y-m-d') && $row['date'] <= $saturday->format('Y-m-d')) $week[$row['date']][] = [$p, $row, $status, $label, $worked];
            if ($row['date'] < $first->format('Y-m-d') || $row['date'] > $last->format('Y-m-d')) continue;
            $cells[] = array_slice(ATTENDANCE_MARKS[$status] ?? ['', $row['weekend'] ? 7 : 8], 0, 2);
            if ($status === 'outside') continue;
            $employed = true;
            $minutes += $worked;
            if (in_array($status, ['present', 'late', 'early', 'incomplete'], true)) {
                // One day can be late and also left early or without a time-out: each is counted.
                $count['present']++;
                if (attendance_late('amIn', $row['slots']['amIn'], $row) || attendance_late('pmIn', $row['slots']['pmIn'], $row)) $count['late']++;
                if ($status === 'incomplete') $count['incomplete']++;
                elseif ($row['early']) $count['early']++;
            } elseif (isset($count[$status])) {
                $count[$status]++;
            }
        }
        if (!$employed) continue; // only employed in the part of the week outside this month
        foreach ($count as $n) $cells[] = [$n, 8];
        $cells[] = [$minutes / 1440, 13];
        $monthly[] = $cells;
    }
    $monthly[] = [];
    foreach (ATTENDANCE_MARKS as [$mark, , $meaning]) if ($mark !== '') $monthly[] = [[$mark . ' = ' . $meaning, 0]];
    $sheet1 = attendance_workbook_sheet('Monthly Attendance | ' . $first->format('F Y'), $monthly,
        array_merge([30], array_fill(0, (int) $last->format('j'), 5), [9, 7, 7, 9, 8, 8, 8, 9]), 'B7');

    // Sheet 2, the week, day by day.
    $weekly = [array_map(function ($label) { return [$label, 3]; }, ['Date', 'Day', 'Employee', 'Status', 'Morning in', 'Morning out', 'Afternoon in', 'Afternoon out', 'Hours'])];
    ksort($week);
    foreach ($week as $weekDate => $entries) {
        $at = new DateTimeImmutable($weekDate, new DateTimeZone('UTC'));
        foreach ($entries as [$p, $row, $status, $label, $worked]) {
            if (in_array($status, ['weekend', 'future', 'outside'], true)) continue;
            $cells = [[(int) (25569 + $at->getTimestamp() / 86400), 4], [$at->format('l'), 12], [employee_name($p), 12], [$label, 12]];
            foreach (['amIn', 'amOut', 'pmIn', 'pmOut'] as $slot) $cells[] = $row['slots'][$slot] !== null ? [dtr_minutes($row['slots'][$slot]) / 1440, 5] : ['', 12];
            $cells[] = $worked > 0 ? [$worked / 1440, 13] : ['', 12];
            $weekly[] = $cells;
        }
    }
    $empty = count($weekly) === 1;
    if ($empty) $weekly[] = [['No attendance for this week yet.', 0]];
    $title = 'Weekly Attendance | ' . $sunday->format($sunday->format('Y') === $saturday->format('Y') ? 'F j' : 'F j, Y') . ' – ' . $saturday->format('F j, Y');
    $sheet2 = attendance_workbook_sheet($title, $weekly, [14, 13, 30, 42, 15, 16, 16, 18, 11], 'A7', $empty ? '' : 'A6:I' . (count($weekly) + 5));

    $main = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    $office = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    $relationship = function (array $targets) use ($office): string {
        $xml = '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';
        foreach ($targets as $i => [$type, $target]) $xml .= '<Relationship Id="rId' . ($i + 1) . '" Type="' . $office . '/' . $type . '" Target="' . $target . '"/>';
        return $xml . '</Relationships>';
    };
    $types = '';
    foreach ([1, 2] as $n) {
        $types .= '<Override PartName="/xl/worksheets/sheet' . $n . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            . '<Override PartName="/xl/drawings/drawing' . $n . '.xml" ContentType="application/vnd.openxmlformats-officedocument.drawing+xml"/>';
    }
    $box = 'borderId="1" xfId="0" applyBorder="1"';
    $center = 'applyAlignment="1"><alignment horizontal="center" vertical="center" wrapText="1"/></xf>';
    $fill = function (string $rgb): string { return '<fill><patternFill patternType="solid"><fgColor rgb="FF' . $rgb . '"/><bgColor indexed="64"/></patternFill></fill>'; };
    $side = function (string $name): string { return '<' . $name . ' style="thin"><color rgb="FFD0D5DD"/></' . $name . '>'; };
    $logo = <<<'XML'
<xdr:wsDr xmlns:xdr="http://schemas.openxmlformats.org/drawingml/2006/spreadsheetDrawing" xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">
  <xdr:oneCellAnchor>
    <xdr:from><xdr:col>0</xdr:col><xdr:colOff>76200</xdr:colOff><xdr:row>0</xdr:row><xdr:rowOff>76200</xdr:rowOff></xdr:from>
    <xdr:ext cx="838200" cy="838200"/>
    <xdr:pic>
      <xdr:nvPicPr><xdr:cNvPr id="1" name="Philippine Statistics Authority logo"/><xdr:cNvPicPr/></xdr:nvPicPr>
      <xdr:blipFill><a:blip r:embed="rId1"/><a:stretch><a:fillRect/></a:stretch></xdr:blipFill>
      <xdr:spPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="838200" cy="838200"/></a:xfrm><a:prstGeom prst="rect"><a:avLst/></a:prstGeom></xdr:spPr>
    </xdr:pic>
    <xdr:clientData/>
  </xdr:oneCellAnchor>
</xdr:wsDr>
XML;
    $parts = [
        '[Content_Types].xml' => '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/><Default Extension="png" ContentType="image/png"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>' . $types . '</Types>',
        '_rels/.rels' => $relationship([['officeDocument', 'xl/workbook.xml']]),
        'xl/workbook.xml' => '<workbook xmlns="' . $main . '" xmlns:r="' . $office . '"><bookViews><workbookView/></bookViews>'
            . '<sheets><sheet name="Monthly" sheetId="1" r:id="rId1"/><sheet name="Weekly" sheetId="2" r:id="rId2"/></sheets>'
            . '<definedNames><definedName name="_xlnm.Print_Titles" localSheetId="0">Monthly!$6:$6</definedName><definedName name="_xlnm.Print_Titles" localSheetId="1">Weekly!$6:$6</definedName></definedNames></workbook>',
        'xl/_rels/workbook.xml.rels' => $relationship([['worksheet', 'worksheets/sheet1.xml'], ['worksheet', 'worksheets/sheet2.xml'], ['styles', 'styles.xml']]),
        'xl/worksheets/sheet1.xml' => $sheet1,
        'xl/worksheets/sheet2.xml' => $sheet2,
        // Cell styles: 0 plain, 1 title, 2 heading, 3 column heading, 4 date, 5 time, 6 centred column heading, 7 day off,
        // 8 centred, 9 late or incomplete, 10 absent, 11 leave or order, 12 text, 13 hours.
        'xl/styles.xml' => '<styleSheet xmlns="' . $main . '">'
            . '<numFmts count="3"><numFmt numFmtId="164" formatCode="yyyy-mm-dd"/><numFmt numFmtId="165" formatCode="h:mm AM/PM"/><numFmt numFmtId="166" formatCode="[h]:mm"/></numFmts>'
            . '<fonts count="3"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="17"/><color rgb="FF0038A8"/><name val="Calibri"/></font><font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font></fonts>'
            . '<fills count="7"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill>' . $fill('0038A8') . $fill('EAECF0') . $fill('FEF0C7') . $fill('FEE4E2') . $fill('D1E9FF') . '</fills>'
            . '<borders count="2"><border><left/><right/><top/><bottom/><diagonal/></border><border>' . $side('left') . $side('right') . $side('top') . $side('bottom') . '<diagonal/></border></borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="14"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            . '<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>'
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>'
            . '<xf numFmtId="0" fontId="2" fillId="2" ' . $box . ' applyFont="1" applyFill="1" applyAlignment="1"><alignment vertical="center"/></xf>'
            . '<xf numFmtId="164" fontId="0" fillId="0" ' . $box . ' applyNumberFormat="1"/>'
            . '<xf numFmtId="165" fontId="0" fillId="0" ' . $box . ' applyNumberFormat="1"/>'
            . '<xf numFmtId="0" fontId="2" fillId="2" ' . $box . ' applyFont="1" applyFill="1" ' . $center
            . '<xf numFmtId="0" fontId="0" fillId="3" ' . $box . ' applyFill="1" ' . $center
            . '<xf numFmtId="0" fontId="0" fillId="0" ' . $box . ' ' . $center
            . '<xf numFmtId="0" fontId="0" fillId="4" ' . $box . ' applyFill="1" ' . $center
            . '<xf numFmtId="0" fontId="0" fillId="5" ' . $box . ' applyFill="1" ' . $center
            . '<xf numFmtId="0" fontId="0" fillId="6" ' . $box . ' applyFill="1" ' . $center
            . '<xf numFmtId="0" fontId="0" fillId="0" ' . $box . '/>'
            . '<xf numFmtId="166" fontId="0" fillId="0" ' . $box . ' applyNumberFormat="1"/></cellXfs>'
            . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>',
    ];
    foreach ([1, 2] as $n) {
        $parts['xl/worksheets/_rels/sheet' . $n . '.xml.rels'] = $relationship([['drawing', '../drawings/drawing' . $n . '.xml']]);
        $parts['xl/drawings/drawing' . $n . '.xml'] = $logo;
        $parts['xl/drawings/_rels/drawing' . $n . '.xml.rels'] = $relationship([['image', '../media/psa-logo.png']]);
    }
    // zip_build (employee-template.php), not PharData, whose zip entries made Excel "repair" the file on opening.
    $files = array_map(function ($xml) { return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . $xml; }, $parts);
    $files['xl/media/psa-logo.png'] = (string) file_get_contents(__DIR__ . '/../../assets/psa-logo-excel.png');
    return zip_build($files);
}

function download_attendance_workbook(array $state, string $date): void
{
    $file = attendance_workbook($state, $date);
    $day = new DateTimeImmutable($date);
    $sunday = $day->modify('-' . $day->format('w') . ' days');
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="PSA-Attendance-' . $day->format('Y-m') . '-week-of-' . $sunday->format('Y-m-d') . '.xlsx"');
    header('Content-Length: ' . strlen($file));
    echo $file;
    exit;
}
