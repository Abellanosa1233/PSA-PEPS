<?php
declare(strict_types=1);

/* Leave credits, as the office's leave monitoring workbook keeps them.

   - Vacation and sick leave are earned credits that carry over: an opening balance as of a date (from the workbook,
     or typed in by HR), plus 1.25 days each at every month end after it, less the approved leave taken since the start
     of that year (the workbook's "Earned / Used / Balance"). Mandatory/forced leave keeps its own 5 days a year and
     doesn't come out of vacation leave, as in the workbook.
   - Compensatory time off (CTO) is paid with COC hours: batches of overtime credits, each valid for a year. A CTO day
     uses 8 hours from the batches valid on that day, the one that runs out first first; what a batch has left after
     its last day has expired.
   - Every other leave type is a yearly allowance (Settings › Office), as before. So are vacation and sick leave for
     someone with no credits on record. HR can correct one employee's yearly balance for a year (leave_adjustments):
     the days they are allowed instead of the office's, and days already used that aren't filed in the system.
   leave_balance_for() is the one place all of this is worked out, for every page that shows a balance. */

const LEAVE_MONTHLY_CREDIT = 1.25;
const CTO_HOURS_PER_DAY = 8;
const LEAVE_EARNED_TYPES = ['Vacation leave' => 'vl', 'Sick leave' => 'sl'];

function ensure_leave_credits(): void
{
    static $checked = false;
    if ($checked) return;
    // Checked first: in MySQL any CREATE TABLE, even "IF NOT EXISTS" on an existing table, commits an open transaction.
    if (!db_table_exists('leave_credits')) db()->exec("CREATE TABLE leave_credits (
        emp_id INT PRIMARY KEY, as_of DATE NOT NULL, used_since DATE NOT NULL,
        vl_earned DECIMAL(9,3) NOT NULL DEFAULT 0, sl_earned DECIMAL(9,3) NOT NULL DEFAULT 0,
        updated_at DATETIME NOT NULL, updated_by VARCHAR(160) NOT NULL DEFAULT '',
        CONSTRAINT fk_leave_credits_emp FOREIGN KEY (emp_id) REFERENCES employees(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    if (!db_table_exists('coc_batches')) db()->exec("CREATE TABLE coc_batches (
        id INT AUTO_INCREMENT PRIMARY KEY, emp_id INT NOT NULL, hours DECIMAL(7,2) NOT NULL,
        valid_from DATE NOT NULL, valid_until DATE NOT NULL, note VARCHAR(160) NOT NULL DEFAULT '',
        created_at DATETIME NOT NULL, created_by VARCHAR(160) NOT NULL DEFAULT '',
        INDEX idx_coc_emp (emp_id),
        CONSTRAINT fk_coc_emp FOREIGN KEY (emp_id) REFERENCES employees(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    if (!db_table_exists('leave_adjustments')) db()->exec("CREATE TABLE leave_adjustments (
        emp_id INT NOT NULL, leave_type VARCHAR(80) NOT NULL, year SMALLINT NOT NULL,
        allowance DECIMAL(7,3) NULL, used DECIMAL(7,3) NOT NULL DEFAULT 0, note VARCHAR(160) NOT NULL DEFAULT '',
        updated_at DATETIME NOT NULL, updated_by VARCHAR(160) NOT NULL DEFAULT '',
        PRIMARY KEY (emp_id, leave_type, year),
        CONSTRAINT fk_leave_adjust_emp FOREIGN KEY (emp_id) REFERENCES employees(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $checked = true;
}

/* Everyone's vacation and sick leave credits on record: [empId => ['asOf', 'usedSince', 'vl', 'sl', 'updatedAt', 'updatedBy']].
   Read once per request; leave_credits_forget() after a change. */
function leave_credit_records(bool $forget = false): array
{
    static $rows = null;
    if ($forget) { $rows = null; return []; }
    if ($rows === null) {
        ensure_leave_credits();
        $rows = [];
        foreach (q('SELECT emp_id, as_of, used_since, vl_earned, sl_earned, updated_at, updated_by FROM leave_credits')->fetchAll() as $r) {
            $rows[(int) $r['emp_id']] = ['asOf' => $r['as_of'], 'usedSince' => $r['used_since'], 'vl' => (float) $r['vl_earned'], 'sl' => (float) $r['sl_earned'],
                'updatedAt' => $r['updated_at'], 'updatedBy' => $r['updated_by']];
        }
    }
    return $rows;
}

/* Everyone's COC batches, oldest first: [empId => [['id', 'hours', 'from', 'until', 'note'], ...]]. */
function coc_batch_records(bool $forget = false): array
{
    static $rows = null;
    if ($forget) { $rows = null; return []; }
    if ($rows === null) {
        ensure_leave_credits();
        $rows = [];
        foreach (q('SELECT id, emp_id, hours, valid_from, valid_until, note FROM coc_batches ORDER BY valid_until, valid_from, id')->fetchAll() as $b) {
            $rows[(int) $b['emp_id']][] = ['id' => (int) $b['id'], 'hours' => (float) $b['hours'], 'from' => $b['valid_from'], 'until' => $b['valid_until'], 'note' => $b['note']];
        }
    }
    return $rows;
}

/* HR's corrections to yearly balances: [empId => [type => [year => ['allowance' (null: the office's), 'used', 'note', 'updatedAt', 'updatedBy']]]]. */
function leave_adjustment_records(bool $forget = false): array
{
    static $rows = null;
    if ($forget) { $rows = null; return []; }
    if ($rows === null) {
        ensure_leave_credits();
        $rows = [];
        foreach (q('SELECT emp_id, leave_type, year, allowance, used, note, updated_at, updated_by FROM leave_adjustments')->fetchAll() as $r) {
            $rows[(int) $r['emp_id']][$r['leave_type']][(string) $r['year']] = ['allowance' => $r['allowance'] === null ? null : (float) $r['allowance'],
                'used' => (float) $r['used'], 'note' => $r['note'], 'updatedAt' => $r['updated_at'], 'updatedBy' => $r['updated_by']];
        }
    }
    return $rows;
}

function leave_credits_forget(): void
{
    leave_credit_records(true);
    coc_batch_records(true);
    leave_adjustment_records(true);
}

/* The month ends after $asOf, up to and including $onDate: each adds 1.25 days of vacation and of sick leave. */
function leave_months_earned(string $asOf, string $onDate): int
{
    if ($onDate <= $asOf) return 0;
    $months = 0;
    $end = new DateTimeImmutable(date('Y-m-t', strtotime($asOf)));
    if ($end->format('Y-m-d') <= $asOf) $end = $end->modify('first day of next month')->modify('last day of this month');
    while ($end->format('Y-m-d') <= $onDate) {
        $months++;
        $end = $end->modify('first day of next month')->modify('last day of this month');
    }
    return $months;
}

/* An employee's earned credits on a day: the opening balance plus 1.25 for each month end since. */
function leave_credits_earned(array $credit, string $onDate): array
{
    $add = LEAVE_MONTHLY_CREDIT * leave_months_earned($credit['asOf'], $onDate);
    return ['vl' => round($credit['vl'] + $add, 3), 'sl' => round($credit['sl'] + $add, 3), 'months' => leave_months_earned($credit['asOf'], $onDate)];
}

/* Works COC hours out against CTO leave: each CTO request (in date order) takes its days × 8 hours from the batches valid
   on its first day, the one that runs out first first. $leaves are the employee's requests in the state's shape;
   pending ones are counted only with $withPending (to check a new request). Returns the batches with 'used' and
   'left' hours and 'expired' (left after its last day, before $today), and 'short': CTO hours no batch covered. */
function coc_allocation(int $empId, array $leaves, string $today, bool $withPending = false): array
{
    $batches = array_map(function ($b) { return $b + ['used' => 0.0, 'left' => $b['hours'], 'expired' => false]; }, coc_batch_records()[$empId] ?? []);
    $cto = array_values(array_filter($leaves, function ($l) use ($empId, $withPending) {
        return $l['empId'] === $empId && $l['type'] === LEAVE_CTO && ($l['status'] === 'approved' || ($withPending && $l['status'] === 'pending'));
    }));
    usort($cto, function ($a, $b) { return [$a['start'], $a['id']] <=> [$b['start'], $b['id']]; });
    $short = 0.0;
    foreach ($cto as $l) {
        $need = (float) $l['days'] * CTO_HOURS_PER_DAY;
        foreach ($batches as &$b) {
            if ($need <= 0) break;
            if ($b['left'] <= 0 || $l['start'] < $b['from'] || $l['start'] > $b['until']) continue;
            $take = min($need, $b['left']);
            $b['used'] += $take;
            $b['left'] -= $take;
            $need -= $take;
        }
        unset($b);
        $short += $need;
    }
    foreach ($batches as &$b) $b['expired'] = $b['until'] < $today;
    unset($b);
    return ['batches' => $batches, 'short' => $short];
}

/* One leave type's balance for one employee:
   - 'kind': 'year' (a yearly allowance), 'earned' (vacation or sick leave credits) or 'coc' (CTO, in hours);
   - 'allowance': the year's days, the credits earned to date, or the COC hours earned;
   - 'used' and 'pending': approved and waiting requests counted against it (days; hours for CTO);
   - 'left', 'over' (used beyond it), 'level' ('out', 'low' or ''), and for CTO 'expired' hours;
   - 'from' / 'to': the start dates of the requests counted (to null: no end).
   $leaves are requests in the state's shape (empId, type, start, days, status, id). For 'year', $year is the year;
   'earned' and 'coc' are as of $today whatever the year. */
function leave_balance_for(array $settings, array $leaves, int $empId, string $type, string $year, string $today): array
{
    $credit = isset(LEAVE_EARNED_TYPES[$type]) ? (leave_credit_records()[$empId] ?? null) : null;
    if ($type === LEAVE_CTO) {
        $coc = coc_allocation($empId, $leaves, $today);
        $earned = $left = $expired = 0.0;
        foreach ($coc['batches'] as $b) {
            $earned += $b['hours'];
            if ($b['expired']) $expired += $b['left'];
            else $left += $b['left'];
        }
        $pending = 0.0;
        foreach ($leaves as $l) if ($l['empId'] === $empId && $l['type'] === LEAVE_CTO && $l['status'] === 'pending') $pending += (float) $l['days'] * CTO_HOURS_PER_DAY;
        $used = $earned - $left - $expired + $coc['short'];
        $level = $earned <= 0 && $used <= 0 ? '' : ($left <= 0 ? 'out' : ($left <= $earned / 5 ? 'low' : ''));
        return ['kind' => 'coc', 'unit' => 'hours', 'allowance' => $earned, 'used' => $used, 'pending' => $pending, 'left' => $left,
            'over' => $coc['short'], 'expired' => $expired, 'level' => $level, 'from' => null, 'to' => null, 'batches' => $coc['batches']];
    }
    if ($credit) {
        $allowance = leave_credits_earned($credit, $today)[LEAVE_EARNED_TYPES[$type]];
        [$from, $to, $kind] = [$credit['usedSince'], null, 'earned'];
    } else {
        $allowance = (float) ($settings['allowances'][$type] ?? 0);
        [$from, $to, $kind] = [$year . '-01-01', $year . '-12-31', 'year'];
    }
    // HR's correction for this person, type and year: their own allowance, and days used that aren't filed here.
    $adjust = $kind === 'year' ? (leave_adjustment_records()[$empId][$type][$year] ?? null) : null;
    $office = $allowance;
    if ($adjust && $adjust['allowance'] !== null) $allowance = $adjust['allowance'];
    $used = $pending = 0.0;
    if ($adjust) $used += $adjust['used'];
    foreach ($leaves as $l) {
        if ($l['empId'] !== $empId || $l['type'] !== $type || $l['start'] < $from || ($to !== null && $l['start'] > $to)) continue;
        if ($l['status'] === 'approved') $used += (float) $l['days'];
        elseif ($l['status'] === 'pending') $pending += (float) $l['days'];
    }
    $left = round($allowance - $used, 3);
    $level = $allowance <= 0 && $used <= 0 ? '' : ($left <= 0 ? 'out' : ($left <= ($kind === 'earned' ? 5 : $allowance / 5) ? 'low' : ''));
    return ['kind' => $kind, 'unit' => 'days', 'allowance' => $allowance, 'used' => $used, 'pending' => $pending, 'left' => max(0, $left),
        'over' => max(0, -$left), 'expired' => 0.0, 'level' => $level, 'from' => $from, 'to' => $to, 'asOf' => $credit['asOf'] ?? null,
        'adjust' => $adjust, 'officeAllowance' => $office];
}

/* An employee's requests from the database, in the state's shape, for leave_balance_for() outside a page. */
function leave_rows_for(int $empId): array
{
    return array_map(function ($l) {
        return ['id' => (int) $l['id'], 'empId' => (int) $l['emp_id'], 'type' => $l['leave_type'], 'start' => $l['start_date'], 'end' => $l['end_date'],
            'days' => (float) $l['days'], 'status' => $l['status']];
    }, q('SELECT id, emp_id, leave_type, start_date, end_date, days, status FROM leave_requests WHERE emp_id = ?', [$empId])->fetchAll());
}

/* Request leave: every leave type's balance in days for that year (CTO: COC hours / 8). Approved leave is deducted, pending is not. */
function leave_request_balances(array $settings, array $leaves, int $empId, string $year, string $today): array
{
    $balances = [];
    foreach (LEAVE_TYPES as $t) {
        $b = leave_balance_for($settings, $leaves, $empId, $t, $year, $today);
        $per = $b['unit'] === 'hours' ? CTO_HOURS_PER_DAY : 1;
        $balances[$t] = ['available' => round($b['left'] / $per, 3), 'pending' => round($b['pending'] / $per, 3), 'allowance' => round($b['allowance'] / $per, 3),
            'approved' => round($b['used'] / $per, 3), 'kind' => $b['kind']];
    }
    return $balances;
}

/* Request leave, 6.C: the working days for these dates, as [days, note]. The note says why they can't be counted ('' when they can). */
function leave_request_count(string $start, string $end, string $dayLength): array
{
    if ($end < $start) return [0.0, 'The last day is before the first day'];
    if ((new DateTimeImmutable($start))->diff(new DateTimeImmutable($end))->days > 366) return [0.0, 'More than a year: check the dates'];
    try {
        $days = leave_request_days($start, $end, $dayLength);
    } catch (ApiError $e) {
        return [0.0, $e->getMessage()];
    }
    return $days == 0 ? [0.0, 'No working days on these dates'] : [$days, ''];
}

/* 12.5, 95.34 or 0.125: credits with up to three decimals, as the workbook keeps them. */
function leave_credit_number($n): string
{
    $n = round((float) $n, 3);
    return $n == floor($n) ? (string) (int) $n : rtrim(rtrim(number_format($n, 3, '.', ''), '0'), '.');
}

/* A balance figure with its unit: "12.5 days", "1 day", "32 hrs". */
function leave_amount($n, string $unit = 'days'): string
{
    $text = leave_credit_number($n);
    if ($unit === 'hours') return $text . ($text === '1' ? ' hr' : ' hrs');
    return $text . ($text === '1' ? ' day' : ' days');
}

/* HR sets an employee's vacation and sick leave credits: earned as of a date. Leave taken from the start of that year
   on is deducted from it (the workbook's "Used"), and 1.25 days each are added at every month end after it. */
function act_leave_credits_save(array $in, array $user = []): array
{
    ensure_leave_credits();
    $empId = (int) ($in['empId'] ?? 0);
    $emp = q('SELECT id, first_name, last_name FROM employees WHERE id = ?', [$empId])->fetch();
    if (!$emp) fail('Employee not found.', 404);
    if (!empty($in['remove'])) {
        q('DELETE FROM leave_credits WHERE emp_id = ?', [$empId]);
        leave_credits_forget();
        return ['empId' => $empId, 'removed' => true];
    }
    $asOf = date_in($in, 'asOf', true, 'Balance as of');
    $credits = [];
    foreach (['vl' => 'Vacation leave earned', 'sl' => 'Sick leave earned'] as $key => $label) {
        $raw = trim((string) ($in[$key] ?? ''));
        if ($raw === '' || !is_numeric($raw) || (float) $raw < 0 || (float) $raw > 9999) fail("$label must be a number of days, 0 or more.", 422, $key);
        $credits[$key] = round((float) $raw, 3);
    }
    $usedSince = substr($asOf, 0, 4) . '-01-01';
    q('INSERT INTO leave_credits (emp_id, as_of, used_since, vl_earned, sl_earned, updated_at, updated_by) VALUES (?,?,?,?,?,?,?)
       ON DUPLICATE KEY UPDATE as_of = VALUES(as_of), used_since = VALUES(used_since), vl_earned = VALUES(vl_earned), sl_earned = VALUES(sl_earned),
       updated_at = VALUES(updated_at), updated_by = VALUES(updated_by)',
        [$empId, $asOf, $usedSince, $credits['vl'], $credits['sl'], date('Y-m-d H:i:s'), (string) ($user['name'] ?? '')]);
    leave_credits_forget();
    return ['empId' => $empId, 'asOf' => $asOf] + $credits;
}

/* HR records a batch of COC hours (overtime credits) for an employee, valid for a year unless another last day is given. */
function act_coc_add(array $in, array $user = []): array
{
    ensure_leave_credits();
    $empId = (int) ($in['empId'] ?? 0);
    if (!q('SELECT 1 FROM employees WHERE id = ?', [$empId])->fetchColumn()) fail('Employee not found.', 404);
    $raw = trim((string) ($in['hours'] ?? ''));
    if ($raw === '' || !is_numeric($raw) || (float) $raw <= 0 || (float) $raw > 999) fail('COC earned must be a number of hours above 0.', 422, 'hours');
    $from = date_in($in, 'validFrom', true, 'Valid from');
    $until = date_in($in, 'validUntil', false, 'Valid until') ?: (new DateTimeImmutable($from))->modify('+1 year -1 day')->format('Y-m-d');
    if ($until < $from) fail('The last valid day must be on or after the first.', 422, 'validUntil');
    q('INSERT INTO coc_batches (emp_id, hours, valid_from, valid_until, note, created_at, created_by) VALUES (?,?,?,?,?,?,?)',
        [$empId, round((float) $raw, 2), $from, $until, str_in($in, 'note', 160, false), date('Y-m-d H:i:s'), (string) ($user['name'] ?? '')]);
    leave_credits_forget();
    return ['empId' => $empId, 'hours' => (float) $raw, 'from' => $from, 'until' => $until];
}

function act_coc_delete(array $in, array $user = []): array
{
    ensure_leave_credits();
    $batch = q('SELECT id, emp_id FROM coc_batches WHERE id = ?', [(int) ($in['id'] ?? 0)])->fetch();
    if (!$batch) fail('That COC batch is no longer on record.', 404);
    q('DELETE FROM coc_batches WHERE id = ?', [$batch['id']]);
    leave_credits_forget();
    return ['empId' => (int) $batch['emp_id']];
}

/* HR corrects one employee's yearly balance of a leave type for a year: the days allowed (blank: the office's allowance)
   and days already used that aren't filed in the system (taken before it, or on paper). Both blank and no note: back to normal. */
function act_leave_balance_adjust(array $in, array $user = []): array
{
    ensure_leave_credits();
    $empId = (int) ($in['empId'] ?? 0);
    if (!q('SELECT 1 FROM employees WHERE id = ?', [$empId])->fetchColumn()) fail('Employee not found.', 404);
    $type = (string) ($in['type'] ?? '');
    if (!in_array($type, LEAVE_TYPES, true) || $type === LEAVE_CTO) fail('Choose a leave type.', 422);
    if (isset(LEAVE_EARNED_TYPES[$type]) && isset(leave_credit_records()[$empId])) fail('This employee has vacation and sick leave credits on record. Change the credits instead.', 422);
    $year = (string) ($in['year'] ?? '');
    if (!preg_match('/^(19|20)\d\d$/', $year)) fail('Choose a year.', 422);
    if (!empty($in['remove'])) {
        q('DELETE FROM leave_adjustments WHERE emp_id = ? AND leave_type = ? AND year = ?', [$empId, $type, (int) $year]);
        leave_credits_forget();
        return ['empId' => $empId, 'type' => $type, 'year' => $year, 'removed' => true];
    }
    $days = function (string $key, string $label) use ($in): ?float {
        $raw = trim((string) ($in[$key] ?? ''));
        if ($raw === '') return null;
        if (!is_numeric($raw) || (float) $raw < 0 || (float) $raw > 365) fail("$label must be a number of days from 0 to 365.", 422, $key);
        return round((float) $raw, 3);
    };
    $allowance = $days('allowance', 'Days allowed');
    $used = $days('used', 'Days already used') ?? 0.0;
    $note = str_in($in, 'note', 160, false);
    if ($allowance === null && $used == 0 && $note === '') {
        q('DELETE FROM leave_adjustments WHERE emp_id = ? AND leave_type = ? AND year = ?', [$empId, $type, (int) $year]);
        leave_credits_forget();
        return ['empId' => $empId, 'type' => $type, 'year' => $year, 'removed' => true];
    }
    q('INSERT INTO leave_adjustments (emp_id, leave_type, year, allowance, used, note, updated_at, updated_by) VALUES (?,?,?,?,?,?,?,?)
       ON DUPLICATE KEY UPDATE allowance = VALUES(allowance), used = VALUES(used), note = VALUES(note), updated_at = VALUES(updated_at), updated_by = VALUES(updated_by)',
        [$empId, $type, (int) $year, $allowance, $used, $note, date('Y-m-d H:i:s'), (string) ($user['name'] ?? '')]);
    leave_credits_forget();
    return ['empId' => $empId, 'type' => $type, 'year' => $year, 'allowance' => $allowance, 'used' => $used];
}
