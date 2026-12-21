<?php
declare(strict_types=1);

/* Biometric import and Daily Time Record (DTR).

   Biometric devices (ZKTeco and similar) export a log of punches: one line per
   fingerprint/face scan with the device user number and the date and time. The
   import accepts the device's attlog .dat/.txt export or a CSV from its software,
   matches the user number to each employee's Biometric ID, and stores every punch.
   The DTR then turns each day's punches into Morning IN/OUT, Afternoon IN/OUT and
   Overtime IN/OUT, like the printed time card. */

const DTR_NOON = '12:00';          // Morning arrivals are before this
// The general shift's lunch break (8:00–12:00, 1:00–5:00). Fixed for now; the attendance rules below assume it.
// Shifts for other employment types will make it a setting.
const OFFICE_LUNCH_START = '12:00';
const OFFICE_LUNCH_END = '13:00';
const DTR_LUNCH_END = '13:30';     // A punch before this, after arrival, is the lunch-out
const DTR_PM_IN_FROM = '11:30';    // Earliest afternoon arrival (lunch-back)
const DTR_PM_IN_UNTIL = '14:00';   // Latest punch treated as afternoon arrival
const DTR_LUNCH_MINUTES = 60;      // Deducted when someone punches only in and out
const DTR_DUPLICATE_MINUTES = 2;   // Repeated scans this close together count once
const ATTENDANCE_AM_LATE = '08:01';
const ATTENDANCE_PM_LATE = '13:01';

/* Device user numbers are often zero-padded ("0007") in one export and not in another. */
function normalize_biometric_id(string $id): string
{
    $id = trim($id);
    if (ctype_digit($id)) return ltrim($id, '0') === '' ? '0' : ltrim($id, '0');
    return strtoupper($id);
}

/* Reads a device export. Returns [[biometricId, 'Y-m-d H:i:s'], ...] and the number of
   lines that held no punch (headers, blank lines, unreadable rows). */
function parse_biometric_log(string $content): array
{
    $content = preg_replace('/^\xEF\xBB\xBF/', '', $content);
    $punches = [];
    $skipped = 0;
    foreach (preg_split('/\r\n|\r|\n/', $content) as $line) {
        if (trim($line) === '') continue;
        $when = null;
        if (preg_match('/(\d{4})[-\/.](\d{1,2})[-\/.](\d{1,2})[ T]+(\d{1,2}):(\d{2})(?::(\d{2}))?\s*([AaPp][Mm])?/', $line, $m, PREG_OFFSET_CAPTURE)) {
            [$y, $mo, $d] = [(int) $m[1][0], (int) $m[2][0], (int) $m[3][0]];
        } elseif (preg_match('/(\d{1,2})\/(\d{1,2})\/(\d{4})\s+(\d{1,2}):(\d{2})(?::(\d{2}))?\s*([AaPp][Mm])?/', $line, $m, PREG_OFFSET_CAPTURE)) {
            [$mo, $d, $y] = [(int) $m[1][0], (int) $m[2][0], (int) $m[3][0]]; // MM/DD/YYYY, as used in the Philippines
        } else {
            $skipped++;
            continue;
        }
        $h = (int) $m[4][0];
        $min = (int) $m[5][0];
        $sec = isset($m[6]) && $m[6][1] >= 0 && $m[6][0] !== '' ? (int) $m[6][0] : 0;
        $ampm = isset($m[7]) && $m[7][1] >= 0 ? strtoupper($m[7][0]) : '';
        if ($ampm === 'PM' && $h < 12) $h += 12;
        if ($ampm === 'AM' && $h === 12) $h = 0;
        if (!checkdate($mo, $d, $y) || $h > 23 || $min > 59 || $sec > 59) { $skipped++; continue; }
        $when = sprintf('%04d-%02d-%02d %02d:%02d:%02d', $y, $mo, $d, $h, $min, $sec);

        // The user number is the first field on the line, before the date.
        $before = trim(substr($line, 0, $m[0][1]));
        $fields = preg_split('/[\t,;]+/', $before);
        $first = trim((string) ($fields[0] ?? ''), " \"'");
        if (strpos($first, ' ') !== false) $first = strtok($first, ' ');
        if ($first === '' || !preg_match('/^[A-Za-z0-9_-]{1,30}$/', $first)) { $skipped++; continue; }
        $punches[] = [normalize_biometric_id($first), $when];
    }
    return [$punches, $skipped];
}

function act_attendance_biometrics(array $file): array
{
    ensure_biometrics();
    $code = $file['error'] ?? UPLOAD_ERR_NO_FILE;
    if ($code !== UPLOAD_ERR_OK) fail($code === UPLOAD_ERR_INI_SIZE ? 'The file exceeds the server upload limit.' : 'Choose the log file exported from the biometric device.', 422, 'biometricLog');
    if (($file['size'] ?? 0) > 10 * 1024 * 1024) fail('Choose a log file smaller than 10 MB. Export a shorter date range from the device.', 422, 'biometricLog');
    $tmp = $file['tmp_name'] ?? '';
    if (!is_uploaded_file($tmp)) fail('The uploaded file could not be verified.', 422, 'biometricLog');
    db()->beginTransaction();
    $result = import_biometric_punches((string) file_get_contents($tmp));
    db()->commit();
    return $result;
}

/* Stores the punches in a device log; the caller manages the transaction. */
function import_biometric_punches(string $content): array
{
    [$punches, $skippedLines] = parse_biometric_log($content);
    if (!$punches) fail('No punches were found. Use the attendance log (.dat or .txt) or CSV exported from the biometric device.', 422, 'biometricLog');

    $byBio = [];
    foreach (q('SELECT id, biometric_id FROM employees WHERE biometric_id IS NOT NULL')->fetchAll() as $e) {
        $byBio[normalize_biometric_id($e['biometric_id'])] = (int) $e['id'];
    }
    $insert = db()->prepare("INSERT IGNORE INTO attendance_punches (emp_id, punched_at, source) VALUES (?, ?, 'biometric')");
    $imported = 0;
    $duplicates = 0;
    $unknown = [];
    $touched = [];
    foreach ($punches as [$bio, $when]) {
        if (!isset($byBio[$bio])) { $unknown[$bio] = ($unknown[$bio] ?? 0) + 1; continue; }
        $insert->execute([$byBio[$bio], $when]);
        if ($insert->rowCount()) {
            $imported++;
            $touched[$byBio[$bio] . '|' . substr($when, 0, 10)] = true;
        } else {
            $duplicates++;
        }
    }
    // Keep the daily attendance summary (first in, last out) in step with the punches.
    foreach (array_keys($touched) as $key) {
        [$empId, $day] = explode('|', $key);
        sync_attendance_from_punches((int) $empId, $day);
    }
    $employees = count(array_unique(array_map(function ($k) { return strtok($k, '|'); }, array_keys($touched))));
    ksort($unknown);
    return ['imported' => $imported, 'duplicates' => $duplicates, 'employees' => $employees,
        'unknown' => array_map('strval', array_keys($unknown)), 'unknownPunches' => array_sum($unknown), 'skippedLines' => $skippedLines];
}

function sync_attendance_from_punches(int $empId, string $day): void
{
    $punches = attendance_day_punches($empId, $day);
    if (!$punches) return;
    if (dtr_edits($empId, $day, $day)) return; // HR edited this day's DTR: its times stand (act_dtr_edit)
    // The device's scans replace website clock-ins for the day (attendance_punch_slots).
    if (attendance_has_device_punch($punches)) $punches = array_values(array_filter($punches, function ($p) { return strpos($p['source'], 'web:') !== 0; }));
    $slots = attendance_punch_slots($punches);
    $in = $punches[0]['t'];
    $out = count($punches) > 1 ? $punches[count($punches) - 1]['t'] : null;
    foreach ($punches as $punch) {
        if (strpos($punch['source'], 'web:') !== 0 && strpos($punch['source'], 'auto:') !== 0) continue;
        $in = $slots['amIn'] ?? $slots['pmIn'];
        $out = $slots['otOut'] ?? $slots['pmOut'];
        break;
    }
    q("INSERT INTO attendance (work_date, emp_id, status, time_in, time_out) VALUES (?, ?, 'office', ?, ?)
       ON DUPLICATE KEY UPDATE status = IF(status = 'away', 'office', status), time_in = VALUES(time_in), time_out = VALUES(time_out)",
        [$day, $empId, $in, $out]);
}

function attendance_day_punches(int $empId, string $day): array
{
    return q('SELECT DATE_FORMAT(punched_at, "%H:%i") AS t, source FROM attendance_punches
              WHERE emp_id = ? AND punched_at >= ? AND punched_at < DATE_ADD(?, INTERVAL 1 DAY)
              ORDER BY punched_at', [$empId, $day, $day])->fetchAll();
}

/* $deviceWins: see attendance_punch_slots (false only for the clock buttons). */
function attendance_day_slots(int $empId, string $day, array $record, bool $deviceWins = true): array
{
    if ($deviceWins && ($edit = dtr_edits($empId, $day, $day)[$day] ?? null)) return dtr_edit_slots($edit); // HR edited the day
    $punches = attendance_day_punches($empId, $day);
    return $punches ? attendance_punch_slots($punches, $deviceWins) : dtr_slots(array_values(array_filter([
        $record['in'] ?? null, $record['out'] ?? null,
    ])));
}

function biometric_import_message(array $r): string
{
    $msg = $r['imported'] . ' punch' . ($r['imported'] === 1 ? '' : 'es') . ' imported for ' . $r['employees'] . ' employee' . ($r['employees'] === 1 ? '' : 's') . '.';
    if ($r['duplicates']) $msg .= ' ' . $r['duplicates'] . ' already imported earlier were skipped.';
    if ($r['unknown']) {
        $shown = array_slice($r['unknown'], 0, 8);
        $msg .= ' ' . $r['unknownPunches'] . ' punch' . ($r['unknownPunches'] === 1 ? '' : 'es') . ' had no matching employee (biometric ID'
            . (count($r['unknown']) === 1 ? ' ' : 's ') . implode(', ', $shown) . (count($r['unknown']) > 8 ? ', …' : '')
            . '). Add these IDs to the employees’ records, then import the same file again.';
    }
    return $msg;
}

/* ---------- DTR ---------- */

/* 'first' = days 1–15, 'second' = 16 to month end, 'month' = whole month. */
function dtr_period(string $month, string $half): array
{
    if (!preg_match('/^\d{4}-\d{2}$/', $month) || !checkdate((int) substr($month, 5, 2), 1, (int) substr($month, 0, 4))) $month = date('Y-m');
    if (!in_array($half, ['first', 'second', 'month'], true)) $half = 'month';
    $start = new DateTimeImmutable($month . '-01');
    $last = (int) $start->format('t');
    [$from, $to] = $half === 'first' ? [1, 15] : ($half === 'second' ? [16, $last] : [1, $last]);
    return [$month, $half, $start->setDate((int) $start->format('Y'), (int) $start->format('n'), $from), $start->setDate((int) $start->format('Y'), (int) $start->format('n'), $to)];
}

function dtr_minutes(?string $hm): ?int
{
    return $hm === null ? null : ((int) substr($hm, 0, 2)) * 60 + (int) substr($hm, 3, 2);
}

/* Assigns one day's punches (sorted "HH:MM") to the six time-card columns. */
function dtr_slots(array $times): array
{
    $slots = ['amIn' => null, 'amOut' => null, 'pmIn' => null, 'pmOut' => null, 'otIn' => null, 'otOut' => null];
    $last = null;
    foreach ($times as $t) {
        if ($last !== null && dtr_minutes($t) - dtr_minutes($last) < DTR_DUPLICATE_MINUTES) continue; // double scan
        $last = $t;
        if ($slots['amIn'] === null && $slots['amOut'] === null && $slots['pmIn'] === null && $t < DTR_NOON) $slots['amIn'] = $t;
        elseif ($slots['amIn'] !== null && $slots['amOut'] === null && $slots['pmIn'] === null && $slots['pmOut'] === null && $t < DTR_LUNCH_END) $slots['amOut'] = $t;
        elseif ($slots['pmIn'] === null && $slots['pmOut'] === null && $t >= DTR_PM_IN_FROM && $t < DTR_PM_IN_UNTIL && ($slots['amOut'] !== null || $slots['amIn'] === null)) $slots['pmIn'] = $t;
        elseif ($slots['pmOut'] === null) $slots['pmOut'] = $t;
        elseif ($slots['otIn'] === null) $slots['otIn'] = $t;
        else $slots['otOut'] = $t;
    }
    return $slots;
}

/* A day's times on the time card. The biometric device wins: a scan happens at the office, while a time
   clocked on the website ("web:" punches) can be entered from anywhere, even before leaving home. So on a day
   the device has any scan for (imported from its log, or one day sent by a connected device), the website
   clock-ins are set aside and the day is the device's scans. Until then the website times stand.
   Times filled in for an official order ("auto:") and corrections HR approves are kept as before.
   $deviceWins false: the times as the employee clocked them, only to know which clock button comes next. */
function attendance_punch_slots(array $punches, bool $deviceWins = true): array
{
    if ($deviceWins && attendance_has_device_punch($punches)) $punches = array_values(array_filter($punches, function ($p) { return strpos($p['source'], 'web:') !== 0; }));
    $slots = dtr_slots(array_column($punches, 't'));
    $explicit = [];
    foreach ($punches as $punch) {
        [$source, $slot] = array_pad(explode(':', $punch['source'], 2), 2, '');
        if (in_array($source, ['web', 'auto'], true) && array_key_exists($slot, $slots)) {
            $explicit[$slot] = $punch['t'];
        }
    }
    foreach ($slots as $slot => $time) {
        if (in_array($time, $explicit, true)) $slots[$slot] = null;
    }
    return array_replace($slots, $explicit);
}

/* Fill scheduled punches as they become due. Real or manually set attendance takes precedence. */
function sync_assignment_attendance(): void
{
    ensure_employee_requests_table();
    ensure_profile_details();
    $now = new DateTimeImmutable();
    $today = $now->format('Y-m-d');
    $since = $now->modify('-120 days')->format('Y-m-d');
    $assignments = q("SELECT r.emp_id, r.start_date, COALESCE(r.end_date, r.start_date) AS end_date,
                            CASE WHEN r.request_type = 'coe' THEN DATE(d.created_at)
                                 ELSE COALESCE(DATE(r.decided_at), DATE(r.created_at)) END AS confirmed_on,
                            e.start_date AS employed_from, e.end_date AS employed_until
                       FROM employee_requests r JOIN employees e ON e.id = r.emp_id
                       LEFT JOIN employee_documents d ON d.id = r.coe_document_id AND d.emp_id = r.emp_id
                      WHERE e.status = 'Active' AND r.start_date <= ? AND COALESCE(r.end_date, r.start_date) >= ?
                        AND ((r.request_type = 'special_order' AND r.status = 'approved' AND r.signed_at IS NOT NULL) -- signed by the CSS
                             OR (r.request_type = 'travel_order' AND r.status = 'approved')
                             OR (r.request_type = 'coe' AND d.id IS NOT NULL))", [$today, $since])->fetchAll();
    if (!$assignments) return;
    ensure_biometrics();
    ensure_attendance_corrections();
    $settings = settings();
    $workStart = $settings['workStart'];
    $workEnd = $settings['workEnd'];
    $schedule = [];
    if ($workStart < '12:00') $schedule += ['amIn' => $workStart, 'amOut' => min('12:00', $workEnd)];
    if ($workEnd > '13:00') $schedule += ['pmIn' => max('13:00', $workStart), 'pmOut' => $workEnd];
    if (!$schedule) return;
    $seen = [];
    foreach ($assignments as $assignment) {
        $id = (int) $assignment['emp_id'];
        $start = new DateTimeImmutable(max($since, $assignment['start_date'], $assignment['confirmed_on'], $assignment['employed_from']));
        $end = min($today, $assignment['end_date'], $assignment['employed_until'] ?? $today);
        for ($date = $start; $date->format('Y-m-d') <= $end; $date = $date->modify('+1 day')) {
            $day = $date->format('Y-m-d');
            if ((int) $date->format('N') >= 6 || isset($seen[$id][$day])) continue;
            $seen[$id][$day] = true;
            $due = $day === $today ? array_filter($schedule, function ($time) use ($now) {
                return $time <= $now->format('H:i');
            }) : $schedule;
            if (!$due) continue;
            $punches = attendance_day_punches($id, $day);
            if (count($punches) >= count($due) || array_filter($punches, function ($punch) {
                return strpos($punch['source'], 'auto:') !== 0;
            })) continue;
            db()->beginTransaction();
            try {
                q('SELECT id FROM employees WHERE id = ? FOR UPDATE', [$id])->fetchColumn();
                $punches = attendance_day_punches($id, $day);
                $manualPunches = array_filter($punches, function ($punch) {
                    return strpos($punch['source'], 'auto:') !== 0;
                });
                $manualRecord = !$punches && q("SELECT 1 FROM attendance WHERE emp_id = ? AND work_date = ?
                    AND (time_in IS NOT NULL OR time_out IS NOT NULL OR status <> 'away')", [$id, $day])->fetchColumn();
                $onLeave = q("SELECT 1 FROM leave_requests WHERE emp_id = ? AND status = 'approved'
                    AND ? BETWEEN start_date AND end_date", [$id, $day])->fetchColumn();
                if (!$manualPunches && !$manualRecord && !$onLeave && !approved_corrections($id, $day, $day)) {
                    $existing = array_column($punches, 't', 'source');
                    foreach ($due as $slot => $time) {
                        if (isset($existing['auto:' . $slot])) continue;
                        q('INSERT INTO attendance_punches (emp_id, punched_at, source) VALUES (?, ?, ?)
                           ON DUPLICATE KEY UPDATE id = id', [$id, $day . ' ' . $time . ':00', 'auto:' . $slot]);
                    }
                    sync_attendance_from_punches($id, $day);
                }
                db()->commit();
            } catch (Throwable $e) {
                db()->rollBack();
                throw $e;
            }
        }
    }
}

/* The part of a day an employee is on approved leave: 'full', 'am', 'pm', or '' when they aren't. */
function attendance_leave_part(int $empId, string $day): string
{
    $parts = q("SELECT day_length FROM leave_requests WHERE emp_id = ? AND status = 'approved' AND ? BETWEEN start_date AND end_date", [$empId, $day])->fetchAll(PDO::FETCH_COLUMN);
    if (!$parts) return '';
    return count(array_unique($parts)) === 1 && in_array($parts[0], ['am', 'pm'], true) ? $parts[0] : 'full';
}

/* The website clock buttons available that day: [action => [from, until, late from, label]]. $leave: the half on approved
   leave (am or pm), whose buttons are left out; with the afternoon off, the morning's clock-out is the last of the day. */
function attendance_clock_windows(array $slots, bool $automatic = false, string $workStart = '08:00', string $workEnd = '17:00', string $leave = ''): array
{
    $windows = [];
    $nextMinute = static function (string $time): string {
        return str_pad(dtr_hm(dtr_minutes($time) + 1), 5, '0', STR_PAD_LEFT);
    };
    $lateAfter = static function (string $time): string {
        return str_pad(dtr_hm(dtr_minutes($time) + 1), 5, '0', STR_PAD_LEFT);
    };
    $amLate = $workStart < '12:00' ? $lateAfter($workStart) : null;
    $pmStart = max('13:00', $workStart);
    $pmLate = $workEnd > '13:00' ? $lateAfter($pmStart) : null;
    if (!$slots['amIn'] && !$slots['pmIn'] && !$slots['pmOut']) {
        $windows['amIn'] = ['00:00', '12:01', $amLate, 'Clock in'];
    }
    if ($slots['amIn'] && !$slots['amOut'] && !$slots['pmIn'] && !$slots['pmOut']) {
        $windows['amUndertime'] = [$nextMinute($slots['amIn']), '12:01', null, 'Clock out for undertime'];
        $windows['amOut'] = ['12:01', '13:00', null, 'Clock out for lunch'];
    }
    if (!$slots['pmIn'] && !$slots['pmOut']) {
        // Back from lunch: they can clock in before 1:00 instead of waiting for it (after 1:00 is still late). It opens
        // once the lunch clock-out can't be taken for a double scan, or at noon for someone who skipped the morning.
        $pmFrom = $pmStart;
        if ($slots['amOut']) $pmFrom = min($pmStart, str_pad(dtr_hm(dtr_minutes($slots['amOut']) + DTR_DUPLICATE_MINUTES), 5, '0', STR_PAD_LEFT));
        elseif (!$slots['amIn'] && $workEnd > DTR_NOON) $pmFrom = min($pmStart, $nextMinute(DTR_NOON));
        $windows['pmIn'] = [$pmFrom, $nextMinute($workEnd), $pmLate, 'Clock in'];
    }
    if (($slots['pmIn'] || ($slots['amIn'] && !$slots['amOut'])) && !$slots['pmOut']) {
        $pmUndertimeFrom = max($pmStart, $nextMinute($slots['pmIn'] ?? $slots['amIn']));
        $windows['pmUndertime'] = [$pmUndertimeFrom, $nextMinute($workEnd), null, 'Clock out for undertime'];
        $windows['pmOut'] = [$nextMinute($workEnd), '24:00', null, 'Clock out'];
    }
    if ($slots['pmOut'] && !$slots['otIn'] && !$slots['otOut']) {
        $windows['otIn'] = [max($nextMinute($workEnd), $nextMinute($slots['pmOut'])), '24:00', null, 'Overtime clock in'];
    }
    if ($slots['otIn'] && !$slots['otOut']) {
        $windows['otOut'] = [$nextMinute($slots['otIn']), '24:00', null, 'Overtime clock out'];
    }
    if ($leave === 'am') $windows = array_diff_key($windows, ['amIn' => true, 'amUndertime' => true, 'amOut' => true]);
    if ($leave === 'pm') {
        $windows = array_diff_key($windows, ['pmIn' => true, 'pmUndertime' => true, 'pmOut' => true, 'otIn' => true, 'otOut' => true]);
        if (isset($windows['amUndertime'])) $windows['amUndertime'][1] = DTR_NOON;
        if (isset($windows['amOut'])) $windows['amOut'] = [max(DTR_NOON, $windows['amUndertime'][0] ?? DTR_NOON), '24:00', null, 'Clock out'];
    }
    return $automatic ? array_intersect_key($windows, ['otIn' => true, 'otOut' => true]) : $windows;
}

function attendance_day_is_automatic(int $id, string $day): bool
{
    return (bool) array_filter(attendance_day_punches($id, $day), function ($punch) {
        return strpos($punch['source'], 'auto:') === 0;
    });
}

/* Worked minutes for one day: [regular, overtime]. */
function dtr_worked(array $s): array
{
    $span = function ($a, $b) { return $a !== null && $b !== null && $b > $a ? dtr_minutes($b) - dtr_minutes($a) : 0; };
    $regular = $span($s['amIn'], $s['amOut']) + $span($s['pmIn'], $s['pmOut']);
    if ($s['amIn'] !== null && $s['amOut'] === null && $s['pmIn'] === null && $s['pmOut'] !== null) {
        // In and out only, no lunch punches: count the whole day less the lunch hour.
        $regular = max(0, $span($s['amIn'], $s['pmOut']) - ($s['pmOut'] > '13:00' && $s['amIn'] < DTR_NOON ? DTR_LUNCH_MINUTES : 0));
    }
    return [$regular, $span($s['otIn'], $s['otOut'])];
}

/* Minutes worked inside office hours: $start–12:00 and 1:00–$end (the lunch hour after noon). Coming early or
   staying late doesn't make up for arriving late, leaving early or a missing half day, so undertime (CS Form 48)
   is the required day less these minutes. */
function dtr_in_schedule(array $s, string $start, string $end): int
{
    $lunchEnd = sprintf('%02d:%02d', intdiv(dtr_minutes(DTR_NOON) + DTR_LUNCH_MINUTES, 60), (dtr_minutes(DTR_NOON) + DTR_LUNCH_MINUTES) % 60);
    $windows = [[$start, DTR_NOON], [$lunchEnd, $end]];
    $within = function ($a, $b) use ($windows) {
        if ($a === null || $b === null || $b <= $a) return 0;
        $m = 0;
        foreach ($windows as [$from, $to]) $m += max(0, dtr_minutes(min($b, $to)) - dtr_minutes(max($a, $from)));
        return $m;
    };
    // In and out only, no lunch punches: the whole span, less the lunch hour (outside both windows anyway).
    if ($s['amIn'] !== null && $s['amOut'] === null && $s['pmIn'] === null && $s['pmOut'] !== null) return $within($s['amIn'], $s['pmOut']);
    return $within($s['amIn'], $s['amOut']) + $within($s['pmIn'], $s['pmOut']);
}

/* Time-outs made while still on duty: [slot => minutes before the half day's end]. Leaving before 12:00 noon in the
   morning, or before the end of office hours in the afternoon. A lunch-out after noon counts only once it turns out
   to be the last time-out after 1:00. Weekends, holidays, no-work days and approved leave ($leave: full, am, pm) are not duty. */
function dtr_early_outs(array $s, string $day, string $start, string $end, string $leave = ''): array
{
    $halfOff = dtr_half_off($day)['part'] ?? '';
    if ($halfOff !== '') $leave = $leave === '' || $leave === $halfOff ? $halfOff : 'full'; // no duty in that half either
    if ($leave === 'full' || (int) date('N', strtotime($day)) >= 6 || dtr_day_off($day) !== null) return [];
    $lunchEnd = '13:00';
    $early = [];
    $noon = min(DTR_NOON, $end);
    $out = $s['amOut'] ?? null;
    if ($out !== null && $leave !== 'am' && $start < DTR_NOON && $out < $noon) $early['amOut'] = dtr_minutes($noon) - dtr_minutes($out);
    if ($leave === 'pm' || $end <= $lunchEnd) return $early;
    if ($out !== null && $out > $lunchEnd && $out < $end && ($s['pmIn'] ?? null) === null && ($s['pmOut'] ?? null) === null) $early['amOut'] = dtr_minutes($end) - dtr_minutes($out);
    $out = $s['pmOut'] ?? null;
    if ($out !== null && $out < $end) $early['pmOut'] = dtr_minutes($end) - max(dtr_minutes($lunchEnd), dtr_minutes($out));
    return $early;
}

/* How much of the day a no-work event takes off: events.no_work => part (act_event_save). */
const NO_WORK_PARTS = [1 => 'full', 2 => 'am', 3 => 'pm'];
const NO_WORK_LABELS = ['full' => 'No work', 'am' => 'No work in the morning', 'pm' => 'No work in the afternoon'];

/* The days HR marked without work on the work calendar: ['Y-m-d' => ['part' => full|am|pm, 'name' => …]]. A morning
   and an afternoon event on the same day make a whole day. $refresh: read again, after an event changed. */
function dtr_no_work_days(bool $refresh = false): array
{
    static $days = null;
    if ($days !== null && !$refresh) return $days;
    $days = [];
    // Only reads: adding the column here could commit an open transaction (ensure_announcements adds it).
    if (!q("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = ? AND table_name = 'events' AND column_name = 'no_work'", [DB_NAME])->fetchColumn()) return $days;
    foreach (q('SELECT event_date, title, no_work FROM events WHERE no_work > 0 ORDER BY (no_work = 1) DESC, start_time, id')->fetchAll() as $e) {
        $part = NO_WORK_PARTS[(int) $e['no_work']] ?? 'full';
        $known = $days[$e['event_date']] ?? null;
        if ($known === null) $days[$e['event_date']] = ['part' => $part, 'name' => $e['title']];
        elseif ($known['part'] !== 'full' && $known['part'] !== $part) $days[$e['event_date']] = ['part' => 'full', 'name' => $known['name'] . ' / ' . $e['title']];
    }
    return $days;
}

/* A whole day nobody has to work, from the work calendar: an event HR marked as a no-work day, or a national holiday.
   ['kind' => 'no_work'|'holiday', 'name' => …], or null on an ordinary day. */
function dtr_day_off(string $day): ?array
{
    static $years = null;
    if ($years === null) $years = require __DIR__ . '/philippine-holidays.php';
    $noWork = dtr_no_work_days()[$day] ?? null;
    if ($noWork !== null && $noWork['part'] === 'full') return ['kind' => 'no_work', 'name' => $noWork['name']];
    $holiday = $years[substr($day, 0, 4)][substr($day, 5)] ?? null;
    return $holiday !== null && $holiday[1] !== 'working' ? ['kind' => 'holiday', 'name' => $holiday[0]] : null;
}

/* A day with work in only one half: ['part' => 'am'|'pm' (the half off), 'name' => …], or null. */
function dtr_half_off(string $day): ?array
{
    $noWork = dtr_no_work_days()[$day] ?? null;
    return $noWork !== null && $noWork['part'] !== 'full' && dtr_day_off($day) === null ? $noWork : null;
}

/* Working days a leave uses: weekdays that aren't holidays or no-work days, a half where only a half is worked. */
function leave_days_count(string $start, string $end, string $dayLength = 'full'): float
{
    $days = 0.0;
    for ($d = new DateTimeImmutable($start), $last = new DateTimeImmutable($end); $d <= $last; $d = $d->modify('+1 day')) {
        $day = $d->format('Y-m-d');
        if ((int) $d->format('N') >= 6 || dtr_day_off($day) !== null) continue;
        $half = dtr_half_off($day);
        if ($dayLength !== 'full') $days += $half !== null && $half['part'] === $dayLength ? 0 : 0.5;
        else $days += $half !== null ? 0.5 : 1;
    }
    return $days;
}

/* Counts again the days of the leave requests covering a date, after a no-work day was added, changed or removed. */
function leave_days_recount(string $date): void
{
    foreach (q("SELECT id, start_date, end_date, day_length, days FROM leave_requests WHERE status IN ('pending', 'approved') AND start_date <= ? AND end_date >= ?", [$date, $date])->fetchAll() as $l) {
        $days = leave_days_count($l['start_date'], $l['end_date'], $l['day_length'] ?: 'full');
        if ((float) $l['days'] !== $days) q('UPDATE leave_requests SET days = ? WHERE id = ?', [$days, $l['id']]);
    }
}

/* "No work: Christmas party" / "Holiday: Rizal Day" */
function dtr_day_off_text(string $kind, string $name): string
{
    return ($kind === 'no_work' ? 'No work: ' : 'Holiday: ') . $name;
}

/* "1h 06m before 5:00 PM": how early a time-out was. */
function dtr_early_text(string $out, int $minutes): string
{
    $until = date('g:i A', strtotime('2000-01-01 ' . max($out, $out < DTR_NOON ? $out : '13:00')) + $minutes * 60);
    return ($minutes >= 60 ? intdiv($minutes, 60) . 'h ' . sprintf('%02dm', $minutes % 60) : $minutes . ' min') . ' before ' . $until;
}

function dtr_hm(int $minutes): string
{
    return $minutes > 0 ? intdiv($minutes, 60) . ':' . str_pad((string) ($minutes % 60), 2, '0', STR_PAD_LEFT) : '';
}

function dtr_clock(?string $hm): string
{
    if ($hm === null) return '';
    $h = (int) substr($hm, 0, 2);
    return (($h % 12) ?: 12) . ':' . substr($hm, 3, 2); // 12-hour, as written on time cards
}

/* 24-hour time without the leading zero (7:05, 19:28), as written on CS Form 48. */
function dtr_clock24(?string $hm): string
{
    return $hm === null ? '' : ((int) substr($hm, 0, 2)) . ':' . substr($hm, 3, 2);
}

/* Late: arriving after 8:00 AM (morning) or after 1:00 PM (afternoon). Never on a day off, or for a half with no work or on
   leave. $row is a DTR row (dtr_card) when there is one. */
function attendance_late(string $slot, ?string $time, ?array $row = null): bool
{
    $from = ['amIn' => ATTENDANCE_AM_LATE, 'pmIn' => ATTENDANCE_PM_LATE][$slot] ?? null;
    if ($from === null || $time === null || $time === '') return false;
    if ($row !== null) {
        if (!empty($row['dayOff'])) return false;
        foreach (['halfOff', 'leaveHalf'] as $key) if (($row[$key]['part'] ?? '') === substr($slot, 0, 2)) return false;
    }
    return substr($time, 0, 5) >= $from;
}

/* Office hours as the morning and afternoon around the lunch break: [['08:00', '12:00'], ['13:00', '17:00']]. */
function office_hours_parts(array $settings): array
{
    $start = $settings['workStart'] ?? '08:00';
    $end = $settings['workEnd'] ?? '17:00';
    $parts = [];
    if ($start < OFFICE_LUNCH_START) $parts[] = [$start, min(OFFICE_LUNCH_START, $end)];
    if ($end > OFFICE_LUNCH_END) $parts[] = [max(OFFICE_LUNCH_END, $start), $end];
    return $parts ?: [[$start, $end]];
}

/* "8:00 AM – 12:00 PM, 1:00 PM – 5:00 PM", or 24-hour "8:00 – 12:00, 13:00 – 17:00" like the biometric log. */
function office_hours_text(array $settings, bool $clock24 = false): string
{
    $format = $clock24 ? 'dtr_clock24' : function (string $hm) { return (new DateTimeImmutable('2000-01-01 ' . $hm))->format('g:i A'); };
    return implode(', ', array_map(function ($part) use ($format) { return $format($part[0]) . ' – ' . $format($part[1]); }, office_hours_parts($settings)));
}

/* Approved Special/Travel Orders covering part of a date range, with the label the DTR shows
   on those days ("SO No. 2026-0297"). A group SO's number is on its first requester's row. */
function dtr_official_orders(int $empId, string $from, string $to): array
{
    ensure_employee_requests_table();
    ensure_special_orders();
    $orders = [];
    foreach (q("SELECT r.request_type, r.start_date, COALESCE(r.end_date, r.start_date) AS end_date,
                       COALESCE(lead.so_number, r.so_number) AS so_number
                  FROM employee_requests r LEFT JOIN employee_requests lead ON lead.id = r.so_group_id
                 WHERE r.emp_id = ? AND r.status = 'approved' AND r.request_type IN ('special_order', 'travel_order')
                   AND (r.request_type <> 'special_order' OR r.signed_at IS NOT NULL) -- an SO counts once signed by the CSS
                   AND r.start_date <= ? AND COALESCE(r.end_date, r.start_date) >= ?
                 ORDER BY r.start_date, r.id", [$empId, $to, $from])->fetchAll() as $r) {
        $number = trim(special_order_plain_text((string) $r['so_number']));
        $isSo = $r['request_type'] === 'special_order';
        $orders[] = ['type' => $r['request_type'], 'start' => $r['start_date'], 'end' => $r['end_date'],
            'label' => $number !== '' ? ($isSo ? 'SO No. ' : 'TO No. ') . $number : ($isSo ? 'SPECIAL ORDER' : 'TRAVEL ORDER')];
    }
    return $orders;
}

/* Every day in the period for one employee: punches placed into columns, plus notes for
   weekends, approved leave and days without any record. Days with no punches fall back to
   the attendance record's clock-in/out so older data still shows. */
function dtr_card(array $employee, DateTimeImmutable $from, DateTimeImmutable $to, string $today): array
{
    ensure_biometrics();
    $id = (int) $employee['id'];
    $byDay = [];
    foreach (q('SELECT DATE(punched_at) AS d, DATE_FORMAT(punched_at, "%H:%i") AS t, source FROM attendance_punches WHERE emp_id = ? AND punched_at >= ? AND punched_at < ? ORDER BY punched_at',
        [$id, $from->format('Y-m-d'), $to->modify('+1 day')->format('Y-m-d')])->fetchAll() as $p) {
        $byDay[$p['d']][] = $p;
    }
    $records = [];
    foreach (q('SELECT work_date, status, TIME_FORMAT(time_in, "%H:%i") AS i, TIME_FORMAT(time_out, "%H:%i") AS o FROM attendance WHERE emp_id = ? AND work_date BETWEEN ? AND ?',
        [$id, $from->format('Y-m-d'), $to->format('Y-m-d')])->fetchAll() as $r) {
        $records[$r['work_date']] = $r;
    }
    $leaves = q("SELECT leave_type, start_date, end_date, day_length FROM leave_requests WHERE emp_id = ? AND status = 'approved' AND start_date <= ? AND end_date >= ?",
        [$id, $to->format('Y-m-d'), $from->format('Y-m-d')])->fetchAll();
    $orders = dtr_official_orders($id, $from->format('Y-m-d'), $to->format('Y-m-d'));

    $corrections = approved_corrections($id, $from->format('Y-m-d'), $to->format('Y-m-d'));
    $edits = dtr_edits($id, $from->format('Y-m-d'), $to->format('Y-m-d')); // HR's edits win over everything
    $settings = settings();
    $requiredMinutes = max(0, dtr_minutes($settings['workEnd'] ?? '17:00') - dtr_minutes($settings['workStart'] ?? '08:00') - DTR_LUNCH_MINUTES);
    $rows = [];
    $totals = ['regular' => 0, 'overtime' => 0, 'absences' => 0, 'daysPresent' => 0, 'undertime' => 0, 'daysOnOrder' => 0, 'daysOnLeave' => 0];
    for ($d = $from; $d <= $to; $d = $d->modify('+1 day')) {
        $day = $d->format('Y-m-d');
        $weekend = (int) $d->format('N') >= 6;
        $punches = $byDay[$day] ?? [];
        $order = null;
        foreach ($orders as $o) if ($o['start'] <= $day && $o['end'] >= $day) $order = $o;
        if ($order !== null) {
            // Out on official business: the punches filled in automatically for the order are not
            // attendance. The DTR shows the order instead; only real punches (if any) still count.
            $punches = array_values(array_filter($punches, function ($p) { return strpos($p['source'], 'auto:') !== 0; }));
        }
        $times = array_column($punches, 't');
        $note = '';
        if (!$times && $order === null && isset($records[$day]) && $records[$day]['i']) {
            $times = array_values(array_filter([$records[$day]['i'], $records[$day]['o']]));
        }
        if (isset($corrections[$day])) {
            // HR approved a correction: its times replace the first in and/or last out for the day.
            $c = $corrections[$day];
            $times = array_values(array_filter([$c['in'] ?? ($times[0] ?? null), $c['out'] ?? ($times ? end($times) : null)]));
            if (count($times) === 2 && $times[0] === $times[1]) $times = [$times[0]];
        }
        $slots = $punches && !isset($corrections[$day]) ? attendance_punch_slots($punches) : dtr_slots($times);
        $recorded = $slots; // before an HR edit
        $edit = $edits[$day] ?? null;
        if ($edit !== null) {
            $slots = dtr_edit_slots($edit);
            $times = array_values(array_filter($slots));
        }
        [$regular, $overtime] = dtr_worked($slots);
        $undertime = 0;
        $kind = '';
        $dayOff = dtr_day_off($day);
        $halfOff = dtr_half_off($day);
        $leavePart = '';
        $leaveHalf = null; // ['part' => am|pm, 'name' => leave type]: the other half is still worked
        foreach ($dayOff === null ? $leaves : [] as $l) {
            if ($l['start_date'] > $day || $l['end_date'] < $day) continue;
            $leavePart = $l['day_length'] ?: 'full';
            if ($leavePart !== 'full') $leaveHalf = ['part' => $leavePart, 'name' => $l['leave_type']];
        }
        // The part of the day without duty: no work, approved leave, or one of each.
        $off = $halfOff['part'] ?? '';
        if ($leavePart !== '') $off = $off === '' || $off === $leavePart ? $leavePart : 'full';
        if (!$times) {
            if ($dayOff === null) foreach ($leaves as $l) if ($l['start_date'] <= $day && $l['end_date'] >= $day) $note = $l['leave_type'];
            if ($note !== '') { $kind = 'leave'; $totals['daysOnLeave']++; }
            if ($note === '' && $order !== null) { $note = $order['label']; $kind = $order['type']; $totals['daysOnOrder']++; }
            if ($note === '' && $dayOff !== null) { $note = $dayOff['name']; $kind = $dayOff['kind']; }
            if ($note === '' && $weekend) $note = $d->format('l');
            if ($note === '' && isset($records[$day]) && $records[$day]['status'] === 'remote') $note = 'Remote work';
            $outside = $day < $employee['startDate'] || ($employee['endDate'] && $day > $employee['endDate']);
            if ($note === '' && !$weekend && $day < $today && !$outside) { $note = 'Absent'; $totals['absences']++; }
        } else {
            $totals['daysPresent']++;
            // Undertime (CS Form 48): time short of the required day within office hours (dtr_in_schedule), once the day
            // has an arrival and a departure.
            $arrived = $slots['amIn'] ?? $slots['pmIn'];
            $left = $slots['otOut'] ?? $slots['pmOut'] ?? $slots['amOut'];
            if (!$weekend && $dayOff === null && $off !== 'full' && $arrived !== null && $left !== null && $left > $arrived) {
                $dutyStart = $settings['workStart'] ?? '08:00';
                $dutyEnd = $settings['workEnd'] ?? '17:00';
                $required = $requiredMinutes;
                // Work in one half only: that half is the required day.
                if ($off === 'am') { $dutyStart = max('13:00', $dutyStart); $required = max(0, dtr_minutes($dutyEnd) - dtr_minutes($dutyStart)); }
                if ($off === 'pm') { $dutyEnd = min(DTR_NOON, $dutyEnd); $required = max(0, dtr_minutes($dutyEnd) - dtr_minutes($dutyStart)); }
                $undertime = max(0, $required - dtr_in_schedule($slots, $dutyStart, $dutyEnd));
            }
        }
        // Out on an official order: leaving the office isn't leaving work.
        $early = $order === null ? dtr_early_outs($slots, $day, $settings['workStart'] ?? '08:00', $settings['workEnd'] ?? '17:00', $leavePart) : [];
        $totals['regular'] += $regular;
        $totals['overtime'] += $overtime;
        $totals['undertime'] += $undertime;
        $rows[] = ['day' => (int) $d->format('j'), 'date' => $day, 'weekend' => $weekend, 'slots' => $slots,
            'total' => dtr_hm($regular + $overtime), 'note' => $note, 'kind' => $kind, 'undertime' => $undertime, 'early' => $early,
            'edited' => $edit, 'recorded' => $recorded, 'dayOff' => $dayOff, 'halfOff' => $halfOff, 'leaveHalf' => $leaveHalf,
            'automatic' => $edit === null && !isset($corrections[$day]) && (bool) array_filter($punches, function ($punch) {
                return strpos($punch['source'], 'auto:') === 0;
            })];
    }
    return ['employee' => $employee, 'from' => $from, 'to' => $to, 'rows' => $rows, 'totals' => $totals];
}

/* One day of one employee's DTR (a dtr_card row), for the attendance calendar and the Excel export: [status, label, times].
   Status: present, late, early, incomplete, absent, leave, order, holiday, nowork, remote, weekend, pending (today, nothing
   recorded yet), future, or outside (not employed that day). */
function attendance_day_status(array $row, array $p, string $today): array
{
    $s = $row['slots'];
    $arrive = $s['amIn'] ?? $s['pmIn'];
    $leave = $s['otOut'] ?? $s['pmOut'] ?? $s['amOut'];
    $times = $arrive !== null ? date('g:i A', strtotime($arrive)) . ($leave !== null && $leave !== $arrive ? ' – ' . date('g:i A', strtotime($leave)) : '') : '';
    $outside = $row['date'] < $p['startDate'] || ($p['endDate'] && $row['date'] > $p['endDate']);
    if ($outside) return ['outside', '', ''];
    if ($arrive !== null || $leave !== null) {
        // Late in the morning (after 8:00) or back late from lunch (after 1:00); attendance_late skips days off and halves with no duty.
        $late = attendance_late('amIn', $s['amIn'], $row) || attendance_late('pmIn', $s['pmIn'], $row);
        if ($row['date'] < $today && ($leave === null || $leave === $arrive)) return ['incomplete', 'No time-out', $times];
        if ($row['early']) return [$late ? 'late' : 'early', $late ? 'Late · left early' : 'Left early', $times]; // timed out during duty hours
        return [$late ? 'late' : 'present', $late ? 'Late' : 'On time', $times];
    }
    if ($row['kind'] === 'leave') return ['leave', $row['note'], ''];
    if ($row['kind'] === 'no_work') return ['nowork', $row['note'], ''];
    if ($row['kind'] === 'holiday') return ['holiday', $row['note'], ''];
    if ($row['kind'] !== '') return ['order', $row['note'], ''];
    if ($row['weekend']) return ['weekend', '', ''];
    if ($row['note'] === 'Remote work') return ['remote', 'Remote work', ''];
    if ($row['date'] > $today) return ['future', '', ''];
    if ($row['date'] === $today) return ['pending', 'No time-in yet', ''];
    return ['absent', 'Absent', ''];
}

/* Where everyone is right now, for HR's Attendance page. ['rows' => [[employee, status, detail]], present first, 'scan' => the last
   scanner time imported today ("HH:MM") or null]. Status, a key of PRESENCE_LABELS:
   present  timed in today, with no time-out since (or marked in office without times)
   out      timed out (also for lunch)
   absent   nothing recorded today; it may still come, as scanner times only appear once the log is imported
   off      nothing recorded on a weekend, holiday or no-work day (or half)
   Times filled in automatically don't show that someone is at the office, and a time still to come today (an HR edit can hold
   one) doesn't count yet. */
const PRESENCE_LABELS = ['present' => ['Present', 'ok'], 'out' => ['Timed out', 'plain'], 'remote' => ['Remote', ''], 'order' => ['On order', ''], 'leave' => ['On leave', 'warn'],
    'away' => ['Away', 'plain'], 'absent' => ['Absent', 'bad'], 'off' => ['No work', 'plain']];

function attendance_presence(array $state): array
{
    ensure_biometrics();
    $today = $state['today'];
    $now = date('H:i');
    $half = $now < '13:00' ? 'am' : 'pm';
    $clock = function (string $t): string { return date('g:i A', strtotime($t)); };
    $orders = attendance_assignments($state, $today);
    $dayOff = dtr_day_off($today);
    $halfOff = dtr_half_off($today);
    $off = $dayOff['name'] ?? (($halfOff['part'] ?? '') === $half ? $halfOff['name'] : ((int) date('N', strtotime($today)) >= 6 ? date('l', strtotime($today)) : ''));
    $leaves = [];
    if (!$dayOff) foreach ($state['leaves'] as $l) {
        if ($l['status'] === 'approved' && $l['start'] <= $today && $l['end'] >= $today) $leaves[$l['empId']] = [$l['dayLength'] ?? 'full', $l['type']];
    }
    $rows = [];
    foreach (attendance_records($state, $today) as [$employee, $record]) {
        if ($employee['status'] !== 'Active') continue;
        $id = (int) $employee['id'];
        [$part, $leaveType] = $leaves[$id] ?? ['', ''];
        if (isset($orders[$id])) { $rows[] = [$employee, 'order', dtr_official_orders($id, $today, $today)[0]['label'] ?? '']; continue; }
        if ($part === 'full') { $rows[] = [$employee, 'leave', $leaveType]; continue; }
        if (in_array($record['status'], ['remote', 'away'], true)) { $rows[] = [$employee, $record['status'], '']; continue; }
        $punches = attendance_day_punches($id, $today);
        $automatic = array_filter($punches, function ($p) { return strpos($p['source'], 'auto:') === 0; });
        if ($punches && count($automatic) === count($punches) && !dtr_edits($id, $today, $today)) { $rows[] = [$employee, 'order', 'Times filled in automatically']; continue; }
        $latest = $at = '';
        foreach (attendance_day_slots($id, $today, $record) as $slot => $time) if ($time !== null && $time <= $now) [$latest, $at] = [$slot, $time];
        if ($latest !== '') $rows[] = substr($latest, -2) === 'In' ? [$employee, 'present', 'In since ' . $clock($at)] : [$employee, 'out', 'Out at ' . $clock($at)];
        elseif ($record['status'] === 'office') $rows[] = [$employee, 'present', 'Marked in office'];
        elseif ($part === $half) $rows[] = [$employee, 'leave', $leaveType . ($half === 'am' ? ' (morning)' : ' (afternoon)')];
        elseif ($off !== '') $rows[] = [$employee, 'off', $off];
        else $rows[] = [$employee, 'absent', 'No time-in yet'];
    }
    $order = array_flip(array_keys(PRESENCE_LABELS));
    usort($rows, function ($a, $b) use ($order) { return $order[$a[1]] <=> $order[$b[1]] ?: strcasecmp(employee_name($a[0]), employee_name($b[0])); });
    $scan = q("SELECT DATE_FORMAT(MAX(punched_at), '%H:%i') FROM attendance_punches WHERE source = 'biometric' AND punched_at >= ? AND punched_at < DATE_ADD(?, INTERVAL 1 DAY)", [$today, $today])->fetchColumn();
    return ['rows' => $rows, 'scan' => $scan ?: null];
}

/* The same list for a day that is over, in the same form plus 'date'. Statuses come from the DTR (attendance_day_status), so they
   add up to the day's counts on the attendance calendar: everyone who recorded a time is present, late or not. */
function attendance_presence_on(array $state, string $date): array
{
    $day = new DateTimeImmutable($date);
    $marked = (array) ($state['attendance']->{$date} ?? []);
    $rows = [];
    foreach ($state['employees'] as $employee) {
        if ($employee['status'] !== 'Active' && !$employee['endDate']) continue; // as on the calendar
        [$status, $label, $times] = attendance_day_status(dtr_card($employee, $day, $day, $state['today'])['rows'][0], $employee, $state['today']);
        if ($status === 'outside') continue;
        if (in_array($status, ['present', 'late', 'early', 'incomplete'], true)) $rows[] = [$employee, 'present', $times . ($status === 'present' ? '' : ' · ' . $label)];
        elseif (in_array($status, ['leave', 'order'], true)) $rows[] = [$employee, $status, $label];
        elseif ($status === 'remote') $rows[] = [$employee, 'remote', ''];
        elseif ($status === 'absent') $rows[] = [$employee, 'absent', ['office' => 'Marked in office, but no times recorded', 'away' => 'Marked away'][$marked[$employee['id']]['status'] ?? ''] ?? 'No times recorded'];
        else $rows[] = [$employee, 'off', $label !== '' ? $label : $day->format('l')];
    }
    $order = array_flip(array_keys(PRESENCE_LABELS));
    usort($rows, function ($a, $b) use ($order) { return $order[$a[1]] <=> $order[$b[1]] ?: strcasecmp(employee_name($a[0]), employee_name($b[0])); });
    return ['rows' => $rows, 'scan' => null, 'date' => $date];
}

/* ---------- Attendance corrections ---------- */

/* An employee asks for a missing or wrong time to be fixed. It goes to HR as an HR request (Contact HR, topic
   Attendance or DTR): HR accepts it like any request, talks it over with the employee there if needed, and
   approves or declines the correction from the request (act_correction_decide). */
/* A correction asks for any of the DTR's four times; the others stay as recorded. */
const CORRECTION_SLOTS = ['amIn' => ['am_in', 'Morning in'], 'amOut' => ['am_out', 'Morning out'], 'pmIn' => ['pm_in', 'Afternoon in'], 'pmOut' => ['pm_out', 'Afternoon out']];

/* The times a correction (its database row) asks for: [slot => 'HH:MM']. An older correction, with only a check-in and
   check-out, gives ['in' => …, 'out' => …]. */
function correction_asked(array $c): array
{
    $asked = [];
    foreach (CORRECTION_SLOTS as $slot => [$column]) if (!empty($c[$column])) $asked[$slot] = substr($c[$column], 0, 5);
    if ($asked) return $asked;
    if (!empty($c['time_in'])) $asked['in'] = substr($c['time_in'], 0, 5);
    if (!empty($c['time_out'])) $asked['out'] = substr($c['time_out'], 0, 5);
    return $asked;
}

/* 'Afternoon in 1:00 PM · Afternoon out 5:00 PM' */
function correction_asked_text(array $asked): string
{
    $labels = ['in' => 'Check-in', 'out' => 'Check-out'] + array_map(function ($s) { return $s[1]; }, CORRECTION_SLOTS);
    $parts = [];
    foreach ($asked as $slot => $hm) $parts[] = ($labels[$slot] ?? $slot) . ' ' . date('g:i A', strtotime('2000-01-01 ' . $hm));
    return implode(' · ', $parts);
}

function act_correction_create(array $in, array $user = [], ?array $file = null): array
{
    ensure_attendance_corrections();
    ensure_hr_requests(); // before the transaction: setup may change tables, which commits
    $emp = employee_exists(int_in($in, 'empId'));
    $day = date_in($in, 'date', true, 'Date');
    if ($day > today()) fail('You can only correct today or an earlier day.', 422, 'date');
    if ($day < $emp['start_date']) fail('That date is before your start date.', 422, 'date');
    $slots = [];
    foreach (CORRECTION_SLOTS as $slot => $x) $slots[$slot] = time_in($in, $slot);
    $set = array_values(array_filter($slots));
    if (!$set) fail('Enter at least one time to correct.', 422, 'amIn');
    for ($i = 1; $i < count($set); $i++) {
        if ($set[$i] <= $set[$i - 1]) fail('Times must go in order: morning in, morning out, afternoon in, afternoon out.', 422, 'amIn');
    }
    $reason = str_in($in, 'reason', 1000, true, 'What happened');
    if (q("SELECT COUNT(*) FROM attendance_corrections WHERE emp_id = ? AND work_date = ? AND status = 'pending'", [$emp['id'], $day])->fetchColumn()) {
        fail('You already have a pending correction for that day. Cancel it first to send a new one.', 422, 'date');
    }
    db()->beginTransaction();
    try {
        q('INSERT INTO attendance_corrections (emp_id, work_date, am_in, am_out, pm_in, pm_out, reason) VALUES (?,?,?,?,?,?,?)',
            [$emp['id'], $day, $slots['amIn'], $slots['amOut'], $slots['pmIn'], $slots['pmOut'], $reason]);
        $id = (int) db()->lastInsertId();
        request_actor_stamp('attendance_corrections', $id, $user);
        $requestId = null;
        if (!empty($user['id']) && !is_admin($user)) {
            $label = (new DateTimeImmutable($day))->format('l, F j, Y');
            q("INSERT INTO hr_requests (user_id, emp_id, topic, subject, status, employee_seen_at) VALUES (?,?,'attendance',?,'open',NOW())",
                [$user['id'], $emp['id'], 'Attendance correction · ' . (new DateTimeImmutable($day))->format('M j, Y')]);
            $requestId = (int) db()->lastInsertId();
            $lines = [];
            foreach (CORRECTION_SLOTS as $slot => [, $name]) if ($slots[$slot] !== null) $lines[] = $name . ': ' . date('g:i A', strtotime($slots[$slot]));
            hr_request_add_message($requestId, $user, false, 'Please correct my attendance on ' . $label . ".\n"
                . implode("\n", $lines) . "\n" . '(The other times stay as recorded.)' . "\n"
                . 'What happened: ' . $reason, $file);
            q('UPDATE attendance_corrections SET hr_request_id = ? WHERE id = ?', [$requestId, $id]);
        }
        db()->commit();
    } catch (Throwable $e) {
        if (db()->inTransaction()) db()->rollBack();
        throw $e;
    }
    return ['id' => $id, 'requestId' => $requestId];
}

/* The employee withdraws a pending correction; its HR request is resolved with a note saying so. */
function act_correction_cancel(array $in, array $user = []): array
{
    ensure_attendance_corrections();
    $c = q("SELECT * FROM attendance_corrections WHERE id = ? AND emp_id = ? AND status = 'pending'", [int_in($in, 'id'), int_in($in, 'empId')])->fetch();
    if (!$c) fail('Only your own pending corrections can be cancelled.', 404);
    q('DELETE FROM attendance_corrections WHERE id = ?', [$c['id']]);
    if ($c['hr_request_id'] && !empty($user['id']) && ($r = hr_request_row((int) $c['hr_request_id'])) && $r['status'] !== 'closed') {
        hr_request_add_message((int) $r['id'], $user, false, 'I cancelled this correction request.', null);
        q("UPDATE hr_requests SET status = 'closed', closed_at = NOW(), closed_by = ?, updated_at = NOW() WHERE id = ?", [$user['id'], $r['id']]);
    }
    return [];
}

/* HR only. Approving writes the corrected times onto that day's attendance record. */
function act_correction_decide(array $in, array $user): array
{
    ensure_attendance_corrections();
    $id = int_in($in, 'id');
    $status = one_of((string) ($in['status'] ?? ''), ['approved', 'rejected'], 'Decision');
    $c = q('SELECT * FROM attendance_corrections WHERE id = ?', [$id])->fetch();
    if (!$c) fail('That correction no longer exists.', 404);
    if ($c['status'] !== 'pending') fail('This correction was already ' . ($c['status'] === 'rejected' ? 'declined' : $c['status']) . '.');
    // Sent as an HR request: decided by the HR member handling it. Nobody has accepted it yet: deciding accepts it.
    $request = $c['hr_request_id'] ? hr_request_row((int) $c['hr_request_id']) : null;
    if ($request) {
        $access = hr_request_access($request, $user);
        if ($access === 'supervise') fail('This correction’s request is being handled by ' . hr_request_handler_name(hr_request_assignee($request)) . '. Take it over from the request first, or ask them to decide it.', 403);
        if ($access === '') fail(hr_request_lock_message($request, $user), 403);
    }
    $note = trim((string) ($in['note'] ?? ''));
    if (mb_strlen($note) > 1000) fail('Keep the note to HR’s reply under 1,000 characters.', 422, 'note');
    $asked = correction_asked($c);
    if ($status === 'approved' && !isset($asked['in']) && !isset($asked['out'])) {
        // Onto the DTR's four times, the way HR edits a DTR (act_dtr_edit): the asked times replace those, the rest stay.
        $emp = employee_exists((int) $c['emp_id']);
        $date = new DateTimeImmutable($c['work_date']);
        $now = dtr_card(['id' => (int) $emp['id'], 'startDate' => $emp['start_date'], 'endDate' => $emp['end_date']], $date, $date, today())['rows'][0]['slots'];
        $times = [];
        foreach (CORRECTION_SLOTS as $slot => $x) $times[$slot] = $asked[$slot] ?? ($now[$slot] ?? null);
        $set = array_values(array_filter($times));
        for ($i = 1; $i < count($set); $i++) {
            if ($set[$i] <= $set[$i - 1]) fail('With this correction the DTR’s times would be out of order (' . correction_asked_text(array_filter($times)) . '). Decline it and ask for the right times.');
        }
        act_dtr_edit(['empId' => $emp['id'], 'date' => $c['work_date'], 'reason' => 'Attendance correction' . ($c['hr_request_id'] ? ' (HR request #' . $c['hr_request_id'] . ')' : '')] + $times, $user, true);
    } elseif ($status === 'approved') {
        $rec = q('SELECT time_in, time_out FROM attendance WHERE work_date = ? AND emp_id = ?', [$c['work_date'], $c['emp_id']])->fetch();
        $newIn = $c['time_in'] ?? ($rec['time_in'] ?? null);
        $newOut = $c['time_out'] ?? ($rec['time_out'] ?? null);
        if ($newIn !== null && $newOut !== null && $newOut <= $newIn) fail('With this correction, check-out would be before check-in. Decline it and ask for both times.');
        q("INSERT INTO attendance (work_date, emp_id, status, time_in, time_out) VALUES (?, ?, 'office', ?, ?)
           ON DUPLICATE KEY UPDATE status = IF(status = 'away', 'office', status), time_in = VALUES(time_in), time_out = VALUES(time_out)",
            [$c['work_date'], $c['emp_id'], $newIn, $newOut]);
    }
    q('UPDATE attendance_corrections SET status = ?, decided_at = NOW(), decided_by = ? WHERE id = ?', [$status, ($user['id'] ?? 0) ?: null, $id]);
    if ($request) {
        if (hr_request_assignee($request) === null) {
            q('UPDATE hr_requests SET assigned_to = ?, assigned_at = NOW() WHERE id = ?', [$user['id'], $request['id']]);
            hr_request_note((int) $request['id'], $user, 'Accepted by ' . hr_request_handler_name((int) $user['id']));
        }
        $day = (new DateTimeImmutable($c['work_date']))->format('l, F j, Y');
        $times = mb_strtolower(correction_asked_text($asked));
        $body = ($status === 'approved'
            ? 'Your attendance correction for ' . $day . ' was approved. Your DTR now shows ' . $times . '.'
            : 'Your attendance correction for ' . $day . ' was declined. Your DTR stays as recorded. You can reply here if you have questions.')
            . ($note !== '' ? "\n\n" . $note : '');
        $messageId = hr_request_add_message((int) $request['id'], $user, true, $body, null);
        // Approved: done. Declined: the employee can still reply.
        if ($status === 'approved') q("UPDATE hr_requests SET status = 'closed', closed_at = NOW(), closed_by = ?, updated_at = NOW() WHERE id = ?", [$user['id'], $request['id']]);
        else q("UPDATE hr_requests SET status = 'answered', closed_at = NULL, closed_by = NULL, updated_at = NOW() WHERE id = ?", [$request['id']]);
        hr_request_email_employee($request, $user, $body, null, $messageId);
    }
    return ['requestId' => $request ? (int) $request['id'] : null];
}

/* Approved corrections in a date range: [day => ['in' => 'HH:MM'|null, 'out' => ...]] (latest wins). */
function approved_corrections(int $empId, string $from, string $to): array
{
    ensure_attendance_corrections();
    $out = [];
    foreach (q("SELECT work_date, TIME_FORMAT(time_in, '%H:%i') AS i, TIME_FORMAT(time_out, '%H:%i') AS o FROM attendance_corrections
                WHERE emp_id = ? AND status = 'approved' AND (time_in IS NOT NULL OR time_out IS NOT NULL) AND work_date BETWEEN ? AND ? ORDER BY decided_at", [$empId, $from, $to])->fetchAll() as $c) {
        $out[$c['work_date']] = ['in' => $c['i'], 'out' => $c['o']];
    }
    return $out;
}

/* Whether a day's punches include a scan from the biometric device. */
function attendance_has_device_punch(array $punches): bool
{
    foreach ($punches as $p) if ($p['source'] === 'biometric') return true;
    return false;
}

/* Where a day's times came from, for HR: 'device' (biometric scans), 'web' (clocked on the website) or
   '' (none, or entered by HR), and the website clock-ins the device's scans replaced ("HH:MM"). */
function attendance_day_source(int $empId, string $day): array
{
    $punches = attendance_day_punches($empId, $day);
    $web = array_column(array_filter($punches, function ($p) { return strpos($p['source'], 'web:') === 0; }), 't');
    if (attendance_has_device_punch($punches)) return ['from' => 'device', 'setAside' => array_values($web)];
    return ['from' => $web ? 'web' : '', 'setAside' => []];
}

/* ---------- HR edits to the DTR ---------- */

/* An authorized HR user sets a day's four DTR times (A.M./P.M. arrival and departure) with a reason. The edit
   wins over everything else for that day: scanner scans, website clock-ins and corrections, which are all
   kept, so removing the edit brings them back. prev_*: the day's attendance summary before the first edit. */
function ensure_dtr_edits(): void
{
    static $checked = false;
    if ($checked) return;
    // Check first: CREATE TABLE would silently commit an open transaction.
    $exists = q("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = ? AND table_name = 'dtr_edits'", [DB_NAME])->fetchColumn();
    if (!$exists) db()->exec("CREATE TABLE dtr_edits (
        emp_id INT NOT NULL, work_date DATE NOT NULL,
        am_in TIME NULL, am_out TIME NULL, pm_in TIME NULL, pm_out TIME NULL,
        reason VARCHAR(255) NOT NULL,
        prev_existed TINYINT(1) NOT NULL DEFAULT 0, prev_status VARCHAR(10) NULL, prev_in TIME NULL, prev_out TIME NULL,
        edited_by INT NULL, edited_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (emp_id, work_date),
        CONSTRAINT fk_dtr_edit_emp FOREIGN KEY (emp_id) REFERENCES employees(id) ON DELETE CASCADE,
        CONSTRAINT fk_dtr_edit_user FOREIGN KEY (edited_by) REFERENCES users(id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    // Made by approving an attendance correction: the employee hears of that decision, not of an HR edit.
    if (!q("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = ? AND table_name = 'dtr_edits' AND column_name = 'from_correction'", [DB_NAME])->fetchColumn()) {
        q('ALTER TABLE dtr_edits ADD COLUMN from_correction TINYINT(1) NOT NULL DEFAULT 0');
        // Edits made so far by approving a correction (82fd408) carry this reason.
        q("UPDATE dtr_edits SET from_correction = 1 WHERE reason LIKE 'Attendance correction%'");
    }
    $checked = true;
}

/* Whether any DTR has been edited yet (the table exists). Reading never creates it, so a read inside a
   transaction can't commit it. */
function dtr_edits_ready(): bool
{
    static $ready = null;
    if ($ready === null || $ready === false) {
        $ready = (bool) q("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = ? AND table_name = 'dtr_edits'", [DB_NAME])->fetchColumn();
    }
    return $ready;
}

/* HR's edits for an employee between two dates: ['Y-m-d' => ['amIn' => 'HH:MM'|null, ..., 'reason', 'by', 'at']]. */
function dtr_edits(int $empId, string $from, string $to): array
{
    if (!dtr_edits_ready()) return [];
    $edits = [];
    foreach (q('SELECT d.work_date, TIME_FORMAT(d.am_in, "%H:%i") AS amIn, TIME_FORMAT(d.am_out, "%H:%i") AS amOut,
                       TIME_FORMAT(d.pm_in, "%H:%i") AS pmIn, TIME_FORMAT(d.pm_out, "%H:%i") AS pmOut, d.reason, d.edited_at,
                       COALESCE(NULLIF(TRIM(CONCAT(e.first_name, " ", e.last_name)), ""), u.display_name) AS editor
                  FROM dtr_edits d LEFT JOIN users u ON u.id = d.edited_by LEFT JOIN employees e ON e.id = u.employee_id
                 WHERE d.emp_id = ? AND d.work_date BETWEEN ? AND ?', [$empId, $from, $to])->fetchAll() as $r) {
        $edits[$r['work_date']] = ['amIn' => $r['amIn'], 'amOut' => $r['amOut'], 'pmIn' => $r['pmIn'], 'pmOut' => $r['pmOut'],
            'reason' => $r['reason'], 'by' => (string) $r['editor'], 'at' => $r['edited_at']];
    }
    return $edits;
}

/* A day's time-card slots from an HR edit: its four times, no overtime. */
function dtr_edit_slots(array $edit): array
{
    return ['amIn' => $edit['amIn'], 'amOut' => $edit['amOut'], 'pmIn' => $edit['pmIn'], 'pmOut' => $edit['pmOut'], 'otIn' => null, 'otOut' => null];
}

/* Every version of an edited day (dtr_edits keeps only the latest): the times before and after, who and why.
   kind: edit | correction (an approved attendance correction) | remove. earlier_lost: carried over from dtr_edits
   when this table was added, so the versions before it aren't known. */
function ensure_dtr_edit_log(): void
{
    static $checked = false;
    if ($checked) return;
    ensure_dtr_edits();
    if (!q("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = ? AND table_name = 'dtr_edit_log'", [DB_NAME])->fetchColumn()) {
        db()->exec("CREATE TABLE IF NOT EXISTS dtr_edit_log (
            id INT AUTO_INCREMENT PRIMARY KEY, emp_id INT NOT NULL, work_date DATE NOT NULL, kind VARCHAR(12) NOT NULL DEFAULT 'edit',
            was_times VARCHAR(120) NOT NULL, now_times VARCHAR(120) NOT NULL, reason VARCHAR(255) NOT NULL DEFAULT '',
            earlier_lost TINYINT(1) NOT NULL DEFAULT 0,
            edited_by INT NULL, edited_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_dtr_log_day (emp_id, work_date), INDEX idx_dtr_log_at (edited_at),
            CONSTRAINT fk_dtr_log_emp FOREIGN KEY (emp_id) REFERENCES employees(id) ON DELETE CASCADE,
            CONSTRAINT fk_dtr_log_user FOREIGN KEY (edited_by) REFERENCES users(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        foreach (q('SELECT * FROM dtr_edits ORDER BY edited_at')->fetchAll() as $e) {
            $hm = function (?string $t): ?string { return $t === null ? null : substr($t, 0, 5); };
            // Before HR's edit: the day's punches, or its attendance summary as it was.
            $punches = attendance_day_punches((int) $e['emp_id'], $e['work_date']);
            $was = $punches ? attendance_punch_slots($punches) : dtr_slots(array_values(array_filter([$hm($e['prev_in']), $hm($e['prev_out'])])));
            $now = ['amIn' => $hm($e['am_in']), 'amOut' => $hm($e['am_out']), 'pmIn' => $hm($e['pm_in']), 'pmOut' => $hm($e['pm_out'])];
            q('INSERT INTO dtr_edit_log (emp_id, work_date, kind, was_times, now_times, reason, earlier_lost, edited_by, edited_at)
               SELECT ?,?,?,?,?,?,1,?,? FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM dtr_edit_log WHERE emp_id = ? AND work_date = ?)',
                [$e['emp_id'], $e['work_date'], $e['from_correction'] ? 'correction' : 'edit', json_encode(array_intersect_key($was, $now)), json_encode($now),
                 $e['reason'], $e['edited_by'], $e['edited_at'], $e['emp_id'], $e['work_date']]);
        }
    }
    $checked = true;
}

function dtr_edit_log_add(int $empId, string $day, string $kind, array $was, array $now, string $reason, array $user): void
{
    q('INSERT INTO dtr_edit_log (emp_id, work_date, kind, was_times, now_times, reason, edited_by) VALUES (?,?,?,?,?,?,?)',
        [$empId, $day, $kind, json_encode($was), json_encode($now), $reason, ($user['id'] ?? 0) ?: null]);
}

/* Days whose times were edited since $since, most recently edited first. Each has all its versions, newest first. */
function dtr_edited_days(string $since = '-60 days'): array
{
    ensure_dtr_edit_log();
    $days = [];
    foreach (q('SELECT l.*, TRIM(CONCAT(p.first_name, " ", p.last_name)) AS employee,
                       COALESCE(NULLIF(TRIM(CONCAT(e.first_name, " ", e.last_name)), ""), u.display_name) AS editor
                  FROM dtr_edit_log l
                  JOIN (SELECT emp_id, work_date, MAX(id) AS latest FROM dtr_edit_log WHERE edited_at >= ? GROUP BY emp_id, work_date) r
                    ON r.emp_id = l.emp_id AND r.work_date = l.work_date
                  JOIN employees p ON p.id = l.emp_id
                  LEFT JOIN users u ON u.id = l.edited_by LEFT JOIN employees e ON e.id = u.employee_id
                 ORDER BY r.latest DESC, l.id DESC', [date('Y-m-d H:i:s', strtotime($since))])->fetchAll() as $r) {
        $key = $r['emp_id'] . ':' . $r['work_date'];
        $days[$key] = $days[$key] ?? ['empId' => (int) $r['emp_id'], 'employee' => $r['employee'], 'date' => $r['work_date'], 'versions' => []];
        $days[$key]['versions'][] = ['kind' => $r['kind'], 'was' => json_decode($r['was_times'], true) ?: [], 'now' => json_decode($r['now_times'], true) ?: [],
            'reason' => $r['reason'], 'by' => (string) $r['editor'], 'at' => $r['edited_at'], 'earlierLost' => (bool) $r['earlier_lost']];
    }
    return array_values($days);
}

function act_dtr_edit(array $in, array $user, bool $fromCorrection = false): array
{
    ensure_dtr_edit_log(); // before the transaction: DDL commits
    $emp = employee_exists(int_in($in, 'empId'));
    $day = date_in($in, 'date', true, 'Date');
    if ($day > today()) fail('You can only edit today or an earlier day.', 422, 'date');
    if ($day < $emp['start_date'] || ($emp['end_date'] && $day > $emp['end_date'])) fail('That day is outside this employee’s employment.', 422, 'date');
    $employee = ['id' => (int) $emp['id'], 'startDate' => $emp['start_date'], 'endDate' => $emp['end_date']];
    $date = new DateTimeImmutable($day);
    $slotsNow = function () use ($employee, $date): array { return array_intersect_key(dtr_card($employee, $date, $date, today())['rows'][0]['slots'], array_flip(['amIn', 'amOut', 'pmIn', 'pmOut'])); };

    db()->beginTransaction();
    try {
        q('SELECT id FROM employees WHERE id = ? FOR UPDATE', [$emp['id']]);
        $existing = q('SELECT * FROM dtr_edits WHERE emp_id = ? AND work_date = ?', [$emp['id'], $day])->fetch();
        $was = $slotsNow();

        if (!empty($in['remove'])) {
            if (!$existing) fail('This day has no HR edit to remove.', 422);
            q('DELETE FROM dtr_edits WHERE emp_id = ? AND work_date = ?', [$emp['id'], $day]);
            // The day's summary goes back to what it was: from the punches, or as it was before the first edit.
            if (attendance_day_punches((int) $emp['id'], $day)) {
                sync_attendance_from_punches((int) $emp['id'], $day);
            } elseif ($existing['prev_existed']) {
                q('UPDATE attendance SET status = ?, time_in = ?, time_out = ? WHERE emp_id = ? AND work_date = ?',
                    [$existing['prev_status'], $existing['prev_in'], $existing['prev_out'], $emp['id'], $day]);
            } else {
                q('DELETE FROM attendance WHERE emp_id = ? AND work_date = ?', [$emp['id'], $day]);
            }
            $now = $slotsNow();
            dtr_edit_log_add((int) $emp['id'], $day, 'remove', $was, $now, '', $user);
            db()->commit();
            return ['empId' => (int) $emp['id'], 'date' => $day, 'removed' => true, 'was' => $was, 'now' => $now];
        }

        $times = [];
        foreach (['amIn', 'amOut', 'pmIn', 'pmOut'] as $slot) $times[$slot] = time_in($in, $slot);
        $set = array_values(array_filter($times));
        for ($i = 1; $i < count($set); $i++) {
            if ($set[$i] <= $set[$i - 1]) fail('Times must go in order: A.M. arrival, A.M. departure, P.M. arrival, P.M. departure.', 422, 'amIn');
        }
        $reason = str_in($in, 'reason', 255, true, 'Reason');
        if (!$existing) {
            $prev = q('SELECT status, time_in, time_out FROM attendance WHERE emp_id = ? AND work_date = ?', [$emp['id'], $day])->fetch();
            q('INSERT INTO dtr_edits (emp_id, work_date, am_in, am_out, pm_in, pm_out, reason, prev_existed, prev_status, prev_in, prev_out, edited_by, from_correction)
               VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)',
                [$emp['id'], $day, $times['amIn'], $times['amOut'], $times['pmIn'], $times['pmOut'], $reason,
                 $prev ? 1 : 0, $prev['status'] ?? null, $prev['time_in'] ?? null, $prev['time_out'] ?? null, ($user['id'] ?? 0) ?: null, $fromCorrection ? 1 : 0]);
        } else {
            q('UPDATE dtr_edits SET am_in = ?, am_out = ?, pm_in = ?, pm_out = ?, reason = ?, edited_by = ?, edited_at = NOW(), from_correction = ? WHERE emp_id = ? AND work_date = ?',
                [$times['amIn'], $times['amOut'], $times['pmIn'], $times['pmOut'], $reason, ($user['id'] ?? 0) ?: null, $fromCorrection ? 1 : 0, $emp['id'], $day]);
        }
        // The day's summary (Attendance list, Today's attendance): first arrival and last departure.
        if ($set) {
            q("INSERT INTO attendance (work_date, emp_id, status, time_in, time_out) VALUES (?, ?, 'office', ?, ?)
               ON DUPLICATE KEY UPDATE status = IF(status = 'away', 'office', status), time_in = VALUES(time_in), time_out = VALUES(time_out)",
                [$day, $emp['id'], $set[0], count($set) > 1 ? end($set) : null]);
        } else {
            q('UPDATE attendance SET time_in = NULL, time_out = NULL WHERE emp_id = ? AND work_date = ?', [$emp['id'], $day]);
        }
        // Saved again without changing anything: not a new version.
        if (!$existing || $was !== $times || $existing['reason'] !== $reason) {
            dtr_edit_log_add((int) $emp['id'], $day, $fromCorrection ? 'correction' : 'edit', $was, $times, $reason, $user);
        }
        db()->commit();
    } catch (Throwable $e) {
        if (db()->inTransaction()) db()->rollBack();
        throw $e;
    }
    return ['empId' => (int) $emp['id'], 'date' => $day, 'removed' => false, 'was' => $was, 'now' => $times];
}

/* "A.M. arrival 06:30 → 08:12, P.M. departure — → 17:04": what an edit changed, for the system log. */
function dtr_edit_changes(array $was, array $now): string
{
    $names = ['amIn' => 'A.M. arrival', 'amOut' => 'A.M. departure', 'pmIn' => 'P.M. arrival', 'pmOut' => 'P.M. departure'];
    $parts = [];
    foreach ($names as $slot => $name) {
        $a = $was[$slot] ?? null;
        $b = $now[$slot] ?? null;
        if ($a !== $b) $parts[] = $name . ' ' . ($a ?? '—') . ' → ' . ($b ?? '—');
    }
    return $parts ? implode(', ', $parts) : 'no time changed';
}
