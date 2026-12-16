<?php
declare(strict_types=1);

/* Record changes: who changed which of an employee's details, field by field, so the other side can check them.

   - An employee edits their own details, their name included (My profile, their PDS): nothing is saved yet. The
     edit waits for HR, who sees every field before and after, asks the employee in person whether they made it
     and whether it's correct, then confirms it (it is saved) or declines it (nothing changes). Until then the
     employee can withdraw it, for example when someone else used their account. One edit waits per employee:
     a new one takes over what was waiting, so HR always confirms the latest.
   - HR changes an employee's details (Edit employee, the PDS): the employee is notified and gets a preview of
     every changed field, before and after, to proofread (names, birthday…). They confirm it's correct, or
     report a mistake through Contact HR.

   Recording happens around each action, next to the system log (index.php and api/index.php):
     record_change_snapshot()  before the action: the employee's details as they are
     record_change_record()    after it succeeds: compares, and stores what changed
     record_change_hold()      instead of the action, for an employee's own edit: checks it, and keeps it for HR
   The bell (views/partials/notification-bell.php, views/partials/self.php) and the review page
   (views/pages/record-change.php) read the stored changes. */

const RECORD_CHANGE_ACTIONS = ['employee.save', 'pds.save', 'profile.personal.save', 'profile.emergency.save', 'profile.email.save'];

const RECORD_CHANGE_SOURCES = [
    'employee.save' => 'Employee record', 'pds.save' => 'Personal Data Sheet', 'profile.personal.save' => 'My profile · personal details',
    'profile.emergency.save' => 'My profile · emergency contact', 'profile.email.save' => 'My profile · work email',
    'several' => 'My profile and Personal Data Sheet', // edits from more than one form, waiting together
];

/* applied: saved right away (HR's edits). An employee's own edit: pending, then confirmed, declined, withdrawn,
   or replaced (they edited again before HR decided). */
const RECORD_CHANGE_STATUS = [
    'pending' => ['warn', 'Waiting for HR'], 'confirmed' => ['ok', 'Confirmed by HR'], 'declined' => ['bad', 'Declined by HR'],
    'withdrawn' => ['plain', 'Withdrawn'], 'replaced' => ['plain', 'Replaced by a newer edit'],
];

/* The employee record's columns people can change, by label, in the order the preview lists them. */
const RECORD_CHANGE_COLUMNS = [
    'first_name' => 'First name', 'last_name' => 'Last name', 'preferred_name' => 'Preferred name',
    'email' => 'Work email', 'personal_email' => 'Personal email', 'phone' => 'Mobile number', 'home_address' => 'Home address',
    'title' => 'Position', 'emp_type' => 'Employment type', 'department' => 'Department', 'branch' => 'Branch', 'location' => 'Location',
    'start_date' => 'Start date', 'salary' => 'Annual salary', 'manager_id' => 'Supervisor', 'biometric_id' => 'Biometric ID',
    'emergency_name' => 'Emergency contact name', 'emergency_relationship' => 'Emergency contact relationship', 'emergency_phone' => 'Emergency contact phone',
];

function ensure_record_changes(): void
{
    static $checked = false;
    if ($checked) return;
    // Check first: CREATE TABLE would silently commit an open transaction.
    if (!db_table_exists('record_changes')) db()->exec("CREATE TABLE record_changes (
        id INT AUTO_INCREMENT PRIMARY KEY,
        emp_id INT NOT NULL,
        actor_user_id INT NULL,
        actor_name VARCHAR(160) NOT NULL,
        self_edit TINYINT(1) NOT NULL DEFAULT 0,
        source VARCHAR(40) NOT NULL,
        changes MEDIUMTEXT NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        reviewed_at DATETIME NULL,
        reviewed_by INT NULL,
        INDEX idx_record_changes_emp (emp_id, created_at),
        INDEX idx_record_changes_self (self_edit, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    // Edits waiting for HR came later. patch: what to save once confirmed, {key: [value before, new value]}.
    $has = q("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = ? AND table_name = 'record_changes' AND column_name = 'status'", [DB_NAME])->fetchColumn();
    if (!$has) db()->exec("ALTER TABLE record_changes ADD COLUMN status VARCHAR(12) NOT NULL DEFAULT 'applied', ADD COLUMN patch MEDIUMTEXT NULL,
        ADD COLUMN review_note VARCHAR(500) NULL, ADD INDEX idx_record_changes_status (status, emp_id)");
    $checked = true;
}

/* Which employee an action changes; 0 when it isn't an edit of an existing employee (adding one, for example). */
function record_change_target(string $action, array $in, array $user): int
{
    if (!in_array($action, RECORD_CHANGE_ACTIONS, true)) return 0;
    if ($action === 'employee.save') return (int) ($in['id'] ?? 0);
    if ($action === 'profile.email.save') return (int) ($user['employeeId'] ?? 0);
    return (int) ($in['empId'] ?? 0);
}

/* A date as people read it: "March 5, 1998". Anything else stays as it is. */
function record_change_date(string $value): string
{
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    return $d && $d->format('Y-m-d') === $value ? $d->format('F j, Y') : $value;
}

/* The employee's details as [key => [label, value as people read it, stored value]], from their record and their PDS. */
function record_change_values(int $empId): array
{
    $values = [];
    $e = q('SELECT * FROM employees WHERE id = ?', [$empId])->fetch();
    if (!$e) return [];
    foreach (RECORD_CHANGE_COLUMNS as $column => $label) {
        if (!array_key_exists($column, $e)) continue; // a column this database doesn't have yet
        $raw = $value = trim((string) $e[$column]);
        if ($column === 'manager_id') {
            $m = $value !== '' ? q('SELECT first_name, last_name FROM employees WHERE id = ?', [(int) $value])->fetch() : null;
            $value = $m ? $m['first_name'] . ' ' . $m['last_name'] : '';
        } elseif ($column === 'branch' && $value !== '' && defined('PSA_BRANCHES')) {
            $value = PSA_BRANCHES[$value] ?? $value;
        } elseif ($column === 'salary') {
            $value = (float) $value > 0 ? '₱' . number_format((float) $value, 2) : '';
        } elseif ($column === 'start_date') {
            $value = record_change_date($value);
        }
        $values['record:' . $column] = [$label, $value, $raw];
    }
    if (function_exists('pds_schema') && db_table_exists('employee_pds')) {
        $data = pds_stored($empId)['data'];
        foreach (pds_schema() as $section) {
            foreach ($section['fields'] ?? [] as $field) {
                // Fields from the employee record ('source') are compared above.
                if (!isset($field['key']) || isset($field['source']) || !empty($field['readonly'])) continue;
                $label = isset($field['group']) ? $field['group'] . ': ' . $field['label'] : $field['label'];
                $raw = $value = (string) ($data[$field['key']] ?? '');
                if (($field['type'] ?? '') === 'date') $value = record_change_date($value);
                $values['pds:' . $field['key']] = [$label, $value, $raw];
            }
            foreach ($section['tables'] ?? [] as $table) {
                $lines = [];
                foreach ((array) ($data[$table['key']] ?? []) as $row) {
                    $parts = [];
                    foreach ($table['columns'] as $column) {
                        $v = (string) ($row[$column['key']] ?? '');
                        if ($v === '') continue;
                        if (($column['type'] ?? '') === 'date') $v = record_change_date($v);
                        $parts[] = $column['label'] . ': ' . $v;
                    }
                    if ($parts) $lines[] = implode(' · ', $parts);
                }
                $values['pds:' . $table['key']] = [$table['label'] ?? $section['title'], implode("\n", $lines), $data[$table['key']] ?? ''];
            }
        }
    }
    return $values;
}

/* Before an action: the details it may change. [] when the action changes no one's details. */
function record_change_snapshot(string $action, array $in, array $user): array
{
    try {
        $empId = record_change_target($action, $in, $user);
        if (!$empId) return [];
        return ['empId' => $empId, 'values' => record_change_values($empId)];
    } catch (Throwable $e) {
        error_log('[record-changes] snapshot ' . $action . ': ' . $e->getMessage());
        return [];
    }
}

/* After the action succeeded: stores what changed, which notifies the other side. Never stops the work itself. */
function record_change_record(string $action, array $user, array $before): void
{
    if (!$before) return;
    try {
        $empId = (int) $before['empId'];
        $after = record_change_values($empId);
        $changes = [];
        foreach ($after as $key => [$label, $value]) {
            $old = $before['values'][$key][1] ?? '';
            if ($old !== $value) $changes[] = ['label' => $label, 'old' => $old, 'new' => $value];
        }
        if (!$changes) return;
        $self = in_array($empId, [(int) ($user['employeeId'] ?? 0), (int) ($user['selfEmployeeId'] ?? 0)], true);
        ensure_record_changes();
        q('INSERT INTO record_changes (emp_id, actor_user_id, actor_name, self_edit, source, changes) VALUES (?,?,?,?,?,?)', [
            $empId, (int) $user['id'] ?: null, mb_substr((string) ($user['name'] ?? 'HR'), 0, 160), $self ? 1 : 0,
            $action, json_encode($changes, JSON_UNESCAPED_UNICODE),
        ]);
    } catch (Throwable $e) {
        error_log('[record-changes] record ' . $action . ': ' . $e->getMessage());
    }
}

/* Whether this save waits for HR: an employee (not HR, working in the HR workspace) editing their own details. */
function record_change_held(string $action, array $user): bool
{
    return !is_admin($user) && in_array($action, RECORD_CHANGE_ACTIONS, true);
}

/* Runs an employee's save only to check it and see what it would change, undoes it, and keeps the change for HR. */
function record_change_hold(string $action, callable $handler, array $in, array $user): array
{
    ensure_profile_details();
    ensure_employee_pds();
    ensure_record_changes(); // all before the transaction: DDL commits
    $empId = record_change_target($action, $in, $user);
    db()->beginTransaction();
    try {
        q('SELECT id FROM employees WHERE id = ? FOR UPDATE', [$empId]);
        $before = record_change_values($empId);
        $handler($in, $user);
        $after = record_change_values($empId);
    } finally {
        db()->rollBack();
    }
    $patch = [];
    $changes = [];
    foreach ($after as $key => [$label, $value, $raw]) {
        [, $old, $oldRaw] = $before[$key];
        if ($raw === $oldRaw) continue;
        $patch[$key] = [$oldRaw, $raw];
        $changes[$key] = ['label' => $label, 'old' => $old, 'new' => $value];
    }
    if (!$changes) return ['changed' => false, 'empId' => $empId];
    $fields = array_column($changes, 'label');

    db()->beginTransaction();
    try {
        q('SELECT id FROM employees WHERE id = ? FOR UPDATE', [$empId]); // one edit at a time per employee
        $source = $action;
        foreach (q("SELECT id, source, changes, patch FROM record_changes WHERE emp_id = ? AND status = 'pending'", [$empId])->fetchAll() as $waiting) {
            // The forms show the saved details, so what was already waiting is carried over; the newer value wins.
            $patch += json_decode((string) $waiting['patch'], true) ?: [];
            $changes += json_decode((string) $waiting['changes'], true) ?: [];
            if ($waiting['source'] !== $action) $source = 'several';
            q("UPDATE record_changes SET status = 'replaced', patch = NULL WHERE id = ?", [$waiting['id']]);
        }
        q("INSERT INTO record_changes (emp_id, actor_user_id, actor_name, self_edit, source, changes, status, patch) VALUES (?,?,?,1,?,?,'pending',?)", [
            $empId, (int) $user['id'], mb_substr((string) $user['name'], 0, 160), $source,
            json_encode($changes, JSON_UNESCAPED_UNICODE), json_encode($patch, JSON_UNESCAPED_UNICODE),
        ]);
        $id = (int) db()->lastInsertId();
        db()->commit();
    } catch (Throwable $e) {
        if (db()->inTransaction()) db()->rollBack();
        throw $e;
    }
    return ['changed' => true, 'held' => true, 'id' => $id, 'empId' => $empId, 'changes' => $fields];
}

/* Saves a confirmed edit: only the fields the employee changed, so anything else edited meanwhile stays. */
function record_change_apply(int $empId, array $patch, int $actorUserId): void
{
    $now = record_change_values($empId);
    if (!$now) fail('That employee no longer exists.', 404);
    $record = [];
    $pds = [];
    foreach ($patch as $key => [$old, $new]) {
        $current = $now[$key] ?? null;
        if (!$current) fail('The form no longer has one of these details. Decline this edit and ask the employee to send it again.', 409);
        if ($current[2] !== $old && $current[2] !== $new) {
            fail($current[0] . ' was changed by someone else after the employee sent this. Decline this edit and ask them to check and send it again.', 409);
        }
        [$kind, $name] = explode(':', $key, 2);
        if ($kind === 'pds') $pds[$name] = $new;
        elseif (isset(RECORD_CHANGE_COLUMNS[$name])) $record[$name] = $new;
    }
    if ($record) {
        // Blank optional details are stored as NULL, as My profile does; a blank phone stays ''.
        $values = [];
        foreach ($record as $column => $value) $values[] = $value === '' && $column !== 'phone' ? null : $value;
        try {
            q('UPDATE employees SET ' . implode(', ', array_map(function ($c) { return $c . ' = ?'; }, array_keys($record))) . ' WHERE id = ?', array_merge($values, [$empId]));
        } catch (PDOException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) !== 1062) throw $e;
            fail('Another employee now uses that work email. Decline this edit and ask the employee for a different one.', 409);
        }
    }
    if ($pds) {
        $data = pds_stored($empId)['data'];
        foreach ($pds as $name => $value) {
            if ($value === '') unset($data[$name]);
            else $data[$name] = $value;
        }
        q('INSERT INTO employee_pds (emp_id, data, updated_at, updated_by) VALUES (?, ?, NOW(), ?)
           ON DUPLICATE KEY UPDATE data = VALUES(data), updated_at = VALUES(updated_at), updated_by = VALUES(updated_by)',
            [$empId, json_encode($data, JSON_UNESCAPED_UNICODE), $actorUserId ?: null]);
    }
}

function record_change_row(array $r): array
{
    $changes = json_decode((string) $r['changes'], true);
    return [
        'id' => (int) $r['id'], 'empId' => (int) $r['emp_id'], 'actorUserId' => (int) $r['actor_user_id'], 'actorName' => $r['actor_name'],
        'selfEdit' => (bool) $r['self_edit'], 'source' => RECORD_CHANGE_SOURCES[$r['source']] ?? 'Employee record',
        'changes' => is_array($changes) ? array_values($changes) : [], 'status' => $r['status'], 'note' => (string) $r['review_note'], 'createdAt' => $r['created_at'],
        'reviewedAt' => $r['reviewed_at'], 'reviewedBy' => $r['reviewer'] ?? null,
        'employeeName' => trim(($r['first_name'] ?? '') . ' ' . ($r['last_name'] ?? '')) ?: 'Former employee',
    ];
}

const RECORD_CHANGE_SELECT = "SELECT c.*, e.first_name, e.last_name, COALESCE(CONCAT(ue.first_name, ' ', ue.last_name), u.display_name) AS reviewer
    FROM record_changes c LEFT JOIN employees e ON e.id = c.emp_id LEFT JOIN users u ON u.id = c.reviewed_by LEFT JOIN employees ue ON ue.id = u.employee_id";

function record_change_find(int $id): ?array
{
    ensure_record_changes();
    $r = q(RECORD_CHANGE_SELECT . ' WHERE c.id = ?', [$id])->fetch();
    return $r ? record_change_row($r) : null;
}

/* HR's changes to this employee's details (what they are asked to proofread), newest first. */
function record_changes_by_hr(int $empId, string $since = '-60 days', int $limit = 20): array
{
    ensure_record_changes();
    return array_map('record_change_row', q(RECORD_CHANGE_SELECT . ' WHERE c.emp_id = ? AND c.self_edit = 0 AND c.created_at >= ? ORDER BY c.created_at DESC LIMIT ' . (int) $limit,
        [$empId, date('Y-m-d H:i:s', strtotime($since))])->fetchAll());
}

/* Employees' own edits (what HR is told of): the ones waiting for HR are always included, however old; listed newest
   first. Not the viewer's own. */
function record_changes_self_edits(int $exceptUserId, string $since = '-60 days', int $limit = 50): array
{
    ensure_record_changes();
    return record_changes_newest_first(array_map('record_change_row', q(RECORD_CHANGE_SELECT . " WHERE c.self_edit = 1 AND e.id IS NOT NULL AND c.status NOT IN ('replaced', 'withdrawn')
            AND (c.status = 'pending' OR c.created_at >= ?) AND (c.actor_user_id IS NULL OR c.actor_user_id <> ?)
            ORDER BY c.status = 'pending' DESC, c.created_at DESC, c.id DESC LIMIT " . (int) $limit,
        [date('Y-m-d H:i:s', strtotime($since)), $exceptUserId])->fetchAll()));
}

/* For HR: every recent change to employees' details, by the employee or by HR, with the edits waiting for HR first in
   the query (so a short list never drops one). Leaves out the viewer's own edits to their own details. */
function record_changes_recent(int $viewerUserId, string $since = '-60 days', int $limit = 50): array
{
    ensure_record_changes();
    return record_changes_newest_first(array_map('record_change_row', q(RECORD_CHANGE_SELECT . " WHERE e.id IS NOT NULL AND c.status NOT IN ('replaced', 'withdrawn')
            AND (c.status = 'pending' OR c.created_at >= ?) AND NOT (c.self_edit = 1 AND c.actor_user_id <=> ?)
            ORDER BY c.status = 'pending' DESC, c.created_at DESC, c.id DESC LIMIT " . (int) $limit,
        [date('Y-m-d H:i:s', strtotime($since)), $viewerUserId])->fetchAll()));
}

/* Who made a change, for HR's lists: "The employee" or "Name (HR)". */
function record_change_actor_text(array $c): string
{
    return $c['selfEdit'] ? 'The employee' : $c['actorName'] . ' (HR)';
}

/* This employee's own edits that went to HR, newest first. */
function record_changes_own(int $empId, string $since = '-60 days', int $limit = 20): array
{
    ensure_record_changes();
    return array_map('record_change_row', q(RECORD_CHANGE_SELECT . " WHERE c.emp_id = ? AND c.self_edit = 1 AND c.status NOT IN ('applied', 'replaced')
            AND (c.status = 'pending' OR c.created_at >= ?) ORDER BY c.created_at DESC, c.id DESC LIMIT " . (int) $limit,
        [$empId, date('Y-m-d H:i:s', strtotime($since))])->fetchAll());
}

/* Every change to this employee's details, by them or by HR, newest first (the one waiting for HR is always included). */
function record_changes_of(int $empId, int $limit = 10): array
{
    ensure_record_changes();
    return record_changes_newest_first(array_map('record_change_row', q(RECORD_CHANGE_SELECT . " WHERE c.emp_id = ? AND c.status <> 'replaced'
            ORDER BY c.status = 'pending' DESC, c.created_at DESC, c.id DESC LIMIT " . (int) $limit, [$empId])->fetchAll()));
}

/* The query picks pending edits first so a short list never drops one; they are shown by date like the rest. */
function record_changes_newest_first(array $rows): array
{
    usort($rows, function ($a, $b) { return [$b['createdAt'], $b['id']] <=> [$a['createdAt'], $a['id']]; });
    return $rows;
}

/* The employee's edit waiting for HR, if there is one. */
function record_change_pending(int $empId): ?array
{
    ensure_record_changes();
    $r = q(RECORD_CHANGE_SELECT . " WHERE c.emp_id = ? AND c.status = 'pending' ORDER BY c.id DESC LIMIT 1", [$empId])->fetch();
    return $r ? record_change_row($r) : null;
}

/* "First name, Date of birth and 2 more" */
function record_change_fields_text(array $change, int $show = 2): string
{
    $labels = array_column($change['changes'], 'label');
    $text = implode(', ', array_slice($labels, 0, $show));
    return count($labels) > $show ? $text . ' and ' . (count($labels) - $show) . ' more' : $text;
}

/* Whether this person may open the change: the employee it's about, or HR with full access. */
function record_change_viewable(array $change, array $user): bool
{
    $own = in_array($change['empId'], [(int) ($user['employeeId'] ?? 0), (int) ($user['selfEmployeeId'] ?? 0)], true);
    return $own || (is_admin($user) && has_full_hr_access($user));
}

/* What happens to a change (decision):
   - an employee's edit waiting for HR: HR confirms it after asking them (asked=1), or declines it with a reason;
     the employee may withdraw it.
   - one already saved: the employee confirms HR's edit is correct, or HR marks a self-edit reviewed. */
function act_record_change_review(array $in, array $user): array
{
    ensure_record_changes();
    $id = int_in($in, 'id');
    $decision = is_string($in['decision'] ?? null) ? $in['decision'] : '';
    $ownTx = !db()->inTransaction();
    if ($ownTx) db()->beginTransaction();
    try {
        q('SELECT id FROM record_changes WHERE id = ? FOR UPDATE', [$id]); // two people can't decide it at once
        $change = record_change_find($id);
        if (!$change) fail('That change no longer exists.', 404);
        $own = in_array($change['empId'], [(int) ($user['employeeId'] ?? 0), (int) ($user['selfEmployeeId'] ?? 0)], true);
        $hr = is_admin($user) && has_full_hr_access($user);
        $result = ['changed' => true, 'empId' => $change['empId'], 'selfEdit' => $change['selfEdit'], 'employeeName' => $change['employeeName']];
        if ($change['status'] === 'applied') {
            if ($change['selfEdit'] ? !$hr || $own : !$own) {
                fail($change['selfEdit'] ? 'Only HR reviews changes employees make to their own details.' : 'Only the employee whose details changed can confirm them.', 403);
            }
            if ($change['reviewedAt']) $result['changed'] = false;
            else q('UPDATE record_changes SET reviewed_at = NOW(), reviewed_by = ? WHERE id = ?', [(int) $user['id'], $id]);
        } else {
            if (!in_array($decision, ['confirm', 'decline', 'withdraw'], true)) fail('Choose whether to confirm or decline these changes.', 422);
            if ($decision === 'withdraw' ? !$own : !$hr || $own) {
                fail($decision === 'withdraw' ? 'Only the employee can withdraw their own edit.' : 'Only HR can decide this, and nobody decides their own edit.', 403);
            }
            if ($change['status'] === 'replaced') fail('The employee edited their details again after this. Open their newer edit and check that one.', 409);
            if ($change['status'] !== 'pending') fail('This edit was already decided.', 409);
            $result['decision'] = $decision;
            $note = '';
            if ($decision === 'confirm') {
                if (empty($in['asked'])) fail('Ask the employee first, then tick the box to say they made these changes and they are correct.', 422, 'asked');
                $patch = json_decode((string) q('SELECT patch FROM record_changes WHERE id = ?', [$id])->fetchColumn(), true);
                if (!is_array($patch) || !$patch) fail('These changes can’t be read. Decline them and ask the employee to send them again.', 409);
                record_change_apply($change['empId'], $patch, $change['actorUserId']);
            } elseif ($decision === 'decline') {
                $note = str_in($in, 'note', 500, true, 'Reason');
            }
            q('UPDATE record_changes SET status = ?, review_note = ?, reviewed_at = NOW(), reviewed_by = ?, patch = NULL WHERE id = ?', [
                ['confirm' => 'confirmed', 'decline' => 'declined', 'withdraw' => 'withdrawn'][$decision], $note === '' ? null : $note, (int) $user['id'], $id]);
        }
        if ($ownTx) db()->commit();
        return $result;
    } catch (Throwable $e) {
        if ($ownTx && db()->inTransaction()) db()->rollBack();
        throw $e;
    }
}
