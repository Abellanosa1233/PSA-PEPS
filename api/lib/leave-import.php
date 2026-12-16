<?php
declare(strict_types=1);

/* Import of the office's leave monitoring workbook (MONITORING OF LEAVE (REGULAR AND COTERM).xlsx), in two steps:
   leave.import.preview reads the uploaded file and keeps what it found in the session, matched to employees by name;
   Settings › Admin tools shows it, HR fixes any match, and leave.import.apply writes it:
   - "SUMMARY OF MONITIZE LEAVE": each person's vacation and sick leave earned, as their credits as of the workbook's
     date (leave_credits; api/lib/leave-credits.php);
   - "SUMMARY OF COMPENSATORY TIME-OF": each COC batch with its validity (coc_batches);
   - every "... Log" sheet: each leave taken, as an approved request. One already on record (same person, type and
     dates) is left alone, so importing the same workbook again adds nothing twice.
   The other summary sheets are worked out from the logs and the yearly allowances, so they aren't read. */

/* The sheets of an .xlsx file: [sheet name => [row number => [column number => value]]]. Values are text or numbers
   as stored (dates are Excel day numbers). Reads the zip itself, so no PHP zip extension is needed. */
function xlsx_sheets(string $path): array
{
    $files = zip_entries($path);
    $xml = function (string $name) use ($files) {
        if (!isset($files[$name])) return null;
        $doc = @simplexml_load_string($files[$name], 'SimpleXMLElement', LIBXML_NONET);
        return $doc === false ? null : $doc;
    };
    $workbook = $xml('xl/workbook.xml');
    $rels = $xml('xl/_rels/workbook.xml.rels');
    if (!$workbook || !$rels) fail('That file isn’t an Excel workbook (.xlsx). Save it as .xlsx and upload it again.', 422, 'workbook');
    $strings = [];
    if ($shared = $xml('xl/sharedStrings.xml')) {
        foreach ($shared->si as $si) {
            $text = isset($si->t) ? (string) $si->t : '';
            foreach ($si->r as $run) $text .= (string) $run->t;
            $strings[] = $text;
        }
    }
    $targets = [];
    foreach ($rels->Relationship as $r) $targets[(string) $r['Id']] = (string) $r['Target'];
    $column = function (string $ref): int {
        preg_match('/^[A-Z]+/', $ref, $m);
        $n = 0;
        foreach (str_split($m[0] ?? 'A') as $ch) $n = $n * 26 + ord($ch) - 64;
        return $n;
    };
    $sheets = [];
    foreach ($workbook->sheets->sheet as $sheet) {
        $target = $targets[(string) $sheet->attributes('r', true)->id] ?? '';
        $doc = $xml(strpos($target, '/') === 0 ? ltrim($target, '/') : 'xl/' . $target);
        if (!$doc || !isset($doc->sheetData)) continue;
        $rows = [];
        foreach ($doc->sheetData->row as $row) {
            foreach ($row->c as $c) {
                $type = (string) $c['t'];
                $value = $type === 'inlineStr' ? (string) $c->is->t : (isset($c->v) ? (string) $c->v : '');
                if ($type === 's') $value = $strings[(int) $value] ?? '';
                $value = trim(preg_replace('/\s+/u', ' ', $value));
                if ($value !== '') $rows[(int) $row['r']][$column((string) $c['r'])] = $value;
            }
        }
        $sheets[trim((string) $sheet['name'])] = $rows;
    }
    return $sheets;
}

/* The files in a zip archive: [name => contents], read from its central directory (stored or deflated entries). */
function zip_entries(string $path): array
{
    $data = (string) @file_get_contents($path);
    $end = strrpos($data, "PK\x05\x06");
    if ($end === false || strlen($data) < $end + 22) fail('That file isn’t an Excel workbook (.xlsx). Save it as .xlsx and upload it again.', 422, 'workbook');
    $eocd = unpack('vdisk/vstartDisk/ventries/vtotal/Vsize/Voffset', substr($data, $end + 4, 16));
    $files = [];
    $at = $eocd['offset'];
    for ($i = 0; $i < $eocd['total']; $i++) {
        if (substr($data, $at, 4) !== "PK\x01\x02") break;
        $h = unpack('vmade/vneed/vflags/vmethod/vtime/vdate/Vcrc/Vcompressed/Vsize/vnameLength/vextraLength/vcommentLength/vdisk/vinternal/Vexternal/Vlocal', substr($data, $at + 4, 42));
        $name = substr($data, $at + 46, $h['nameLength']);
        $at += 46 + $h['nameLength'] + $h['extraLength'] + $h['commentLength'];
        if (substr($name, -1) === '/' || $h['size'] > 50 * 1024 * 1024) continue;
        $local = unpack('vnameLength/vextraLength', substr($data, $h['local'] + 26, 4));
        $raw = substr($data, $h['local'] + 30 + $local['nameLength'] + $local['extraLength'], $h['compressed']);
        $content = $h['method'] === 0 ? $raw : ($h['method'] === 8 ? @gzinflate($raw) : false);
        if ($content !== false) $files[$name] = $content;
    }
    return $files;
}

/* An Excel day number (46073) or a written date as Y-m-d; null if it isn't one. */
function leave_import_date(string $value): ?string
{
    if (is_numeric($value) && (float) $value > 20000 && (float) $value < 80000) {
        return (new DateTimeImmutable('1899-12-30'))->modify('+' . (int) $value . ' days')->format('Y-m-d');
    }
    $time = strtotime($value);
    return $time === false ? null : date('Y-m-d', $time);
}

/* The leave type a workbook name stands for ("Mandatory/Forced Leave", "Study Leave "), or null. */
function leave_import_type(string $name): ?string
{
    $key = strtolower(trim($name));
    foreach (LEAVE_TYPES as $type) if (strtolower($type) === $key) return $type;
    return null;
}

/* What the workbook holds: ['asOf' => Y-m-d or null, 'people' => [name => ['position', 'vl', 'sl', 'batches', 'leaves']],
   'notes' => [...]] (things it couldn't read). */
function leave_workbook_parse(array $sheets): array
{
    $people = [];
    $notes = [];
    $person = function (string $name, string $position = '') use (&$people): string {
        $name = trim($name);
        if (!isset($people[$name])) $people[$name] = ['position' => $position, 'vl' => null, 'sl' => null, 'batches' => [], 'leaves' => []];
        if ($people[$name]['position'] === '' && $position !== '') $people[$name]['position'] = $position;
        return $name;
    };
    // The header row of a list ("LIST OF EMPLOYEES" in the first column) and the rows of names under it.
    $listHeader = function (array $rows): ?int {
        foreach ($rows as $r => $cells) if (strtoupper($cells[1] ?? '') === 'LIST OF EMPLOYEES') return $r;
        return null;
    };

    // "AS OF OCTOBER 31, 2026" (or "AS OF OCTOBER 2026": that month's end), from the first rows of any sheet.
    $asOf = null;
    foreach ($sheets as $rows) {
        foreach (array_slice($rows, 0, 3, true) as $cells) {
            foreach ($cells as $text) {
                if (!preg_match('/AS OF\s+([A-Z]+)\s+(\d{1,2})?\s*,?\s*(\d{4})/i', $text, $m)) continue;
                $time = strtotime($m[1] . ' ' . ($m[2] !== '' ? $m[2] : '1') . ' ' . $m[3]);
                if ($time === false) continue;
                $date = $m[2] !== '' ? date('Y-m-d', $time) : date('Y-m-t', $time);
                if ($asOf === null || $m[2] !== '') $asOf = $date;
            }
        }
    }

    foreach ($sheets as $sheetName => $rows) {
        $upper = strtoupper($sheetName);
        $head = $listHeader($rows);
        if ($head === null) continue;
        if (strpos($upper, 'MONITIZE') !== false && strpos($upper, 'NON') === false) {
            // Vacation and sick leave: the "Earned Leave" column under each.
            $cols = [];
            foreach ($rows[$head] as $col => $text) {
                if (stripos($text, 'Vacation') === 0) $cols['vl'] = $col;
                if (stripos($text, 'Sick') === 0) $cols['sl'] = $col;
            }
            if (count($cols) < 2) { $notes[] = 'The vacation and sick leave columns weren’t found on “' . $sheetName . '”.'; continue; }
            foreach ($rows as $r => $cells) {
                if ($r <= $head + 1 || ($cells[1] ?? '') === '') continue;
                $name = $person($cells[1], $cells[2] ?? '');
                foreach ($cols as $key => $col) if (is_numeric($cells[$col] ?? '')) $people[$name][$key] = round((float) $cells[$col], 3);
            }
        } elseif (strpos($upper, 'COMPENSATORY TIME') !== false && strpos($upper, 'LOG') === false) {
            // COC: one group of columns per batch ("Compensatory Time Off (CTO) - APRIL"): earned, used, remaining, validity, remarks.
            $groups = [];
            foreach ($rows[$head] as $col => $text) if (stripos($text, 'Compensatory Time Off') === 0) $groups[] = $col;
            foreach ($rows as $r => $cells) {
                if ($r <= $head + 1 || ($cells[1] ?? '') === '') continue;
                $name = $person($cells[1], $cells[2] ?? '');
                foreach ($groups as $col) {
                    $hours = $cells[$col] ?? '';
                    if (!is_numeric($hours) || (float) $hours <= 0) continue;
                    $parts = preg_split('/\s+[-–]\s+/u', (string) ($cells[$col + 3] ?? ''));
                    $from = count($parts) === 2 ? leave_import_date($parts[0]) : null;
                    $until = count($parts) === 2 ? leave_import_date($parts[1]) : null;
                    if (!$from || !$until) { $notes[] = $name . ': a COC batch of ' . leave_credit_number($hours) . ' hours has no readable validity (“' . ($cells[$col + 3] ?? '') . '”), so it was left out.'; continue; }
                    $people[$name]['batches'][] = ['hours' => round((float) $hours, 2), 'from' => $from, 'until' => $until, 'label' => trim((string) ($rows[$head][$col] ?? ''))];
                }
            }
        } elseif (substr($upper, -3) === 'LOG') {
            // Leave taken: name, position, from, to, days used, type of leave.
            foreach ($rows as $r => $cells) {
                if ($r <= $head || ($cells[1] ?? '') === '') continue;
                $from = leave_import_date($cells[3] ?? '');
                $to = leave_import_date($cells[4] ?? '') ?? $from;
                $days = $cells[5] ?? '';
                $type = leave_import_type($cells[6] ?? '');
                if (!$from || !is_numeric($days) || (float) $days <= 0 || !$type) {
                    $notes[] = '“' . $sheetName . '” row ' . $r . ' (' . $cells[1] . ') couldn’t be read, so it was left out.';
                    continue;
                }
                $name = $person($cells[1], $cells[2] ?? '');
                $people[$name]['leaves'][] = ['type' => $type, 'start' => $from, 'end' => max($from, (string) $to), 'days' => round((float) $days, 1)];
            }
        }
    }
    ksort($people, SORT_NATURAL | SORT_FLAG_CASE);
    return ['asOf' => $asOf, 'people' => $people, 'notes' => $notes];
}

/* Lower case, no accents or punctuation: "Asiñero" → "asinero". */
function leave_import_key(string $text): string
{
    $text = strtr(mb_strtolower($text, 'UTF-8'), ['ñ' => 'n', 'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u']);
    return trim(preg_replace('/[^a-z0-9]+/', ' ', $text));
}

/* The employee a workbook name ("Dublin, May T." or "Estrella Jose Edgar D.") is, by surname and first name; null when
   none or more than one fits. */
function leave_import_match(string $name, array $employees): ?int
{
    $comma = strpos($name, ',');
    if ($comma !== false) {
        $surname = leave_import_key(substr($name, 0, $comma));
        $given = leave_import_key(substr($name, $comma + 1));
    } else { // no comma: the first word is the surname
        $words = explode(' ', leave_import_key($name));
        $surname = $words[0];
        $given = implode(' ', array_slice($words, 1));
    }
    $first = explode(' ', $given)[0] ?? '';
    $found = [];
    foreach ($employees as $e) {
        if (leave_import_key($e['last_name']) !== $surname) continue;
        $firstName = leave_import_key($e['first_name']);
        if ($first !== '' && strpos($firstName . ' ', $first . ' ') !== 0 && strpos($given . ' ', $firstName . ' ') !== 0) continue;
        $found[] = (int) $e['id'];
    }
    return count($found) === 1 ? $found[0] : null;
}

/* Step 1: read the uploaded workbook and keep what it holds, matched to employees, for HR to check in Settings. */
function act_leave_import_preview(array $file): array
{
    $code = $file['error'] ?? UPLOAD_ERR_NO_FILE;
    if ($code !== UPLOAD_ERR_OK) fail($code === UPLOAD_ERR_INI_SIZE ? 'The file exceeds the server upload limit.' : 'Choose the leave monitoring workbook (.xlsx).', 422, 'workbook');
    if (($file['size'] ?? 0) > 15 * 1024 * 1024) fail('Choose a workbook smaller than 15 MB.', 422, 'workbook');
    if (!is_uploaded_file($file['tmp_name'] ?? '')) fail('The uploaded file could not be verified.', 422, 'workbook');
    $parsed = leave_workbook_parse(xlsx_sheets($file['tmp_name']));
    $parsed['people'] = array_filter($parsed['people'], function ($p) { return $p['vl'] !== null || $p['sl'] !== null || $p['batches'] || $p['leaves']; });
    if (!$parsed['people']) fail('No leave records were found. Upload the leave monitoring workbook with its summary and log sheets.', 422, 'workbook');
    $employees = q('SELECT id, first_name, last_name FROM employees')->fetchAll();
    $rows = [];
    foreach ($parsed['people'] as $name => $p) $rows[] = ['name' => $name, 'empId' => leave_import_match($name, $employees)] + $p;
    $_SESSION['leave_import'] = ['file' => mb_substr((string) ($file['name'] ?? 'workbook.xlsx'), 0, 120), 'hash' => sha1_file($file['tmp_name']), 'asOf' => $parsed['asOf'], 'rows' => $rows, 'notes' => $parsed['notes']];
    return ['people' => count($rows), 'matched' => count(array_filter(array_column($rows, 'empId')))];
}

function act_leave_import_cancel(): array
{
    unset($_SESSION['leave_import']);
    return [];
}

/* Step 2: write it, for the people HR matched (map[i] => employee id, 0 to skip). */
/* Workbook rows whose employee already has credits saved as of a later date than $asOf: [['name', 'asOf'], ...]. $map
   is [row => employee id]; rows without vacation or sick figures don't touch credits and are left out. */
function leave_import_newer_credits(array $rows, array $map, string $asOf): array
{
    $saved = leave_credit_records();
    $newer = [];
    foreach ($rows as $i => $row) {
        $empId = (int) ($map[$i] ?? 0);
        if (!$empId || ($row['vl'] === null && $row['sl'] === null)) continue;
        if (isset($saved[$empId]) && $saved[$empId]['asOf'] > $asOf) $newer[$i] = ['name' => $row['name'], 'asOf' => $saved[$empId]['asOf']];
    }
    return $newer;
}

function act_leave_import_apply(array $in, array $user = []): array
{
    $import = $_SESSION['leave_import'] ?? null;
    if (!$import) fail('Upload the workbook again: the preview has expired.', 409);
    ensure_leave_credits();
    ensure_leave_extras();
    $asOf = date_in($in, 'asOf', true, 'Balances as of');
    $map = is_array($in['map'] ?? null) ? $in['map'] : [];
    $valid = array_flip(array_map('intval', q('SELECT id FROM employees')->fetchAll(PDO::FETCH_COLUMN)));
    $seen = [];
    foreach ($import['rows'] as $i => $row) {
        $empId = (int) ($map[$i] ?? 0);
        if ($empId === 0) continue;
        if (!isset($valid[$empId])) fail('One of the employees chosen is no longer on record. Upload the workbook again.', 422);
        if (isset($seen[$empId])) fail('Two workbook names are matched to the same employee (' . $row['name'] . ' and ' . $seen[$empId] . '). Choose another, or Skip one.', 422);
        $seen[$empId] = $row['name'];
    }
    // An older version of the workbook (or one older than credits already saved, which it would put back to older
    // balances): only on purpose.
    $check = leave_import_check($import, $map, $asOf);
    $newer = $check['newer'];
    if ($check['older'] && !$newer && ($in['replaceNewer'] ?? '') !== '1') {
        fail('This workbook is ' . leave_workbook_version_label($asOf) . ', older than ' . leave_workbook_version_label($check['older']['asOf'])
            . ' the system has. Export the latest workbook and make your changes there, or tick “Import this older version anyway”.', 422, 'replaceNewer');
    }
    if ($newer && ($in['replaceNewer'] ?? '') !== '1') {
        $names = array_map(function ($n) { return $n['name'] . ' (' . date('M j, Y', strtotime($n['asOf'])) . ')'; }, $newer);
        fail(count($newer) . ' employee' . (count($newer) === 1 ? ' has' : 's have') . ' credits saved as of a later date than this workbook ('
            . date('M j, Y', strtotime($asOf)) . '): ' . implode(', ', array_slice($names, 0, 5)) . (count($names) > 5 ? ' and ' . (count($names) - 5) . ' more' : '')
            . '. Importing would replace them with the workbook’s older balances. Use the newer workbook, or tick “Replace their newer credits” to import anyway.', 422, 'replaceNewer');
    }
    $by = (string) ($user['name'] ?? '');
    $now = date('Y-m-d H:i:s');
    $counts = ['credits' => 0, 'leaves' => 0, 'coc' => 0, 'skipped' => 0];
    db()->beginTransaction();
    foreach ($import['rows'] as $i => $row) {
        $empId = (int) ($map[$i] ?? 0);
        if ($empId === 0) continue;
        if ($row['vl'] !== null || $row['sl'] !== null) {
            q('INSERT INTO leave_credits (emp_id, as_of, used_since, vl_earned, sl_earned, updated_at, updated_by) VALUES (?,?,?,?,?,?,?)
               ON DUPLICATE KEY UPDATE as_of = VALUES(as_of), used_since = VALUES(used_since), vl_earned = VALUES(vl_earned), sl_earned = VALUES(sl_earned),
               updated_at = VALUES(updated_at), updated_by = VALUES(updated_by)',
                [$empId, $asOf, substr($asOf, 0, 4) . '-01-01', (float) ($row['vl'] ?? 0), (float) ($row['sl'] ?? 0), $now, $by . ' (workbook import)']);
            $counts['credits']++;
        }
        foreach ($row['batches'] as $b) {
            if (q('SELECT 1 FROM coc_batches WHERE emp_id = ? AND valid_from = ? AND valid_until = ?', [$empId, $b['from'], $b['until']])->fetchColumn()) continue;
            q('INSERT INTO coc_batches (emp_id, hours, valid_from, valid_until, note, created_at, created_by) VALUES (?,?,?,?,?,?,?)',
                [$empId, $b['hours'], $b['from'], $b['until'], mb_substr('From the leave monitoring workbook' . ($b['label'] !== '' ? ' (' . $b['label'] . ')' : ''), 0, 160), $now, $by]);
            $counts['coc']++;
        }
        foreach ($row['leaves'] as $l) {
            $dupe = q("SELECT 1 FROM leave_requests WHERE emp_id = ? AND leave_type = ? AND start_date = ? AND end_date = ? AND status IN ('pending','approved')",
                [$empId, $l['type'], $l['start'], $l['end']])->fetchColumn();
            if ($dupe) { $counts['skipped']++; continue; }
            $when = $l['start'] . ' 08:00:00';
            $dayLength = (float) $l['days'] === 0.5 && $l['start'] === $l['end'] ? 'am' : 'full';
            q("INSERT INTO leave_requests (emp_id, leave_type, start_date, end_date, days, status, reason, created_at, decided_at, day_length, decision_note)
               VALUES (?,?,?,?,?,'approved',?,?,?,?,?)",
                [$empId, $l['type'], $l['start'], $l['end'], $l['days'], 'Recorded from the leave monitoring workbook', $when, $when, $dayLength, 'Imported from the leave monitoring workbook']);
            $id = (int) db()->lastInsertId();
            request_actor_stamp('leave_requests', $id, $user);
            request_actor_stamp('leave_requests', $id, $user, 'decided_by');
            $counts['leaves']++;
        }
    }
    db()->commit();
    leave_credits_forget();
    leave_workbook_note_version($asOf, 'imported', $by, ['hash' => (string) ($import['hash'] ?? ''), 'file' => $import['file'], 'asOf' => $asOf, 'at' => $now, 'by' => $by]);
    unset($_SESSION['leave_import']);
    return $counts;
}

/* ---------- Workbook versions: which file is which, and what it would change ---------- */

/* The workbook versions on record (settings "leaveWorkbookHistory"): 'latest' (the newest "as of" date exported or
   imported: ['asOf', 'how' => exported|imported, 'at', 'by']) and 'imports' (the last files imported, newest first:
   ['hash', 'file', 'asOf', 'at', 'by']). */
function leave_workbook_history(): array
{
    $v = q("SELECT v FROM settings WHERE k = 'leaveWorkbookHistory'")->fetchColumn();
    $h = $v ? json_decode((string) $v, true) : null;
    return (is_array($h) ? $h : []) + ['latest' => null, 'imports' => []];
}

/* Notes a workbook exported or imported as of $asOf (and, for an import, the file's fingerprint). */
function leave_workbook_note_version(string $asOf, string $how, string $by, ?array $import = null): void
{
    $h = leave_workbook_history();
    if (empty($h['latest']['asOf']) || $asOf >= $h['latest']['asOf']) $h['latest'] = ['asOf' => $asOf, 'how' => $how, 'at' => date('Y-m-d H:i:s'), 'by' => $by];
    if ($import) {
        array_unshift($h['imports'], $import);
        $h['imports'] = array_slice($h['imports'], 0, 30);
    }
    set_setting('leaveWorkbookHistory', $h);
}

/* The newest version the system holds: the latest workbook exported or imported, or credits saved by hand as of a later date. */
function leave_workbook_latest(): ?array
{
    $latest = leave_workbook_history()['latest'];
    foreach (leave_credit_records() as $c) {
        if ($latest === null || $c['asOf'] > $latest['asOf']) $latest = ['asOf' => $c['asOf'], 'how' => 'credits', 'at' => $c['updatedAt'], 'by' => (string) $c['updatedBy']];
    }
    return $latest;
}

/* "the November 2026 version (as of Nov 16, 2026)" */
function leave_workbook_version_label(string $asOf): string
{
    $t = strtotime($asOf);
    return 'the ' . date('F Y', $t) . ' version (as of ' . date('M j, Y', $t) . ')';
}

/* Approved and pending leave, in the shape the balance helpers use. */
function leave_import_leaves(): array
{
    return array_map(function ($l) {
        return ['empId' => (int) $l['emp_id'], 'type' => $l['leave_type'], 'start' => $l['start_date'], 'end' => $l['end_date'], 'days' => (float) $l['days'], 'status' => $l['status']];
    }, q("SELECT emp_id, leave_type, start_date, end_date, days, status FROM leave_requests WHERE status IN ('approved','pending')")->fetchAll());
}

/* The vacation or sick leave "earned" a workbook as of $asOf shows for credits saved as $credit: earned up to $asOf,
   less the leave taken from the credits' start to January 1 of $asOf's year (the import deducts the rest). The export
   writes this; an import with the same figure changes nobody's balance. */
function leave_credit_workbook_value(array $credit, int $empId, string $type, string $asOf, array $leaves): float
{
    $yearStart = substr($asOf, 0, 4) . '-01-01';
    $value = leave_credits_earned($credit, $asOf)[LEAVE_EARNED_TYPES[$type]];
    foreach ($leaves as $l) {
        if ($l['empId'] !== $empId || $l['type'] !== $type || $l['status'] !== 'approved') continue;
        if ($l['start'] >= $credit['usedSince'] && $l['start'] < $yearStart) $value -= (float) $l['days'];
        elseif ($l['start'] >= $yearStart && $l['start'] < $credit['usedSince']) $value += (float) $l['days'];
    }
    return round($value, 3);
}

/* What importing the workbook in the session would do, for the rows matched as $map ([row => employee id]) and its
   credits as of $asOf: ['credits' => employees whose balance changes, 'leaves' / 'coc' => records added, 'missing' =>
   leave in the system that the file's year doesn't have, 'newer' => leave_import_newer_credits, 'older' => the
   system's newer version when the file is older, 'sameFile' => an earlier import of this very file]. */
function leave_import_check(array $import, array $map, string $asOf): array
{
    $leaves = leave_import_leaves();
    $credits = leave_credit_records();
    $keys = [];
    foreach ($leaves as $l) $keys[$l['empId'] . '|' . $l['type'] . '|' . $l['start'] . '|' . $l['end']] = true;
    $coc = [];
    foreach (coc_batch_records() as $empId => $batches) foreach ($batches as $b) $coc[$empId . '|' . $b['from'] . '|' . $b['until']] = true;
    $out = ['credits' => 0, 'leaves' => 0, 'coc' => 0, 'missing' => 0, 'newer' => [], 'older' => null, 'sameFile' => null];
    $inFile = [];
    foreach ($import['rows'] as $i => $row) {
        $empId = (int) ($map[$i] ?? 0);
        if (!$empId) continue;
        if ($row['vl'] !== null || $row['sl'] !== null) {
            $saved = $credits[$empId] ?? null;
            $same = $saved !== null && $saved['asOf'] <= $asOf;
            foreach (['Vacation leave' => 'vl', 'Sick leave' => 'sl'] as $type => $key) {
                if ($same && abs((float) ($row[$key] ?? 0) - leave_credit_workbook_value($saved, $empId, $type, $asOf, $leaves)) > 0.001) $same = false;
            }
            if (!$same) $out['credits']++;
        }
        foreach ($row['batches'] as $b) if (!isset($coc[$empId . '|' . $b['from'] . '|' . $b['until']])) $out['coc']++;
        foreach ($row['leaves'] as $l) {
            $key = $empId . '|' . $l['type'] . '|' . $l['start'] . '|' . $l['end'];
            $inFile[$key] = true;
            if (!isset($keys[$key])) $out['leaves']++;
        }
    }
    // Leave the system has, of the file's year and up to its date, for the people in it, of a type the file logs.
    if ($inFile) {
        $people = array_flip(array_map('intval', array_filter($map)));
        $types = [];
        foreach (array_keys($inFile) as $key) $types[explode('|', $key)[1]] = true;
        foreach ($leaves as $l) {
            if ($l['status'] !== 'approved' || !isset($people[$l['empId']]) || !isset($types[$l['type']]) || substr($l['start'], 0, 4) !== substr($asOf, 0, 4) || $l['start'] > $asOf) continue;
            if (!isset($inFile[$l['empId'] . '|' . $l['type'] . '|' . $l['start'] . '|' . $l['end']])) $out['missing']++;
        }
    }
    $out['newer'] = leave_import_newer_credits($import['rows'], $map, $asOf);
    $latest = leave_workbook_latest();
    if ($latest && $latest['asOf'] > $asOf) $out['older'] = $latest;
    foreach (leave_workbook_history()['imports'] as $past) {
        if (!empty($import['hash']) && ($past['hash'] ?? '') === $import['hash']) { $out['sameFile'] = $past; break; }
    }
    return $out;
}
