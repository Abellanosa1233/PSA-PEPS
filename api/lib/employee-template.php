<?php
declare(strict_types=1);

/* The Excel template for importing employees (PDS › Import Excel; act_employee_import reads it back), optionally filled
   in with rows. Built here without the zip or Phar extensions, so it works on any host. */

/* The template's columns: [heading, key used by act_employee_import, width, kind]. A * marks the required ones. */
const EMPLOYEE_TEMPLATE_COLUMNS = [
    ['First name *', 'firstName', 20, 'text'],
    ['Last name *', 'lastName', 18, 'text'],
    ['Email', 'email', 30, 'text'],
    ['Position *', 'title', 32, 'text'],
    ['Employment type', 'type', 26, 'type'],
    ['Start date', 'startDate', 16, 'date'],
    ['Annual salary', 'salary', 18, 'money'],
    ['Phone', 'phone', 18, 'text'],
    ['Location', 'location', 18, 'text'],
];

/* The .xlsx file: an "Employees" sheet with the headings (and $rows, each [key => value]), and a "How to fill in" sheet. */
function employee_template_xlsx(array $rows = []): string
{
    $cols = EMPLOYEE_TEMPLATE_COLUMNS;
    $letter = function (int $i): string { return chr(65 + $i); };
    $cell = function (string $ref, $value, int $style) {
        if ($value === null || $value === '') return '<c r="' . $ref . '" s="' . $style . '"/>';
        if (is_int($value) || is_float($value)) return '<c r="' . $ref . '" s="' . $style . '"><v>' . $value . '</v></c>';
        $text = htmlspecialchars(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', (string) $value), ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        return '<c r="' . $ref . '" s="' . $style . '" t="inlineStr"><is><t xml:space="preserve">' . $text . '</t></is></c>';
    };
    // Styles: 1 heading, 2 text, 3 date, 4 money, 5 notes title, 6 notes text.
    $styleFor = ['text' => 2, 'type' => 2, 'date' => 3, 'money' => 4];
    $xml = '<row r="1" ht="28" customHeight="1">';
    foreach ($cols as $i => $c) $xml .= $cell($letter($i) . '1', $c[0], 1);
    $xml .= '</row>';
    $last = max(200, count($rows) + 50); // empty styled rows to type into
    for ($r = 2; $r <= $last; $r++) {
        $values = $rows[$r - 2] ?? [];
        $xml .= '<row r="' . $r . '">';
        foreach ($cols as $i => $c) {
            $value = $values[$c[1]] ?? '';
            if ($c[3] === 'date' && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $value)) $value = (int) round((strtotime($value . ' UTC') / 86400) + 25569);
            $xml .= $cell($letter($i) . $r, $value, $styleFor[$c[3]]);
        }
        $xml .= '</row>';
    }
    $widths = '';
    foreach ($cols as $i => $c) $widths .= '<col min="' . ($i + 1) . '" max="' . ($i + 1) . '" width="' . $c[2] . '" customWidth="1"/>';
    $typeCol = $letter(array_search('type', array_column($cols, 1), true));
    $dateCol = $letter(array_search('startDate', array_column($cols, 1), true));
    $lastCol = $letter(count($cols) - 1);
    $sheet = '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . '<sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
        . '<sheetFormatPr defaultRowHeight="18"/><cols>' . $widths . '</cols><sheetData>' . $xml . '</sheetData>'
        . '<dataValidations count="2">'
        . '<dataValidation type="list" allowBlank="1" showErrorMessage="1" errorTitle="Employment type" error="Pick one from the list." sqref="' . $typeCol . '2:' . $typeCol . $last . '"><formula1>"' . implode(',', EMPLOYEE_TYPES) . '"</formula1></dataValidation>'
        . '<dataValidation type="date" operator="greaterThan" allowBlank="1" showErrorMessage="1" errorTitle="Start date" error="Type a date, like 2024-01-15." sqref="' . $dateCol . '2:' . $dateCol . $last . '"><formula1>1</formula1></dataValidation>'
        . '</dataValidations>'
        . '<pageMargins left="0.4" right="0.4" top="0.5" bottom="0.5" header="0.2" footer="0.2"/></worksheet>';

    $notes = [
        ['How to fill in the employee template', 5],
        ['One employee per row on the Employees sheet. Keep the headings in row 1.', 6],
        ['Columns with * are required: first name, last name and position. Anything else can be left blank and added later in each person’s Employment & sign-in.', 6],
        ['Employment type: pick Regular, Job Order, Contract of Service Worker or Co-Term, or leave it blank to take it from the position. A position on more than one list (e.g. Statistical Analyst) is taken as Regular first, then Co-Term, Contract of Service Worker and Job Order, so pick the type for Contract of Service and Job Order staff.', 6],
        ['Start date: their first day in the office, typed as a date (e.g. 2024-01-15). Until it is added, attendance counts them as employed on every day.', 6],
        ['Annual salary: a number, without the peso sign.', 6],
        ['Email: their work address, if known; each email can be used once. It can be left blank and added later in Employment & sign-in, which they need before they can sign in.', 6],
        ['Middle names, birthdays and the rest go on each person’s Personal Data Sheet after the import.', 6],
        ['Then in PEPS: Personal Data Sheet › Import Excel › choose this file. If any row has a problem, nothing is imported and the row is named.', 6],
    ];
    $noteRows = '';
    foreach ($notes as $i => [$text, $style]) $noteRows .= '<row r="' . ($i + 1) . '"' . ($i === 0 ? ' ht="26" customHeight="1"' : '') . '>' . $cell('A' . ($i + 1), $text, $style) . '</row>';
    $help = '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><cols><col min="1" max="1" width="120" customWidth="1"/></cols><sheetData>' . $noteRows . '</sheetData></worksheet>';

    $main = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    $office = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    $head = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
    return zip_build([
        '[Content_Types].xml' => $head . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            . '<Override PartName="/xl/worksheets/sheet2.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/></Types>',
        '_rels/.rels' => $head . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="' . $office . '/officeDocument" Target="xl/workbook.xml"/></Relationships>',
        'xl/workbook.xml' => $head . '<workbook xmlns="' . $main . '" xmlns:r="' . $office . '"><sheets><sheet name="Employees" sheetId="1" r:id="rId1"/><sheet name="How to fill in" sheetId="2" r:id="rId2"/></sheets></workbook>',
        'xl/_rels/workbook.xml.rels' => $head . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="' . $office . '/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="' . $office . '/worksheet" Target="worksheets/sheet2.xml"/>'
            . '<Relationship Id="rId3" Type="' . $office . '/styles" Target="styles.xml"/></Relationships>',
        'xl/worksheets/sheet1.xml' => $head . $sheet,
        'xl/worksheets/sheet2.xml' => $head . $help,
        'xl/styles.xml' => $head . '<styleSheet xmlns="' . $main . '">'
            . '<numFmts count="2"><numFmt numFmtId="164" formatCode="yyyy-mm-dd"/><numFmt numFmtId="165" formatCode="#,##0.00"/></numFmts>'
            . '<fonts count="3"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font><font><b/><sz val="14"/><name val="Calibri"/></font></fonts>'
            . '<fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FF0038A8"/><bgColor rgb="FF0038A8"/></patternFill></fill></fills>'
            . '<borders count="2"><border><left/><right/><top/><bottom/><diagonal/></border><border><left/><right/><top/><bottom style="thin"><color rgb="FFDCE4EE"/></bottom><diagonal/></border></borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs><cellXfs count="7">'
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            . '<xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1" applyAlignment="1"><alignment vertical="center" wrapText="1"/></xf>'
            . '<xf numFmtId="49" fontId="0" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyBorder="1"/>'
            . '<xf numFmtId="164" fontId="0" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyBorder="1"/>'
            . '<xf numFmtId="165" fontId="0" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyBorder="1"/>'
            . '<xf numFmtId="0" fontId="2" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0" applyAlignment="1"><alignment wrapText="1"/></xf>'
            . '</cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>',
    ]);
}

/* A zip archive of [name => contents], deflated when zlib is there and stored otherwise. */
function zip_build(array $files): string
{
    $data = $central = '';
    $time = ((int) date('G') << 11) | ((int) date('i') << 5) | ((int) date('s') >> 1);
    $day = (int) ((((int) date('Y') - 1980) << 9) | ((int) date('n') << 5) | (int) date('j'));
    foreach ($files as $name => $content) {
        $crc = crc32($content);
        $packed = function_exists('gzdeflate') ? gzdeflate($content, 6) : false;
        $method = $packed === false ? 0 : 8;
        $body = $packed === false ? $content : $packed;
        $local = pack('VvvvvvVVVvv', 0x04034b50, 20, 0x0800, $method, $time, $day, $crc, strlen($body), strlen($content), strlen($name), 0);
        $central .= pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, 0x0800, $method, $time, $day, $crc, strlen($body), strlen($content), strlen($name), 0, 0, 0, 0, 0, strlen($data)) . $name;
        $data .= $local . $name . $body;
    }
    return $data . $central . pack('VvvvvVVv', 0x06054b50, 0, 0, count($files), count($files), strlen($central), strlen($data), 0);
}
