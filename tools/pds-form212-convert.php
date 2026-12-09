<?php
/* Converts HR's CS Form 212 (Revised 2026) workbook into a layout the PDS page draws (Version 2).
   Run it again only if CSC or HR changes the template. From the project folder (Windows 10+ has tar):
     mkdir %TEMP%\pds212 && tar -xf tools/pds-form212/CS-Form-No.-212-Revised-2026-Personal-Data-Sheet-PDS.xlsx -C %TEMP%\pds212
     php tools/pds-form212-convert.php %TEMP%\pds212/xl api/lib/pds-form212.json assets/css/pds-form212.css
   (the cells answers are written into are in views/partials/pds-form212.php)
   For each sheet's print area: column widths and row heights in px, every visible cell (merged cells
   as one, with rowspan/colspan), its style class and its text (rich text kept), and the tick boxes
   (from the VML drawings) with their position in px. The styles become CSS classes (.f212 .xN). */
[$_, $dir, $outJson, $outCss] = $argv;
const MDW = 7; // max digit width of the default font (Arial 10), px

$read = function ($p) use ($dir) { return file_get_contents("$dir/$p"); };
$ns = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';

/* ---------- colours ---------- */
$indexed = ['000000','FFFFFF','FF0000','00FF00','0000FF','FFFF00','FF00FF','00FFFF','000000','FFFFFF','FF0000','00FF00','0000FF','FFFF00','FF00FF','00FFFF',
    '800000','008000','000080','808000','800080','008080','C0C0C0','808080','9999FF','993366','FFFFCC','CCFFFF','660066','FF8080','0066CC','CCCCFF',
    '000080','FF00FF','FFFF00','00FFFF','800080','800000','008080','0000FF','00CCFF','CCFFFF','CCFFCC','FFFF99','99CCFF','FF99CC','CC99FF','FFCC99',
    '3366FF','33CCCC','99CC00','FFCC00','FF9900','FF6600','666699','969696','003366','339966','003300','333300','993300','993366','333399','333333'];
$theme = [];
$tx = simplexml_load_string($read('theme/theme1.xml'));
$tx->registerXPathNamespace('a', 'http://schemas.openxmlformats.org/drawingml/2006/main');
$scheme = $tx->xpath('//a:clrScheme')[0];
foreach (['dk1', 'lt1', 'dk2', 'lt2', 'accent1', 'accent2', 'accent3', 'accent4', 'accent5', 'accent6', 'hlink', 'folHlink'] as $k) {
    $node = $scheme->children('http://schemas.openxmlformats.org/drawingml/2006/main')->{$k};
    $c = $node->children('http://schemas.openxmlformats.org/drawingml/2006/main');
    // attributes of namespaced elements are read with attributes()
    $theme[] = isset($c->srgbClr) ? (string) $c->srgbClr->attributes()['val'] : ((string) $c->sysClr->attributes()['lastClr'] ?: '000000');
}
// Excel's theme index order swaps dk/lt: 0 lt1, 1 dk1, 2 lt2, 3 dk2.
$themeOrder = [$theme[1], $theme[0], $theme[3], $theme[2], $theme[4], $theme[5], $theme[6], $theme[7], $theme[8], $theme[9], $theme[10], $theme[11]];
function tint(string $hex, float $t): string {
    $rgb = array_map('hexdec', str_split($hex, 2));
    foreach ($rgb as &$v) $v = $t < 0 ? $v * (1 + $t) : $v + (255 - $v) * $t;
    return vsprintf('%02X%02X%02X', array_map('round', $rgb));
}
$color = function ($node) use ($indexed, $themeOrder): ?string {
    if ($node === null || !count($node->attributes())) return null;
    if (isset($node['rgb'])) $hex = substr((string) $node['rgb'], -6);
    elseif (isset($node['theme'])) $hex = $themeOrder[(int) $node['theme']] ?? '000000';
    elseif (isset($node['indexed'])) { $i = (int) $node['indexed']; if ($i >= 64) return null; $hex = $indexed[$i]; }
    else return null;
    if (isset($node['tint'])) $hex = tint($hex, (float) $node['tint']);
    return '#' . strtolower($hex);
};

/* ---------- styles ---------- */
$st = simplexml_load_string($read('styles.xml'));
$fontCss = function ($f) use ($color) {
    $css = [];
    $name = (string) ($f->name['val'] ?? $f->rFont['val'] ?? 'Arial');
    $css[] = 'font-family:' . ($name === 'Arial Narrow' ? '"Arial Narrow",Arial,sans-serif' : ($name === 'Arial Black' ? '"Arial Black",Arial,sans-serif' : '"' . $name . '",Arial,sans-serif'));
    if (isset($f->sz)) $css[] = 'font-size:' . (float) $f->sz['val'] . 'pt';
    if (isset($f->b) && (string) ($f->b['val'] ?? '1') !== '0') $css[] = 'font-weight:700';
    if (isset($f->i) && (string) ($f->i['val'] ?? '1') !== '0') $css[] = 'font-style:italic';
    if (isset($f->u)) $css[] = 'text-decoration:underline';
    if (isset($f->strike)) $css[] = 'text-decoration:line-through';
    if (isset($f->vertAlign) && (string) $f->vertAlign['val'] === 'superscript') $css[] = 'vertical-align:super;font-size:smaller';
    $c = $color($f->color ?? null);
    if ($c) $css[] = 'color:' . $c;
    return $css;
};
$fonts = []; foreach ($st->fonts->font as $f) $fonts[] = $fontCss($f);
$fills = [];
foreach ($st->fills->fill as $f) {
    $p = $f->patternFill;
    $type = (string) ($p['patternType'] ?? 'none');
    $fills[] = $type === 'solid' ? ($color($p->fgColor ?? null) ?? null) : ($type !== 'none' && $type !== 'gray125' ? ($color($p->fgColor ?? null) ?? null) : null);
}
$borderCss = function ($side) use ($color) {
    $style = (string) ($side['style'] ?? '');
    if ($style === '') return null;
    $map = ['thin' => '1px solid', 'hair' => '1px solid', 'dotted' => '1px dotted', 'dashed' => '1px dashed', 'medium' => '2px solid',
        'mediumDashed' => '2px dashed', 'dashDot' => '1px dashed', 'mediumDashDot' => '2px dashed', 'dashDotDot' => '1px dotted',
        'mediumDashDotDot' => '2px dotted', 'slantDashDot' => '2px dashed', 'thick' => '3px solid', 'double' => '3px double'];
    return ($map[$style] ?? '1px solid') . ' ' . ($color($side->color ?? null) ?? '#000');
};
$borders = [];
foreach ($st->borders->border as $b) {
    $borders[] = ['l' => $borderCss($b->left), 'r' => $borderCss($b->right), 't' => $borderCss($b->top), 'b' => $borderCss($b->bottom)];
}
$xfs = [];
foreach ($st->cellXfs->xf as $xf) {
    $a = $xf->alignment;
    $xfs[] = [
        'font' => (int) $xf['fontId'], 'fill' => (int) $xf['fillId'], 'border' => (int) $xf['borderId'],
        'h' => (string) ($a['horizontal'] ?? ''), 'v' => (string) ($a['vertical'] ?? ''), 'wrap' => (string) ($a['wrapText'] ?? '') === '1',
        'indent' => (int) ($a['indent'] ?? 0), 'rot' => (int) ($a['textRotation'] ?? 0), 'shrink' => (string) ($a['shrinkToFit'] ?? '') === '1',
    ];
}

/* ---------- shared strings (rich text kept as HTML) ---------- */
$esc = function ($s) { return htmlspecialchars($s, ENT_QUOTES | ENT_HTML5, 'UTF-8'); };
$strings = [];
$sx = simplexml_load_string($read('sharedStrings.xml'));
foreach ($sx->si as $si) {
    if (isset($si->r) && count($si->r)) {
        $html = '';
        foreach ($si->r as $r) {
            $text = $esc((string) $r->t);
            $css = isset($r->rPr) ? implode(';', $fontCss($r->rPr)) : '';
            $html .= $css !== '' ? '<span style="' . $esc($css) . '">' . $text . '</span>' : $text;
        }
        $strings[] = $html;
    } else {
        $strings[] = $esc((string) $si->t);
    }
}

/* ---------- sheets ---------- */
$colIndex = function ($letters) { $n = 0; foreach (str_split($letters) as $ch) $n = $n * 26 + ord($ch) - 64; return $n; };
$split = function ($ref) use ($colIndex) { preg_match('/^([A-Z]+)(\d+)$/', $ref, $m); return [(int) $m[2], $colIndex($m[1])]; };
$wb = simplexml_load_string($read('workbook.xml'));
$rels = simplexml_load_string($read('_rels/workbook.xml.rels'));
$targets = []; foreach ($rels->Relationship as $r) $targets[(string) $r['Id']] = (string) $r['Target'];
$printAreas = [];
foreach ($wb->definedNames->definedName as $d) {
    if ((string) $d['name'] === '_xlnm.Print_Area') $printAreas[(int) $d['localSheetId']] = (string) $d;
}
// Answer cells the template leaves unmerged, merged here so an answer has room (the row's other answer rows are merged).
$extraMerges = [
    'C3' => array_merge(...array_map(function ($r) { return ["A$r:D$r", "I$r:K$r"]; }, range(12, 21))),
    'C4' => ['K44:M44', 'K46:M46', 'K48:M48'],
];
// The pages used: 1–4, and the continuation sheets shown when a table runs over.
$keys = ['C1', 'C2', 'C3', 'C4', 'C5', 'C6', 'C7', 'C8', 'C9', 'C10', 'C11'];
$out = [];
$usedStyles = [];
foreach ($wb->sheets->sheet as $i => $sheet) {}
$sheetIndex = 0;
foreach ($wb->sheets->sheet as $sheet) {
    $idx = $sheetIndex++;
    $key = $keys[$idx] ?? null;
    if ($key === null) continue;
    $rid = (string) $sheet->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'];
    $path = 'xl/' . preg_replace('#^/?xl/#', '', $targets[$rid]);
    $path = preg_replace('#^xl/#', '', $path);
    $x = simplexml_load_string($read($path));
    // print area
    // C8 (education continuation) has no print area in the template: its form runs A2:N44.
    $area = preg_replace('/^.*!/', '', $printAreas[$idx] ?? ($key === 'C8' ? 'A2:N44' : ''));
    [$a1, $a2] = explode(':', str_replace('$', '', $area));
    [$r1, $c1] = $split($a1); [$r2, $c2] = $split($a2);
    // columns
    $defW = (float) ($x->sheetFormatPr['defaultColWidth'] ?? 8.43);
    $widths = [];
    for ($c = 1; $c <= $c2; $c++) $widths[$c] = $defW;
    $hiddenCols = [];
    foreach ($x->cols->col ?? [] as $col) {
        for ($c = (int) $col['min']; $c <= min((int) $col['max'], $c2); $c++) {
            $widths[$c] = (float) $col['width'];
            if ((string) $col['hidden'] === '1') $hiddenCols[$c] = true;
        }
    }
    $colPx = []; for ($c = $c1; $c <= $c2; $c++) $colPx[$c] = isset($hiddenCols[$c]) ? 0 : (int) round($widths[$c] * MDW);
    // rows and cells
    $defH = (float) ($x->sheetFormatPr['defaultRowHeight'] ?? 15);
    $rowPx = []; $cells = [];
    for ($r = $r1; $r <= $r2; $r++) $rowPx[$r] = round($defH * 96 / 72, 2);
    $boolOrLink = [];
    foreach ($x->sheetData->row as $row) {
        $r = (int) $row['r'];
        if ($r < $r1 || $r > $r2) continue;
        if (isset($row['ht'])) $rowPx[$r] = round((float) $row['ht'] * 96 / 72, 2);
        if ((string) $row['hidden'] === '1') $rowPx[$r] = 0;
        foreach ($row->c as $c) {
            [$rr, $cc] = $split((string) $c['r']);
            if ($cc < $c1 || $cc > $c2) continue;
            $t = (string) $c['t'];
            $v = isset($c->v) ? (string) $c->v : (isset($c->is->t) ? (string) $c->is->t : '');
            $html = '';
            if ($t === 's') $html = $strings[(int) $v] ?? '';
            elseif ($t === 'b' || isset($c->f)) $html = ''; // tick-box helpers and formulas: not shown
            elseif ($t === 'str' || $t === 'inlineStr') $html = $esc($v);
            else $html = $v === '' ? '' : $esc($v);
            $cells["$rr,$cc"] = ['s' => (int) $c['s'], 'html' => $html];
        }
    }
    // a dropdown's linked cell holds the selected index: not shown
    if ($key === 'C1') unset($cells['16,10']);
    // merges
    $merges = [];
    foreach ($x->mergeCells->mergeCell ?? [] as $m) $merges[] = (string) $m['ref'];
    foreach ($extraMerges[$key] ?? [] as $m) $merges[] = $m;
    $covered = []; $span = [];
    foreach ($merges as $m) {
        [$ma, $mb] = explode(':', $m);
        [$mr1, $mc1] = $split($ma); [$mr2, $mc2] = $split($mb);
        if ($mr1 < $r1 || $mc1 < $c1 || $mr1 > $r2 || $mc1 > $c2) continue;
        $mr2 = min($mr2, $r2); $mc2 = min($mc2, $c2);
        // the first visible row and column of the range hold the cell
        $top = $mr1; while ($top <= $mr2 && $rowPx[$top] == 0) $top++;
        $left = $mc1; while ($left <= $mc2 && $colPx[$left] == 0) $left++;
        if ($top > $mr2 || $left > $mc2) { for ($r = $mr1; $r <= $mr2; $r++) for ($c = $mc1; $c <= $mc2; $c++) $covered["$r,$c"] = true; continue; }
        $rs = 0; for ($r = $mr1; $r <= $mr2; $r++) if ($rowPx[$r] > 0) $rs++;
        $cs = 0; for ($c = $mc1; $c <= $mc2; $c++) if ($colPx[$c] > 0) $cs++;
        for ($r = $mr1; $r <= $mr2; $r++) for ($c = $mc1; $c <= $mc2; $c++) if ($r !== $top || $c !== $left) $covered["$r,$c"] = true;
        $span["$top,$left"] = [$rs, $cs, $mr1, $mc1, $mr2, $mc2];
        if (!isset($cells["$top,$left"]) && isset($cells["$mr1,$mc1"])) $cells["$top,$left"] = $cells["$mr1,$mc1"];
    }
    // the grid: one entry per visible cell, borders of a merged cell from its edge cells
    $rowsOut = [];
    for ($r = $r1; $r <= $r2; $r++) {
        if ($rowPx[$r] == 0) continue;
        $line = [];
        for ($c = $c1; $c <= $c2; $c++) {
            if ($colPx[$c] == 0 || isset($covered["$r,$c"])) continue;
            $cell = $cells["$r,$c"] ?? ['s' => null, 'html' => ''];
            $entry = ['c' => $c];
            [$rs, $cs, $mr1, $mc1, $mr2, $mc2] = $span["$r,$c"] ?? [1, 1, $r, $c, $r, $c];
            if ($rs > 1) $entry['rs'] = $rs;
            if ($cs > 1) $entry['cs'] = $cs;
            $styleOf = function ($rr, $cc) use ($cells, $x) { return $cells["$rr,$cc"]['s'] ?? null; };
            $s = $cell['s'];
            if ($s !== null) { $entry['s'] = $s; $usedStyles[$s] = true; }
            // edge borders for merged cells: right from the top-right cell, bottom from the bottom-left cell
            if ($rs > 1 || $cs > 1) {
                $sr = $styleOf($mr1, $mc2); $sb = $styleOf($mr2, $mc1);
                if ($sr !== null && $sr !== $s) { $entry['sr'] = $sr; $usedStyles[$sr] = true; }
                if ($sb !== null && $sb !== $s) { $entry['sb'] = $sb; $usedStyles[$sb] = true; }
            }
            if ($cell['html'] !== '') $entry['t'] = $cell['html'];
            $entry['ref'] = chr(64 + $c) . $r;
            $line[] = $entry;
        }
        $rowsOut[] = ['r' => $r, 'h' => $rowPx[$r], 'cells' => $line];
    }
    // tick boxes and the country dropdown, positioned in px from the print area's top-left
    $controls = [];
    $relsX = @$read('worksheets/_rels/' . basename($path) . '.rels');
    if ($relsX && preg_match('#Target="\.\./drawings/(vmlDrawing\d+\.vml)"#', $relsX, $vm)) {
        $leftOf = function ($col, $off) use ($colPx, $c1) { $x = 0; for ($c = $c1; $c < $col + 1; $c++) $x += $colPx[$c] ?? 0; return $x + $off; };
        $topOf = function ($row, $off) use ($rowPx, $r1) { $y = 0; for ($r = $r1; $r < $row + 1; $r++) $y += $rowPx[$r] ?? 0; return $y + $off; };
        preg_match_all('/<v:shape id="[^"]*".*?<\/v:shape>/s', $read('drawings/' . $vm[1]), $sh);
        foreach ($sh[0] as $s) {
            preg_match('/ObjectType="(\w+)"/', $s, $t);
            if (!in_array($t[1] ?? '', ['Checkbox', 'Drop'], true)) continue;
            preg_match('/<x:Anchor>\s*([^<]+)</', $s, $a); preg_match('/<x:FmlaLink>([^<]+)/', $s, $l);
            $n = array_map('intval', explode(',', preg_replace('/\s+/', '', $a[1])));
            $label = trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags(preg_replace('/<x:ClientData.*$/s', '', $s)))));
            $x0 = $leftOf($n[0], $n[1]); $y0 = $topOf($n[2], $n[3]); $x1 = $leftOf($n[4], $n[5]); $y1 = $topOf($n[6], $n[7]);
            $controls[] = ['type' => strtolower($t[1]), 'label' => $label, 'link' => $l[1] ?? '', 'x' => $x0, 'y' => $y0, 'w' => max(0, $x1 - $x0), 'h' => max(0, $y1 - $y0)];
        }
    }
    // page setup: the template's margins (inches)
    $pm = $x->pageMargins;
    $out[$key] = [
        'name' => (string) $sheet['name'],
        'cols' => array_values($colPx),
        'firstCol' => $c1,
        'rows' => $rowsOut,
        'controls' => $controls,
        'margins' => ['l' => (float) ($pm['left'] ?? .25), 'r' => (float) ($pm['right'] ?? .25), 't' => (float) ($pm['top'] ?? .5), 'b' => (float) ($pm['bottom'] ?? .5)],
        'width' => array_sum($colPx),
        'height' => array_sum(array_column($rowsOut, 'h')),
    ];
}
file_put_contents($outJson, json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

/* ---------- CSS: one class per style used ---------- */
ksort($usedStyles);
$css = "/* GENERATED from HR's CS-Form-No.-212-Revised-2026-Personal-Data-Sheet-PDS.xlsx by the form212 converter: do not edit by hand.\n"
    . "   One class per cell style of the template (font, fill, borders, alignment). Used by views/partials/pds-form212.php. */\n";
foreach (array_keys($usedStyles) as $s) {
    $xf = $xfs[$s];
    $rules = $fonts[$xf['font']] ?? [];
    if ($fills[$xf['fill']] ?? null) $rules[] = 'background:' . $fills[$xf['fill']];
    $b = $borders[$xf['border']] ?? [];
    foreach (['t' => 'top', 'r' => 'right', 'b' => 'bottom', 'l' => 'left'] as $k => $side) if (!empty($b[$k])) $rules[] = "border-$side:" . $b[$k];
    $h = ['center' => 'center', 'centerContinuous' => 'center', 'right' => 'right', 'left' => 'left', 'justify' => 'justify', 'distributed' => 'justify'][$xf['h']] ?? '';
    if ($h) $rules[] = 'text-align:' . $h;
    // vertical alignment of the content box inside the cell (views/partials/pds-form212.php)
    $rules[] = '--va:' . (['top' => 'flex-start', 'center' => 'center', 'justify' => 'center', 'distributed' => 'center'][$xf['v']] ?? 'flex-end');
    if ($xf['wrap']) $rules[] = 'white-space:normal;--ov:hidden'; // Excel cuts wrapped text off at the cell's edge
    if ($xf['indent']) $rules[] = 'padding-left:' . ($xf['indent'] * 9) . 'px';
    $css .= '.f212 .x' . $s . '{' . implode(';', $rules) . "}\n";
    // the right / bottom edge of a merged cell, from another cell's style
    $edge = [];
    foreach (['r' => 'right', 'b' => 'bottom'] as $k => $side) if (!empty($b[$k])) $edge[$k] = "border-$side:" . $b[$k];
    if (isset($edge['r'])) $css .= '.f212 .er' . $s . '{' . $edge['r'] . "}\n";
    if (isset($edge['b'])) $css .= '.f212 .eb' . $s . '{' . $edge['b'] . "}\n";
}
file_put_contents($outCss, $css);
echo "sheets: ", implode(', ', array_map(function ($k, $p) { return "$k {$p['width']}x" . round($p['height']) . ' (' . count($p['controls']) . ' boxes)'; }, array_keys($out), $out)), "\n";
echo "styles: ", count($usedStyles), "\n";
