<?php
declare(strict_types=1);

/* Who filed each request, and (leave) who decided or cancelled it. HR can file leave, COE, Special/Travel Order
   and DTR correction requests for someone else, so every request keeps the account that filed it, whether that
   was the employee or HR, with the person's name and role as they were at the time (kept even if the account
   is later removed). Requests filed before this was tracked have none: the screens say "Not recorded". */

const REQUEST_ACTOR_TABLES = [
    'leave_requests' => ['filed_by', 'decided_by'],
    'employee_requests' => ['filed_by'],
    'attendance_corrections' => ['filed_by'],
];

function ensure_request_actors(): void
{
    static $checked = false;
    if ($checked) return;
    $checked = true;
    if (q("SELECT 1 FROM settings WHERE k = 'requestActors'")->fetchColumn()) return;
    ensure_leave_extras();
    ensure_employee_requests_table();
    ensure_attendance_corrections();
    $complete = true;
    foreach (REQUEST_ACTOR_TABLES as $table => $prefixes) {
        $cols = array_column(q('SELECT COLUMN_NAME FROM information_schema.columns WHERE table_schema = ? AND table_name = ?', [DB_NAME, $table])->fetchAll(), 'COLUMN_NAME');
        if (!$cols) { $complete = false; continue; } // not made yet: try again next time
        foreach ($prefixes as $prefix) {
            if (!in_array($prefix . '_name', $cols, true)) {
                q("ALTER TABLE $table ADD COLUMN {$prefix}_user_id INT NULL, ADD COLUMN {$prefix}_name VARCHAR(160) NOT NULL DEFAULT '', ADD COLUMN {$prefix}_role VARCHAR(80) NOT NULL DEFAULT ''");
            }
        }
    }
    if ($complete) set_setting('requestActors', date('Y-m-d'));
}

/* [user id, name, role] of the signed-in person, for the *_user_id, *_name and *_role columns. */
function request_actor(array $user): array
{
    if (!$user) return [null, '', ''];
    return [isset($user['id']) ? (int) $user['id'] : null, mb_substr((string) ($user['name'] ?? ''), 0, 160), mb_substr(system_log_actor_role($user), 0, 80)];
}

/* "Ana Mendoza · Employee", or "Not recorded" for requests from before this was tracked. */
function request_actor_label(?string $name, ?string $role): string
{
    $name = trim((string) $name);
    if ($name === '') return 'Not recorded';
    return $name . (trim((string) $role) !== '' ? ' · ' . $role : '');
}

/* Records who filed (or, $prefix 'decided_by', decided) request $id of $table: the signed-in person. */
function request_actor_stamp(string $table, int $id, array $user, string $prefix = 'filed_by'): void
{
    if (!isset(REQUEST_ACTOR_TABLES[$table]) || !in_array($prefix, REQUEST_ACTOR_TABLES[$table], true)) return;
    ensure_request_actors();
    [$userId, $name, $role] = request_actor($user);
    q("UPDATE $table SET {$prefix}_user_id = ?, {$prefix}_name = ?, {$prefix}_role = ? WHERE id = ?", [$userId, $name, $role, $id]);
}

/* A table cell: the name, with the role underneath. */
function request_actor_cell(string $label): string
{
    if ($label === 'Not recorded') return '<span class="muted">Not recorded</span>';
    [$name, $role] = array_pad(explode(' · ', $label, 2), 2, '');
    return h($name) . ($role !== '' ? '<span class="sub">' . h($role) . '</span>' : '');
}
