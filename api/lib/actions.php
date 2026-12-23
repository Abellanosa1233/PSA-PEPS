<?php
declare(strict_types=1);

/* Every write the app can make. Each handler validates its input and throws
   ApiError with a message the user can act on. */

function employee_exists(int $id): array
{
    $e = q('SELECT * FROM employees WHERE id = ?', [$id])->fetch();
    if (!$e) fail('That employee no longer exists.', 404);
    return $e;
}

function act_employee_save(array $in): array
{
    return save_employee($in);
}

function ensure_employee_type_capacity(): void
{
    $length = q("SELECT CHARACTER_MAXIMUM_LENGTH FROM information_schema.columns
                 WHERE table_schema = ? AND table_name = 'employees' AND column_name = 'emp_type'", [DB_NAME])->fetchColumn();
    if ((int) $length < 40) q("ALTER TABLE employees MODIFY emp_type VARCHAR(40) NOT NULL DEFAULT 'Regular'");
}

/* An imported employee may have no email yet (HR adds it in Employment & sign-in before they can sign in), so the
   column allows none. Several employees can be without one: the unique index ignores empty (NULL) values. */
function ensure_employee_email_optional(): void
{
    $nullable = q("SELECT IS_NULLABLE FROM information_schema.columns
                   WHERE table_schema = ? AND table_name = 'employees' AND column_name = 'email'", [DB_NAME])->fetchColumn();
    if ($nullable === 'NO') q('ALTER TABLE employees MODIFY email VARCHAR(160) NULL');
}

/* An imported employee may have no start date yet either (HR adds it in Employment & sign-in). Without one they count
   as employed on every day, the same as before anyone knew the date. */
function ensure_employee_start_optional(): void
{
    $nullable = q("SELECT IS_NULLABLE FROM information_schema.columns
                   WHERE table_schema = ? AND table_name = 'employees' AND column_name = 'start_date'", [DB_NAME])->fetchColumn();
    if ($nullable === 'NO') q('ALTER TABLE employees MODIFY start_date DATE NULL');
}

/* The employment type for a position, for an import row that leaves the type blank: the first type in the office's
   list (Regular, Co-Term, Contract of Service Worker, Job Order) that has the position, by name or by name plus the
   grade in its code ("Statistical Specialist" is SS II, so "Statistical Specialist II" matches). Returns
   [type, the position's name as listed] or null. */
function employee_type_for_position(string $title): ?array
{
    $key = function (string $s): string { return preg_replace('/[^a-z0-9]+/', ' ', strtolower(trim($s))); };
    $want = trim($key(preg_replace('/\s*\([^)]*\)\s*$/', '', $title)));
    if ($want === '') return null;
    foreach (employee_position_options() as $type => $positions) {
        foreach ($positions as $name => $code) {
            $short = trim((string) preg_split('/\s+[–-]\s+/u', (string) $code)[0]); // "ADAS III" from "ADAS III – Administrative Assistant"
            $names = [trim($key($name))];
            if (preg_match('/\s([IVX]+)$/', $short, $m) && !preg_match('/\s[IVX]+$/', $name)) $names[] = trim($key($name . ' ' . $m[1]));
            if ($short !== '') $names[] = trim($key($short));
            if (in_array($want, $names, true)) return [$type, $name];
        }
    }
    return null;
}

/* Openings take PSA's employment types too; "Contract of Service Worker" needs more than the old 20 characters. */
function ensure_position_type_capacity(): void
{
    $length = q("SELECT CHARACTER_MAXIMUM_LENGTH FROM information_schema.columns
                 WHERE table_schema = ? AND table_name = 'positions' AND column_name = 'emp_type'", [DB_NAME])->fetchColumn();
    if ((int) $length < 40) q("ALTER TABLE positions MODIFY emp_type VARCHAR(40) NOT NULL DEFAULT 'Regular'");
}

function save_employee(array $in, bool $importing = false): array
{
    $id = int_in($in, 'id', false);
    $existing = $id ? employee_exists($id) : null;
    $onboard = !$id && !$importing;
    // Employment & sign-in (editing) doesn't send the name, phone or address: those are kept in the PDS.
    if ($existing) {
        foreach (['firstName' => 'first_name', 'lastName' => 'last_name', 'phone' => 'phone', 'location' => 'location'] as $key => $column) {
            if (!array_key_exists($key, $in)) $in[$key] = (string) ($existing[$column] ?? '');
        }
    }
    if ($importing && trim((string) ($in['type'] ?? '')) === '') {
        $found = employee_type_for_position((string) ($in['title'] ?? ''));
        if (!$found) fail('Employment type is blank and the position “' . trim((string) ($in['title'] ?? '')) . '” is not in the office’s position list. Pick the employment type for this row.', 422, 'type');
        [$in['type'], $in['title']] = $found;
    }
    $type = str_in($in, 'type', 40, true, 'Employment type');
    $allowedTypes = EMPLOYEE_TYPES;
    if ($existing && $type === $existing['emp_type']) $allowedTypes[] = $type;
    if (!in_array($type, $allowedTypes, true)) fail('Choose a valid employment type.', 422, 'type');
    // An import, or an employee imported without one, may leave the email and start date blank for now.
    $noEmailYet = $importing || ($existing && trim((string) ($existing['email'] ?? '')) === '');
    $noStartYet = $importing || ($existing && empty($existing['start_date']));
    $email = strtolower(str_in($in, 'email', 160, !$noEmailYet, 'Email'));
    if ($onboard && strpos($email, '@') === false) $email .= '@gmail.com';
    $salary = $onboard || ($importing && trim((string) ($in['salary'] ?? '')) === '') ? 0 : filter_var($in['salary'] ?? $existing['salary'] ?? '', FILTER_VALIDATE_FLOAT);
    $title = str_in($in + ['title' => $existing['title'] ?? ''], 'title', 120, $importing, 'Position');
    $samePosition = $title === ($existing['title'] ?? '') && $type === ($existing['emp_type'] ?? '');
    if (($existing['status'] ?? 'Active') === 'Active') assert_office_head_position_free($title, $id);
    if (!$importing && $title !== '' && !$samePosition && !isset(employee_position_options()[$type][$title])) {
        fail('Choose a position listed for this employment type.', 422, 'title');
    }
    if ($onboard && $title === '') $title = 'Employee';
    // Department isn't used for now: the saved value is kept as it is (new people get 'Unassigned'),
    // and an import may still fill it in if the CSV has a Department column.
    $department = $onboard ? 'Unassigned' : ($existing['department'] ?? 'Unassigned');
    if (trim((string) ($in['department'] ?? '')) !== '' && ($importing || !$onboard)) {
        $department = one_of(str_in($in, 'department', 60, true, 'Department'), array_merge(DEPARTMENTS, ['Unassigned']), 'Department');
    }
    $manager = array_key_exists('managerId', $in)
        ? int_in($in, 'managerId', false)
        : (isset($existing['manager_id']) ? (int) $existing['manager_id'] : null);
    $f = [
        'first_name' => str_in($in, 'firstName', 80, true, 'First name'),
        'last_name' => str_in($in, 'lastName', 80, true, 'Last name'),
        'email' => $email,
        'phone' => ph_phone(str_in($in, 'phone', 40, false)),
        'title' => $title,
        'department' => $department,
        'location' => str_in($in, 'location', 80, false),
        'emp_type' => $type,
    ];
    // Every employee belongs to this system's office (PSO Misamis Oriental); there is no branch to choose.
    if (!$id) {
        ensure_employee_branch();
        $f['branch'] = system_office();
    }
    $f += [
        'start_date' => date_in($in, 'startDate', !$noStartYet, 'Start date'),
        'salary' => $salary,
        'manager_id' => $manager,
    ];
    if (array_key_exists('biometricId', $in)) {
        ensure_biometrics();
        $bio = str_in($in, 'biometricId', 30, false, 'Biometric ID');
        if ($bio !== '' && !preg_match('/^[A-Za-z0-9_-]+$/', $bio)) fail('Biometric ID uses letters, numbers, dashes or underscores — the user number shown on the biometric device.', 422, 'biometricId');
        $f['biometric_id'] = $bio === '' ? null : normalize_biometric_id($bio);
        if ($f['biometric_id'] !== null && q('SELECT id FROM employees WHERE biometric_id = ? AND id <> ?', [$f['biometric_id'], $id ?? 0])->fetchColumn()) {
            fail('Another employee already has that biometric ID.', 422, 'biometricId');
        }
    }
    if (array_key_exists('salaryGrade', $in)) {
        ensure_salary_grade();
        $grade = trim((string) $in['salaryGrade']);
        if ($grade !== '' && (!ctype_digit($grade) || (int) $grade < 1 || (int) $grade > 33)) fail('Salary grade is a whole number from 1 to 33. Leave it empty if they have none.', 422, 'salaryGrade');
        $f['salary_grade'] = $grade === '' ? null : (int) $grade;
    }
    // A new employee, or one whose position changed, gets the new position's grade unless HR typed another one.
    if (!$samePosition) {
        ensure_salary_grade();
        $before = isset($existing['salary_grade']) ? (int) $existing['salary_grade'] : null;
        $asked = $f['salary_grade'] ?? null;
        if ($asked === null || $asked === $before) $f['salary_grade'] = position_salary_grade($title);
    }
    if ($noEmailYet && $email === '') $f['email'] = null; // added later in Employment & sign-in
    elseif (strlen($email) > 160 || !filter_var($email, FILTER_VALIDATE_EMAIL)) fail('Enter a valid email address, like name@company.com.', 422, 'email');
    $minimumSalary = 0; // 0 means not entered yet
    if ($salary === false || $salary < $minimumSalary || $salary > 10000000) {
        fail('Annual salary must be between ' . $minimumSalary . ' and 10,000,000.', 422, 'salary');
    }
    $dupe = $f['email'] === null ? false : q('SELECT id FROM employees WHERE email = ? AND id <> ?', [$f['email'], $id ?? 0])->fetchColumn();
    if ($dupe) fail('Another employee already uses that email address.', 422, 'email');
    if ($f['manager_id'] !== null) {
        if ($id !== null && $f['manager_id'] === $id) fail('An employee cannot be their own manager.');
        employee_exists($f['manager_id']);
    }
    if (!$importing && strlen($type) > 20) ensure_employee_type_capacity();
    if ($onboard) {
        require_once __DIR__ . '/employee-onboarding.php';
        ensure_employee_onboarding_mail();
        ensure_account_columns();
    }
    // The employee and their sign-in change together: if the login part fails, nothing is saved.
    $ownTx = !db()->inTransaction();
    if ($ownTx) db()->beginTransaction();
    try {
        [$id, $changed] = employee_save_rows($id, $f, $in);
        if ($onboard) provision_employee_login($id, $f);
        elseif (employee_login_changes($id, $in)) $changed = true;
        if ($ownTx) db()->commit();
    } catch (Throwable $e) {
        if ($ownTx && db()->inTransaction()) db()->rollBack();
        throw $e;
    }
    return ['id' => $id, 'changed' => $changed, 'onboarded' => $onboard];
}

function employee_save_rows(?int $id, array $f, array $in): array
{
    if ($id) {
        employee_exists($id);
        $sets = implode(', ', array_map(function ($k) { return "$k = ?"; }, array_keys($f)));
        $updated = q("UPDATE employees SET $sets WHERE id = ?", array_merge(array_values($f), [$id]));
        $changed = $updated->rowCount() > 0;
    } else {
        $cols = implode(', ', array_keys($f));
        $marks = implode(', ', array_fill(0, count($f), '?'));
        q("INSERT INTO employees ($cols) VALUES ($marks)", array_values($f));
        $id = (int) db()->lastInsertId();
        $candId = int_in($in, 'fromCandidate', false);
        if ($candId) q('UPDATE candidates SET employee_id = ? WHERE id = ?', [$id, $candId]);
        $changed = true;
    }
    return [$id, $changed];
}

/* The "Sign-in access" part of the Add/Edit employee form (HR only):
   loginUsername + loginPassword give a login (or rename / reset one), removeAccess deletes it.
   Returns true when anything about the login changed. */
function employee_login_changes(int $empId, array $in): bool
{
    if (!array_key_exists('loginUsername', $in) && !array_key_exists('loginPassword', $in) && empty($in['removeAccess'])) return false;
    ensure_account_columns();
    $account = q("SELECT id, username FROM users WHERE employee_id = ? AND account_role = 'employee'", [$empId])->fetch();
    $username = strtolower(trim((string) ($in['loginUsername'] ?? '')));
    $password = (string) ($in['loginPassword'] ?? '');
    // Field names in errors match the form, so the message shows under the right box.
    $relabel = function (callable $step) {
        try { $step(); } catch (ApiError $e) {
            $field = ['username' => 'loginUsername', 'password' => 'loginPassword'][$e->field ?? ''] ?? $e->field;
            fail($e->getMessage(), $e->status, $field);
        }
    };
    if (!empty($in['removeAccess'])) {
        if (!$account) return false;
        act_account_remove(['empId' => $empId]);
        return true;
    }
    if (!$account) {
        if ($username === '' && $password === '') return false; // no login wanted
        if ($username === '') fail('Add a username to give sign-in access, or clear the temporary password.', 422, 'loginUsername');
        if ($password === '') fail('Set a temporary password for the new login (at least 8 characters).', 422, 'loginPassword');
        $relabel(function () use ($empId, $username, $password) { act_account_create(['empId' => $empId, 'username' => $username, 'password' => $password]); });
        return true;
    }
    $changed = false;
    if ($username === '') fail('Usernames can’t be blank. To stop this person signing in, tick “Remove sign-in access”.', 422, 'loginUsername');
    if ($username !== $account['username']) {
        if (!preg_match('/^[a-z0-9._-]{3,60}$/', $username)) fail('Usernames use 3–60 letters, numbers, dots, dashes or underscores.', 422, 'loginUsername');
        if (q('SELECT id FROM users WHERE username = ? AND id <> ?', [$username, $account['id']])->fetch()) fail('That username is already taken. Choose another.', 422, 'loginUsername');
        q('UPDATE users SET username = ? WHERE id = ?', [$username, $account['id']]);
        $changed = true;
    }
    if ($password !== '') {
        $relabel(function () use ($empId, $password) { act_account_password(['empId' => $empId, 'password' => $password]); });
        $changed = true;
    }
    return $changed;
}

/* Employees from the Excel template (api/lib/employee-template.php) or a CSV with the same headings: [rows, headers],
   each row [row number => values in heading order]. Excel dates and numbers become text the employee form takes. */
function employee_import_rows(string $tmp): array
{
    $head = (string) file_get_contents($tmp, false, null, 0, 4);
    if (strpos($head, "PK\x03\x04") === 0) { // .xlsx: the first sheet, from the row with the headings
        $sheets = xlsx_sheets($tmp);
        $rows = $sheets['Employees'] ?? reset($sheets) ?: [];
        $headerRow = null;
        foreach ($rows as $r => $cells) {
            foreach ($cells as $text) if (preg_replace('/[^a-z]/', '', strtolower($text)) === 'firstname') { $headerRow = $r; break 2; }
        }
        if ($headerRow === null) fail('The workbook has no “First name” heading. Use the Excel template.', 422, 'employeeCsv');
        $width = max(array_keys($rows[$headerRow]));
        $headers = [];
        for ($c = 1; $c <= $width; $c++) $headers[] = $rows[$headerRow][$c] ?? '';
        $kind = [];
        foreach ($headers as $i => $h) $kind[$i] = preg_replace('/[^a-z]/', '', strtolower($h));
        $records = [];
        foreach ($rows as $r => $cells) {
            if ($r <= $headerRow) continue;
            $values = [];
            for ($c = 1; $c <= $width; $c++) {
                $v = (string) ($cells[$c] ?? '');
                if (in_array($kind[$c - 1], ['startdate', 'enddate'], true) && $v !== '') $v = leave_import_date($v) ?? $v;
                if (in_array($kind[$c - 1], ['annualsalary', 'salary'], true) && is_numeric($v)) $v = (string) round((float) $v, 2);
                $values[] = $v;
            }
            $records[$r] = $values;
        }
        return [$records, $headers];
    }
    $handle = fopen($tmp, 'r');
    if (!$handle) fail('The uploaded file could not be read.', 422, 'employeeCsv');
    $headers = fgetcsv($handle, 0, ',', '"', '');
    if (!$headers) { fclose($handle); fail('The file is empty.', 422, 'employeeCsv'); }
    $records = [];
    $row = 1;
    while (($values = fgetcsv($handle, 0, ',', '"', '')) !== false) {
        $row++;
        if (count($values) > count($headers)) { fclose($handle); fail("Row $row has more values than the headings.", 422, 'employeeCsv'); }
        $records[$row] = $values;
    }
    fclose($handle);
    return [$records, $headers];
}

function act_employee_import(array $file): array
{
    $code = $file['error'] ?? UPLOAD_ERR_NO_FILE;
    if ($code !== UPLOAD_ERR_OK) fail($code === UPLOAD_ERR_INI_SIZE ? 'The file exceeds the server upload limit.' : 'Choose the filled-in Excel template (.xlsx).', 422, 'employeeCsv');
    if (($file['size'] ?? 0) > 2 * 1024 * 1024) fail('Choose a file smaller than 2 MB.', 422, 'employeeCsv');
    $tmp = $file['tmp_name'] ?? '';
    if (!is_uploaded_file($tmp)) fail('The uploaded file could not be verified.', 422, 'employeeCsv');
    [$records, $headers] = employee_import_rows($tmp);
    $aliases = [
        'id' => 'id', 'firstname' => 'firstName', 'lastname' => 'lastName', 'email' => 'email', 'phone' => 'phone',
        'jobtitle' => 'title', 'title' => 'title', 'position' => 'title', 'department' => 'department', 'type' => 'type',
        'employmenttype' => 'type', 'startdate' => 'startDate', 'enddate' => 'endDate', 'status' => 'status',
    ]; // salary (kept by the accounting office) and location aren't taken from the file
    $columns = [];
    foreach ($headers as $index => $header) {
        $key = preg_replace('/[^a-z0-9]/', '', strtolower(trim((string) $header, " \t\n\r\0\x0B\xEF\xBB\xBF")));
        if (isset($aliases[$key])) $columns[$aliases[$key]] = $index;
    }
    foreach (['firstName', 'lastName', 'title'] as $required) {
        if (!isset($columns[$required])) fail('The file has no "' . ['firstName' => 'First name', 'lastName' => 'Last name', 'title' => 'Position'][$required] . '" column. Use the Excel template.', 422, 'employeeCsv');
    }
    $current = null; // the row being saved, for the error message
    $count = 0;
    // Only people not on record yet are added, so an exported directory can be imported back with new rows added to it.
    // A row is someone on record when its ID is theirs, or its email, or its first and last name together (any status).
    $nameKey = function (string $first, string $last): string { return mb_strtolower(preg_replace('/\s+/u', ' ', trim($first)) . '|' . preg_replace('/\s+/u', ' ', trim($last)), 'UTF-8'); };
    $knownIds = $knownEmails = $knownNames = [];
    foreach (q('SELECT id, email, first_name, last_name FROM employees')->fetchAll() as $e) {
        $knownIds[(int) $e['id']] = true;
        if (trim((string) $e['email']) !== '') $knownEmails[strtolower(trim((string) $e['email']))] = true;
        $knownNames[$nameKey((string) $e['first_name'], (string) $e['last_name'])] = true;
    }
    $skipped = 0;
    ensure_employee_type_capacity();
    ensure_employee_email_optional();
    ensure_employee_start_optional();
    db()->beginTransaction();
    try {
        foreach ($records as $row => $values) {
            if ($values === [null] || !array_filter($values, function ($value) { return trim((string) $value) !== ''; })) continue;
            $current = $row;
            if ($count >= 500) fail('An import can contain at most 500 employees.', 422, 'employeeCsv');
            $value = function ($key) use ($columns, $values) { return isset($columns[$key]) ? trim((string) ($values[$columns[$key]] ?? '')) : ''; };
            $email = strtolower($value('email'));
            $name = $nameKey($value('firstName'), $value('lastName'));
            if ((ctype_digit($value('id')) && isset($knownIds[(int) $value('id')])) || ($email !== '' && isset($knownEmails[$email])) || isset($knownNames[$name])) {
                $skipped++;
                continue;
            }
            $result = save_employee([
                'firstName' => $value('firstName'), 'lastName' => $value('lastName'), 'email' => $value('email'),
                'phone' => $value('phone'), 'title' => $value('title'), 'department' => $value('department'),
                'type' => $value('type'), 'location' => $value('location'), 'startDate' => $value('startDate'), 'salary' => $value('salary'),
            ], true);
            $status = $value('status') ?: 'Active';
            if ($status !== 'Active' || $value('endDate') !== '') act_employee_status(['id' => $result['id'], 'status' => $status, 'endDate' => $value('endDate')]);
            $knownIds[(int) $result['id']] = true; // a row repeated further down the file isn't added twice
            if ($email !== '') $knownEmails[$email] = true;
            $knownNames[$name] = true;
            $count++;
        }
        $current = null;
        if (!$count && !$skipped) fail('The file has no employee rows. Fill in the template from row 2.', 422, 'employeeCsv');
        db()->commit();
    } catch (ApiError $e) {
        if (db()->inTransaction()) db()->rollBack();
        fail(($current !== null ? "Row $current: " : '') . $e->getMessage() . ($current !== null ? ' Nothing was imported.' : ''), $e->status, $e->field);
    } catch (Throwable $e) {
        if (db()->inTransaction()) db()->rollBack();
        throw $e;
    }
    return ['imported' => $count, 'skipped' => $skipped];
}

/* Active or inactive (stored as "Offboarded"). Inactive people can't sign in (current_user, login) but keep all their
   records. Any HR role is removed too, so someone who comes back doesn't get HR access again without being given it. */
function act_employee_status(array $in, array $user = []): array
{
    $id = int_in($in, 'id');
    $employee = employee_exists($id);
    $status = one_of((string) ($in['status'] ?? ''), ['Active', 'Offboarded'], 'Status');
    if ($status === 'Offboarded') {
        $end = date_in($in, 'endDate', true, 'Last working day');
        if ($end > today()) fail('Access ends right away, so the last working day can’t be in the future. Do this on or after that day.', 422, 'endDate');
        if ($employee['start_date'] && $end < $employee['start_date']) fail('The last working day can’t be before their start date.', 422, 'endDate');
        $reason = trim((string) ($in['endReason'] ?? ''));
        if ($reason !== '' && !in_array($reason, EMPLOYEE_END_REASONS, true)) fail('Choose a reason from the list.', 422, 'endReason');
        $access = employee_staff_role($id);
        if ($held = role_blocks_inactive($access['role'] ?? '')) fail($held, 403);
        $ownTransaction = !db()->inTransaction(); // the Excel import already runs in one
        if ($ownTransaction) db()->beginTransaction();
        q("UPDATE employees SET status = 'Offboarded', end_date = ?, end_reason = ? WHERE id = ?", [$end, $reason ?: null, $id]);
        q("UPDATE employees SET manager_id = NULL WHERE manager_id = ?", [$id]);
        q("DELETE FROM leave_requests WHERE emp_id = ? AND status = 'pending'", [$id]);
        if ($access && $access['stored'] !== '') {
            q('UPDATE users SET staff_role = NULL, staff_role_until = NULL WHERE id = ?', [$access['userId']]);
            record_role_change($access['userId'], $access['stored'], null, null, (int) ($user['id'] ?? 0));
        }
        if ($access) q("UPDATE role_transfer_requests SET status = 'cancelled', decided_by = ?, decided_at = NOW()
            WHERE status = 'pending' AND (from_user_id = ? OR to_user_id = ?)", [$user['id'] ?? null, $access['userId'], $access['userId']]);
        if ($ownTransaction) db()->commit();
    } else {
        assert_office_head_position_free((string) q('SELECT title FROM employees WHERE id = ?', [$id])->fetchColumn(), $id);
        q("UPDATE employees SET status = 'Active', end_date = NULL, end_reason = NULL WHERE id = ?", [$id]);
    }
    return [];
}

function act_employee_delete(array $in): array
{
    $id = int_in($in, 'id');
    employee_exists($id);
    q('DELETE FROM employees WHERE id = ?', [$id]);
    return [];
}

/* ---------- Time off ---------- */
/* Working days a request will use (leave_days_count): weekends, holidays and no-work days are free; ½ for a half day. */
function leave_request_days(string $start, string $end, string $dayLength): float
{
    if ($dayLength === 'full') return leave_days_count($start, $end);
    if ($start !== $end) fail('A half day must start and end on the same date.', 422, 'dayLength');
    $days = leave_days_count($start, $end, $dayLength);
    if ($days == 0) {
        $off = dtr_day_off($start);
        $half = dtr_half_off($start);
        if ((int) date('N', strtotime($start)) >= 6) fail('That date is a weekend. Pick a weekday.', 422, 'start');
        fail('No leave is needed then. ' . ($off ? dtr_day_off_text($off['kind'], $off['name']) : NO_WORK_LABELS[$half['part']] . ': ' . $half['name']) . '.', 422, 'start');
    }
    return $days;
}

/* What an employee left out of 6.B or 6.D of their leave form: [message, field], or null when nothing is missing.
   The page checks the same before sending (views/pages/request-leave.php). HR filing for someone isn't held to it. */
function leave_form_missing(array $in): ?array
{
    $type = (string) ($in['type'] ?? '');
    $detail = (string) ($in['detail'] ?? '');
    $choices = array_filter(LEAVE_DETAILS, function ($d) use ($type) { return in_array($type, $d[1], true); });
    if ($choices && $detail === '') return ['Tick one of the choices for ' . $type . ' in 6.B Details of leave.', 'detail'];
    if (isset(LEAVE_DETAILS_SPECIFY[$detail]) && trim((string) ($in['detailText'] ?? '')) === '') return ['Write ' . LEAVE_DETAILS_SPECIFY[$detail] . ' in 6.B Details of leave.', 'detailText'];
    if (!in_array($type, [LEAVE_CDO, LEAVE_CTO], true) && !in_array($in['commutation'] ?? '', ['not', 'requested'], true)) return ['Tick Not Requested or Requested in 6.D Commutation.', 'commutation'];
    return null;
}

/* $attachment comes only from leave_attachment_upload() (a real uploaded file), never from form fields. */
function act_leave_create(array $in, array $user = [], ?array $attachment = null): array
{
    ensure_leave_extras();
    $emp = employee_exists(int_in($in, 'empId'));
    if ($emp['status'] !== 'Active') fail('Time off can only be requested for active employees.');
    $type = one_of((string) ($in['type'] ?? ''), LEAVE_TYPES, 'Leave type');
    $start = date_in($in, 'start', true, 'First day');
    $end = date_in($in, 'end', true, 'Last day');
    if ($end < $start) fail('The last day must be on or after the first day.', 422, 'end');
    $dayLength = one_of((string) ($in['dayLength'] ?? 'full'), ['full', 'am', 'pm'], 'Day length');
    $days = leave_request_days($start, $end, $dayLength);
    if ($days == 0) fail('No leave is needed on those dates: they’re weekends, holidays or no-work days. Pick at least one working day.');
    // For the printed leave form (optional): where the leave is spent, or in hospital / out patient.
    $detail = (string) ($in['detail'] ?? '');
    if ($detail !== '' && !in_array($type, LEAVE_DETAILS[$detail][1] ?? [], true)) fail('That detail doesn’t go with ' . strtolower($type) . '. Choose another, or leave it as not specified.', 422, 'detail');
    $detailText = $detail === '' || LEAVE_DETAILS[$detail][2] === '' ? '' : str_in($in, 'detailText', 100, false, LEAVE_DETAILS[$detail][2]);
    $commutation = in_array($type, [LEAVE_CDO, LEAVE_CTO], true) ? '' : one_of((string) ($in['commutation'] ?? ''), ['', 'not', 'requested'], 'Commutation');
    $overlap = q("SELECT COUNT(*) FROM leave_requests WHERE emp_id = ? AND status IN ('pending','approved') AND start_date <= ? AND end_date >= ?", [$emp['id'], $end, $start])->fetchColumn();
    if ($overlap) fail('These dates overlap another request for ' . $emp['first_name'] . '.');
    // What's left: the year's allowance, the vacation/sick leave credits earned, or the COC hours valid on the first day
    // (api/lib/leave-credits.php), counting pending requests.
    $rows = leave_rows_for((int) $emp['id']);
    if ($type === LEAVE_CTO) {
        $valid = 0.0;
        foreach (coc_allocation((int) $emp['id'], $rows, date('Y-m-d'), true)['batches'] as $b) if ($b['from'] <= $start && $start <= $b['until']) $valid += $b['left'];
        $need = $days * CTO_HOURS_PER_DAY;
        if ($need > $valid + 0.001) fail($emp['first_name'] . ' has ' . leave_amount($valid, 'hours') . ' of COC valid on ' . date('M j, Y', strtotime($start)) . ' (counting pending CTO); this request needs ' . leave_amount($need, 'hours') . ' (8 a day). HR records COC on the Leave balances tab.');
    } else {
        $b = leave_balance_for(settings(), $rows, (int) $emp['id'], $type, substr($start, 0, 4), date('Y-m-d'));
        $left = $b['allowance'] - $b['used'] - $b['pending'];
        if ($days > $left + 0.0001) fail($emp['first_name'] . ' has ' . leave_amount(max(0, $left)) . " of $type left" . ($b['kind'] === 'earned' ? ' (credits earned to date, ' : ' this year (') . 'counting pending requests); this request needs ' . days_label($days) . '.');
    }
    $status = !empty($in['approveNow']) ? 'approved' : 'pending';
    q('INSERT INTO leave_requests (emp_id,leave_type,start_date,end_date,days,status,reason,created_at,decided_at,day_length,attachment,attachment_name,attachment_type,detail,detail_text,commutation) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
        [$emp['id'], $type, $start, $end, $days, $status, str_in($in, 'reason', 255, false), date('Y-m-d H:i:s'), $status === 'approved' ? date('Y-m-d H:i:s') : null,
         $dayLength, $attachment['bytes'] ?? null, $attachment['name'] ?? null, $attachment['type'] ?? null, $detail, $detailText, $commutation]);
    $id = (int) db()->lastInsertId();
    request_actor_stamp('leave_requests', $id, $user); // the employee, or HR filing for them
    if ($status === 'approved') request_actor_stamp('leave_requests', $id, $user, 'decided_by'); // approved at once
    return ['id' => $id];
}

/* A leave request's supporting document, if this user may open it: HR, or the employee who
   sent it. Nobody else, including supervisors. Returns null when not found or not allowed. */
function leave_attachment_for(array $user, int $leaveId): ?array
{
    ensure_leave_extras();
    $file = q('SELECT emp_id, attachment, attachment_name, attachment_type FROM leave_requests WHERE id = ? AND attachment IS NOT NULL', [$leaveId])->fetch();
    if (!$file) return null;
    if (!is_admin($user) && (int) $file['emp_id'] !== (int) ($user['employeeId'] ?? 0)) return null;
    return $file;
}

const COE_PDF_MAX_MB = 10;
// Besides the period covered, a COE may name one more activity with its own dates ("with training from …").
// "Other" is typed in. Stored as the activity's name, with trainingStart / trainingEnd for its dates.
const COE_ACTIVITIES = ['Training', 'Pre-test', 'Listing', 'Enumeration', 'Data processing', 'Other'];

/* Validates an uploaded PDF, JPG or PNG by its contents. */
function leave_attachment_upload(array $file, string $field = 'attachment', int $maxMegabytes = 5): ?array
{
    $code = $file['error'] ?? UPLOAD_ERR_NO_FILE;
    if ($code === UPLOAD_ERR_NO_FILE) return null;
    if ($code === UPLOAD_ERR_INI_SIZE) fail('That document exceeds the server’s upload limit.', 422, $field);
    if ($code === UPLOAD_ERR_FORM_SIZE || ($file['size'] ?? 0) > $maxMegabytes * 1024 * 1024) {
        fail("That document is too large. Attach a file up to $maxMegabytes MB.", 422, $field);
    }
    if ($code !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'] ?? '')) fail('The document could not be uploaded. Try again.', 422, $field);
    $bytes = (string) file_get_contents($file['tmp_name']);
    $type = strncmp($bytes, '%PDF', 4) === 0 ? 'application/pdf'
        : (strncmp($bytes, "\xFF\xD8\xFF", 3) === 0 ? 'image/jpeg'
        : (strncmp($bytes, "\x89PNG\r\n\x1A\n", 8) === 0 ? 'image/png' : null));
    if ($type === null) fail('Attach a PDF, JPG or PNG file (for example a medical certificate).', 422, $field);
    $name = preg_replace('/[^A-Za-z0-9._ -]/', '_', basename((string) ($file['name'] ?? 'document')));
    return ['bytes' => $bytes, 'type' => $type, 'name' => mb_substr($name !== '' ? $name : 'document', 0, 160)];
}

function act_leave_decide(array $in, array $user = []): array
{
    $id = int_in($in, 'id');
    $status = one_of((string) ($in['status'] ?? ''), ['approved', 'rejected'], 'Decision');
    $l = q('SELECT status FROM leave_requests WHERE id = ?', [$id])->fetch();
    if (!$l) fail('That request no longer exists.', 404);
    if ($l['status'] !== 'pending') fail('This request was already ' . $l['status'] . '.');
    // Declining needs a reason: the employee sees it, and it prints under 7.B and 7.D of the leave form.
    $note = $status === 'rejected' ? str_in($in, 'note', 255, true, 'The reason for declining') : '';
    q('UPDATE leave_requests SET status = ?, decided_at = NOW(), decision_note = ? WHERE id = ?', [$status, $note, $id]);
    request_actor_stamp('leave_requests', $id, $user, 'decided_by');
    return [];
}

function act_leave_cancel(array $in, array $user = []): array
{
    $id = int_in($in, 'id');
    $l = q('SELECT status, end_date FROM leave_requests WHERE id = ?', [$id])->fetch();
    if (!$l) fail('That request no longer exists.', 404);
    if (!in_array($l['status'], ['pending', 'approved'], true)) fail('This request was already ' . ($l['status'] === 'rejected' ? 'declined' : $l['status']) . '.');
    if ($l['status'] === 'approved' && $l['end_date'] < today()) fail('Past time off cannot be cancelled.');
    // Kept, marked cancelled, with the reason: it stays in the records and frees the days it held.
    $note = str_in($in, 'note', 255, true, 'The reason for cancelling');
    q("UPDATE leave_requests SET status = 'cancelled', decided_at = NOW(), decision_note = ? WHERE id = ?", [$note, $id]);
    request_actor_stamp('leave_requests', $id, $user, 'decided_by'); // who cancelled it
    return [];
}

function act_coe_request(array $in, array $user = []): array
{
    ensure_employee_requests_table();
    $employee = employee_exists(int_in($in, 'empId'));
    if ($employee['status'] !== 'Active') fail('Requests can only be submitted for active employees.');
    $values = coe_request_values($in, $employee);
    q("INSERT INTO employee_requests (emp_id, request_type, status, purpose, destination, start_date, end_date, details)
       VALUES (?, 'coe', 'submitted', ?, ?, ?, ?, ?)", array_merge([$employee['id']], $values));
    $id = (int) db()->lastInsertId();
    request_actor_stamp('employee_requests', $id, $user);
    return ['id' => $id];
}

function act_coe_update(array $in, array $user): array
{
    if (!is_admin($user)) fail('Only administrators can correct COE requests.', 403);
    $id = int_in($in, 'requestId');
    $request = q("SELECT emp_id, details FROM employee_requests WHERE id = ? AND request_type = 'coe'", [$id])->fetch();
    if (!$request) fail('That COE request no longer exists.', 404);
    $values = coe_request_values($in, employee_exists((int) $request['emp_id']), json_decode((string) $request['details'], true) ?: []);
    $updated = q("UPDATE employee_requests SET purpose=?, destination=?, start_date=?, end_date=?, details=?
                  WHERE id=? AND request_type='coe'", array_merge($values, [$id]));
    if (!$updated->rowCount() && !q("SELECT 1 FROM employee_requests WHERE id=? AND request_type='coe'", [$id])->fetchColumn()) {
        fail('That COE request no longer exists.', 404);
    }
    return [];
}

/* COE focal persons: every active employee at salary grade 11 and above (COE_FOCAL_MIN_GRADE), with no role to
   assign. They check that a COE request's details are right, correct them if needed, and verify it; HR sends the
   certificate only after that. Their own requests are verified by another focal person. */
function coe_focal_grade(array $user): int
{
    $empId = (int) ($user['selfEmployeeId'] ?? 0); // their own record, in the HR or Personal workspace
    if (!$empId) return 0;
    ensure_salary_grade();
    return (int) q("SELECT salary_grade FROM employees WHERE id = ? AND status = 'Active'", [$empId])->fetchColumn();
}

function is_coe_focal(array $user): bool
{
    return coe_focal_grade($user) >= COE_FOCAL_MIN_GRADE;
}

/* Why a COE request that isn't verified can't be printed, scanned or sent yet, for HR's COE pages. */
function coe_unverified_reason(int $requesterId): string
{
    ensure_salary_grade();
    $focal = q("SELECT 1 FROM employees e JOIN users u ON u.employee_id = e.id WHERE e.status = 'Active' AND e.salary_grade >= ? AND e.id <> ? LIMIT 1", [COE_FOCAL_MIN_GRADE, $requesterId])->fetchColumn();
    return $focal
        ? 'A focal person (salary grade ' . COE_FOCAL_MIN_GRADE . ' and above) has to verify this request before the certificate can be printed, scanned or sent.'
        : 'This request has to be verified first, but nobody can do it yet: no other active employee with a login has a salary grade of ' . COE_FOCAL_MIN_GRADE
            . ' or above on record. Set it in Personal Data Sheet → the employee → Employment & access.';
}

/* COE requests waiting for a focal person: not verified, not sent, and not the focal person's own. */
function coe_requests_to_verify(array $user): array
{
    ensure_coe_verification();
    ensure_request_actors();
    return array_map(function ($r) { return $r + ['filedBy' => request_actor_label($r['filed_by_name'], $r['filed_by_role'])]; },
        q("SELECT r.id, r.emp_id AS empId, r.purpose, r.destination, r.details, r.start_date AS start, r.end_date AS end, r.created_at AS createdAt,
                  r.filed_by_name, r.filed_by_role, e.first_name AS firstName, e.last_name AS lastName, e.title, e.emp_type AS type, e.phone
           FROM employee_requests r JOIN employees e ON e.id = r.emp_id
           WHERE r.request_type = 'coe' AND r.coe_document_id IS NULL AND r.coe_verified_at IS NULL AND r.emp_id <> ?
           ORDER BY r.created_at, r.id", [(int) ($user['selfEmployeeId'] ?? 0)])->fetchAll());
}

/* A COE request's saved details as the COE form's values, with its id. $post: as the form posts them, where an
   activity not on the list is "Other" with its name in activityOther. */
function coe_verify_values(array $request, bool $post = false): array
{
    $details = json_decode((string) $request['details'], true) ?: [];
    $activity = coe_activity_name($details);
    if ($post && $activity !== '' && !in_array($activity, COE_ACTIVITIES, true)) return ['activity' => 'Other', 'activityOther' => $activity] + coe_verify_values($request);
    return [
        'requestId' => $request['id'],
        'position' => $details['position'] ?? '',
        'project' => $request['purpose'],
        'area' => $request['destination'],
        'activity' => coe_activity_name($details),
        'trainingStart' => $details['trainingStart'] ?? $details['training'] ?? '',
        'trainingEnd' => $details['trainingEnd'] ?? $details['training'] ?? '',
        'start' => $request['start'],
        'end' => $request['end'] ?? $request['start'],
    ];
}

function act_coe_verify(array $in, array $user): array
{
    if (!is_coe_focal($user)) fail('Only focal persons (salary grade ' . COE_FOCAL_MIN_GRADE . ' and above) can verify COE requests.', 403);
    ensure_coe_verification();
    $id = int_in($in, 'requestId');
    $request = q("SELECT id, emp_id, purpose, destination, start_date AS start, end_date AS end, details, coe_document_id, coe_verified_at FROM employee_requests WHERE id = ? AND request_type = 'coe'", [$id])->fetch();
    if (!$request) fail('That COE request no longer exists.', 404);
    if (document_view_only($user) !== '') $in = coe_verify_values($request, true); // they verify it as it is, without corrections
    if ((int) $request['emp_id'] === (int) $user['selfEmployeeId']) fail('Another focal person verifies your own COE request.', 403);
    if ($request['coe_document_id']) fail('HR already sent this certificate.', 409);
    if ($request['coe_verified_at']) fail('Another focal person already verified this request.', 409);
    // What they checked, with any corrections, is saved with the verification.
    $values = coe_request_values($in, employee_exists((int) $request['emp_id']), json_decode((string) $request['details'], true) ?: []);
    $name = trim((string) ($user['name'] ?? ''));
    $updated = q("UPDATE employee_requests SET purpose=?, destination=?, start_date=?, end_date=?, details=?,
                  coe_verified_at = NOW(), coe_verified_by = ?, coe_verified_name = ?
                  WHERE id = ? AND request_type = 'coe' AND coe_verified_at IS NULL AND coe_document_id IS NULL",
        array_merge($values, [$user['id'], mb_substr($name, 0, 160), $id]));
    if (!$updated->rowCount()) fail('This request was verified or sent in the meantime.', 409);
    return [];
}

/* $saved: the request's saved details when HR or a focal person corrects it. Their name and contact number, as
   the employee sent them, are kept if the PDS or profile no longer has what's needed to rebuild them. */
function coe_request_values(array $in, array $employee, array $saved = []): array
{
    $contact = trim((string) $employee['phone']) ?: trim((string) ($saved['contact'] ?? ''));
    if ($contact === '') fail('Add your phone number in My profile before requesting a certificate.', 422);

    // MR. or MS. follows the sex at birth in the PDS; nobody picks it.
    $honorific = coe_honorific((int) $employee['id']);
    $name = $honorific !== '' ? $honorific . ' ' . mb_strtoupper($employee['first_name'] . ' ' . $employee['last_name'], 'UTF-8') : trim((string) ($saved['name'] ?? ''));
    if ($name === '') fail('Set the sex at birth in the Personal Data Sheet first. It decides MR. or MS. on the certificate.', 422);
    foreach (['position', 'project', 'area'] as $field) {
        $value = $in[$field] ?? '';
        if (!is_string($value)) fail('Enter a text value for this field.', 422, $field);
        $in[$field] = mb_strtoupper($value, 'UTF-8');
    }
    $position = str_in($in, 'position', 120, true, 'Position');
    $project = str_in($in, 'project', 160, true, 'Name of project');
    $area = str_in($in, 'area', 160, true, 'Area of assignment');
    // The other activity, if one is chosen: its name (typed in for "Other") and both its dates.
    $activity = one_of((string) ($in['activity'] ?? ''), array_merge([''], COE_ACTIVITIES), 'Activity');
    if ($activity === 'Other') $activity = str_in($in, 'activityOther', 60, true, 'The other activity');
    $trainingStart = $activity !== '' ? date_in($in, 'trainingStart', true, 'Activity start date') : null;
    $trainingEnd = $activity !== '' ? date_in($in, 'trainingEnd', true, 'Activity end date') : null;
    if ($trainingStart !== null && $trainingEnd < $trainingStart) {
        fail('The activity’s end date must be on or after its start date.', 422, 'trainingEnd');
    }
    $start = date_in($in, 'start', true, 'Period start');
    $end = date_in($in, 'end', true, 'Period end');
    if ($end < $start) fail('Period end must be on or after period start.', 422, 'end');

    $details = json_encode([
        'name' => $name,
        'contact' => $contact,
        'position' => $position,
        'activity' => $activity,
        'trainingStart' => $trainingStart,
        'trainingEnd' => $trainingEnd,
    ], JSON_UNESCAPED_UNICODE);
    if (!is_string($details) || mb_strlen($details) > 1000) fail('The request details are too long. Shorten the position field.');
    return [$project, $area, $start, $end, $details];
}

function act_employee_request_create(array $in, array $user = []): array
{
    ensure_employee_requests_table();
    $employee = employee_exists(int_in($in, 'empId'));
    if ($employee['status'] !== 'Active') fail('Requests can only be submitted for active employees.');
    $type = one_of((string) ($in['type'] ?? ''), ['special_order', 'travel_order', 'employment_memo'], 'Request type');
    $purpose = str_in($in, 'purpose', 160, true, $type === 'special_order' ? 'Order subject' : 'Travel purpose');
    $start = date_in($in, 'start', true, $type === 'special_order' ? 'Effective date' : 'Departure date');
    $end = null;
    $destination = '';
    if ($type === 'travel_order') {
        $destination = str_in($in, 'destination', 160, true, 'Destination');
        $end = date_in($in, 'end', true, 'Return date');
        if ($end < $start) fail('Return date must be on or after departure date.', 422, 'end');
    } else {
        // Special Orders and Employment Memos may run several days (end date optional);
        // a Special Order may also name its venue.
        if ($type === 'special_order') $destination = str_in($in, 'destination', 160, false, 'Venue');
        $end = date_in($in, 'end', false, 'End date');
        if ($end !== null && $end < $start) fail('End date must be on or after the start date.', 422, 'end');
        if ($end === $start) $end = null;
    }
    $details = str_in($in, 'details', 1000, false);
    if ($type === 'special_order') {
        ensure_special_orders();
        if (!special_order_type_allowed($employee)) fail('Only ' . special_order_types_text() . ' employees can request a Special Order.');
        $draft = special_order_request_draft($in, $purpose, $destination, $start, $end, $employee);
        q('INSERT INTO employee_requests (emp_id, request_type, purpose, destination, start_date, end_date, details,
             so_number, so_office, so_body, so_meta, signatory_name, signatory_title)
           VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$employee['id'], $type, $purpose, $destination, $start, $end, $details, null, $draft['office'], $draft['body'],
             json_encode($draft['meta'], JSON_UNESCAPED_UNICODE), $draft['signatoryName'], $draft['signatoryTitle']]);
        $id = (int) db()->lastInsertId();
        request_actor_stamp('employee_requests', $id, $user);
        special_order_record_revision($id, $user, 'request'); // the SO's history starts with what the employee asked for
        return ['id' => $id];
    } else {
        q('INSERT INTO employee_requests (emp_id, request_type, purpose, destination, start_date, end_date, details) VALUES (?,?,?,?,?,?,?)',
            [$employee['id'], $type, $purpose, $destination, $start, $end, $details]);
    }
    $id = (int) db()->lastInsertId();
    request_actor_stamp('employee_requests', $id, $user);
    return ['id' => $id];
}

function act_employee_request_decide(array $in, array $user): array
{
    ensure_employee_requests_table();
    $id = int_in($in, 'id');
    $status = one_of((string) ($in['status'] ?? ''), ['approved', 'rejected'], 'Decision');
    ensure_special_orders();
    $request = q('SELECT emp_id, request_type, status, generated_at, so_group_id FROM employee_requests WHERE id = ?', [$id])->fetch();
    if (!$request) fail('That request no longer exists.', 404);
    if ($request['request_type'] === 'special_order' && !$request['so_group_id'] && !$request['generated_at']) fail(SO_UNSENT_REASON, 409);
    if ($request['request_type'] === 'coe') {
        fail('Certificate of Employment requests do not require approval or decline.', 403);
    }
    if ($request['status'] !== 'pending') fail('This request was already ' . $request['status'] . '.');
    $reviewerId = int_in($in, 'reviewerId', false);
    $reviewerRole = $reviewerId === null ? 'hr_admin' : 'supervisor';
    if ($reviewerId !== null) {
        $employee = employee_exists((int) $request['emp_id']);
        if ((int) $employee['manager_id'] !== $reviewerId) fail('Only the employee’s direct supervisor can decide this request.', 403);
    }
    $updated = q('UPDATE employee_requests SET status=?, decision_role=?, decided_by_user_id=?, decided_by_employee_id=?, decided_at=NOW() WHERE id=? AND status="pending"',
        [$status, $reviewerRole, $reviewerId === null ? $user['id'] : null, $reviewerId, $id]);
    if (!$updated->rowCount()) fail('This request was already decided.', 409);
    // Declining a Special Order declines it for everyone on it.
    if ($request['request_type'] === 'special_order' && $status === 'rejected') {
        q("UPDATE employee_requests SET status='rejected', decision_role=?, decided_by_user_id=?, decided_by_employee_id=?, decided_at=NOW() WHERE so_group_id=?",
            [$reviewerRole, $reviewerId === null ? $user['id'] : null, $reviewerId, $id]);
    }
    return [];
}

function act_employee_request_cancel(array $in): array
{
    ensure_employee_requests_table();
    $id = int_in($in, 'id');
    $employeeId = int_in($in, 'empId');
    ensure_special_orders();
    $so = q('SELECT so_group_id, so_reviewed_at FROM employee_requests WHERE id=? AND emp_id=?', [$id, $employeeId])->fetch();
    if ($so && $so['so_group_id']) fail('Someone else requested this Special Order. Ask them to take you off it.', 409);
    if ($so && $so['so_reviewed_at']) fail('The Secretary already approved this Special Order for printing, so it can no longer be cancelled here. Ask the Secretary.', 409);
    $deleted = q("DELETE FROM employee_requests WHERE id=? AND emp_id=?
                  AND (status='pending' OR (request_type='coe' AND status='submitted'))
                  AND (request_type <> 'coe' OR coe_document_id IS NULL)", [$id, $employeeId]);
    if (!$deleted->rowCount()) {
        if (!q('SELECT 1 FROM employee_requests WHERE id=? AND emp_id=?', [$id, $employeeId])->fetchColumn()) {
            fail('That request no longer exists.', 404);
        }
        fail('This request can no longer be canceled.', 409);
    }
    // The people on a cancelled Special Order: rows added for them go too, a request of their own stands alone again.
    q('DELETE FROM employee_requests WHERE so_group_id=? AND so_added_by_hr=1', [$id]);
    q("UPDATE employee_requests SET so_group_id=NULL, so_accommodation=NULL, so_travel_time=NULL, status='pending', decided_at=NULL WHERE so_group_id=?", [$id]);
    return [];
}

/* ---------- Attendance ---------- */
function act_attendance_set(array $in): array
{
    $date = date_in($in, 'date');
    if ($date < today()) fail('Past attendance records are read-only.', 422, 'date');
    $emp = employee_exists(int_in($in, 'empId'));
    $status = (string) ($in['status'] ?? '');
    if ($status === '') {
        q('DELETE FROM attendance WHERE work_date = ? AND emp_id = ?', [$date, $emp['id']]);
        return [];
    }
    one_of($status, ATT_STATUSES, 'Attendance status');
    $tin = $status === 'away' ? null : time_in($in, 'in');
    $tout = $status === 'away' ? null : time_in($in, 'out');
    if ($tin && $tout && $tout <= $tin) fail('Clock-out must be later than clock-in.');
    q('INSERT INTO attendance (work_date, emp_id, status, time_in, time_out) VALUES (?,?,?,?,?)
       ON DUPLICATE KEY UPDATE status = VALUES(status), time_in = VALUES(time_in), time_out = VALUES(time_out)',
        [$date, $emp['id'], $status, $tin, $tout]);
    return [];
}

function act_attendance_fill(array $in): array
{
    $date = date_in($in, 'date');
    if ($date < today()) fail('Past attendance records are read-only.', 422, 'date');
    $n = q("INSERT IGNORE INTO attendance (work_date, emp_id, status, time_in, time_out)
            SELECT ?, e.id, 'office', '09:00', NULL FROM employees e
            WHERE e.status = 'Active' AND (e.start_date IS NULL OR e.start_date <= ?)
              AND NOT EXISTS (SELECT 1 FROM leave_requests l WHERE l.emp_id = e.id AND l.status = 'approved' AND l.start_date <= ? AND l.end_date >= ?)",
        [$date, $date, $date, $date])->rowCount();
    return ['count' => $n];
}

function act_attendance_import(array $file): array
{
    $code = $file['error'] ?? UPLOAD_ERR_NO_FILE;
    if ($code !== UPLOAD_ERR_OK) fail($code === UPLOAD_ERR_INI_SIZE ? 'The CSV exceeds the server upload limit.' : 'Choose a valid CSV file.', 422, 'attendanceCsv');
    if (($file['size'] ?? 0) > 2 * 1024 * 1024) fail('Choose a CSV file smaller than 2 MB.', 422, 'attendanceCsv');
    $tmp = $file['tmp_name'] ?? '';
    if (!is_uploaded_file($tmp)) fail('The uploaded CSV could not be verified.', 422, 'attendanceCsv');
    $handle = fopen($tmp, 'r');
    if (!$handle) fail('The uploaded CSV could not be read.', 422, 'attendanceCsv');
    $headers = fgetcsv($handle, 0, ',', '"', '');
    if (!$headers) { fclose($handle); fail('The CSV is empty.', 422, 'attendanceCsv'); }
    $aliases = ['date'=>'date', 'workdate'=>'date', 'employee'=>'name', 'employeename'=>'name', 'email'=>'email', 'employeeemail'=>'email',
        'department'=>'department', 'status'=>'status', 'clockin'=>'in', 'timein'=>'in', 'clockout'=>'out', 'timeout'=>'out'];
    $columns = [];
    foreach ($headers as $index => $header) {
        $key = preg_replace('/[^a-z0-9]/', '', strtolower(trim((string) $header, " \t\n\r\0\x0B\xEF\xBB\xBF")));
        if (isset($aliases[$key])) $columns[$aliases[$key]] = $index;
    }
    foreach (['date', 'status', 'in', 'out'] as $required) {
        if (!isset($columns[$required])) { fclose($handle); fail('The CSV is missing required column "' . $required . '".', 422, 'attendanceCsv'); }
    }
    if (!isset($columns['email']) && !isset($columns['name'])) { fclose($handle); fail('Include employee email or employee name.', 422, 'attendanceCsv'); }
    $employees = q('SELECT id, first_name, last_name, email, department FROM employees')->fetchAll();
    $byEmail = [];
    foreach ($employees as $employee) if ((string) $employee['email'] !== '') $byEmail[strtolower($employee['email'])] = $employee; // not everyone has one
    // Excel rewrites what it saves as CSV: 2026-12-21 becomes 12/21/2026, and 08:00 becomes 8:00, 8:00 AM or 8:00:00 AM.
    $asDate = function (string $text): string {
        return preg_match('~^(\d{1,2})/(\d{1,2})/(\d{4})$~', $text, $m) ? sprintf('%04d-%02d-%02d', $m[3], $m[1], $m[2]) : $text;
    };
    $asTime = function (string $text): string {
        if (!preg_match('/^(\d{1,2}):(\d{2})(?::\d{2})?\s*([ap]m)?$/i', $text, $m)) return $text;
        $hour = (int) $m[1];
        if (!empty($m[3])) {
            if ($hour < 1 || $hour > 12) return $text;
            $hour = $hour % 12 + (strtolower($m[3]) === 'pm' ? 12 : 0);
        }
        return sprintf('%02d:%s', $hour, $m[2]);
    };
    $row = 1;
    $count = 0;
    $seen = [];
    db()->beginTransaction();
    try {
        while (($values = fgetcsv($handle, 0, ',', '"', '')) !== false) {
            $row++;
            if ($values === [null] || !array_filter($values, function ($value) { return trim((string) $value) !== ''; })) continue;
            if (count($values) > count($headers)) fail("CSV row $row has more values than the header.", 422, 'attendanceCsv');
            if ($count >= 5000) fail('A CSV import can contain at most 5,000 attendance records.', 422, 'attendanceCsv');
            $value = function ($key) use ($columns, $values) { return isset($columns[$key]) ? trim((string) ($values[$columns[$key]] ?? '')) : ''; };
            $statusText = strtolower($value('status'));
            if ($statusText === '' || $statusText === 'leave' || $statusText === 'on leave') continue;
            $date = date_in(['date' => $asDate($value('date'))], 'date');
            if ($value('email') !== '') {
                $employee = $byEmail[strtolower($value('email'))] ?? null;
                if (!$employee) fail('No employee found for email ' . $value('email') . '.', 422, 'attendanceCsv');
            } else {
                $name = preg_replace('/\s+/', ' ', trim($value('name')));
                $matches = array_values(array_filter($employees, function ($candidate) use ($name, $value) {
                    return strcasecmp($candidate['first_name'] . ' ' . $candidate['last_name'], $name) === 0
                        && ($value('department') === '' || strcasecmp($candidate['department'], $value('department')) === 0);
                }));
                if (count($matches) !== 1) fail(count($matches) ? 'More than one employee matches this name; use Employee email.' : 'No employee found for "' . $name . '".', 422, 'attendanceCsv');
                $employee = $matches[0];
            }
            $statuses = ['office' => 'office', 'in office' => 'office', 'remote' => 'remote', 'away' => 'away'];
            if (!isset($statuses[$statusText])) fail('Status must be office, remote, or away.', 422, 'attendanceCsv');
            $key = $date . ':' . $employee['id'];
            if (isset($seen[$key])) fail('The same employee and date appear more than once.', 422, 'attendanceCsv');
            $seen[$key] = true;
            act_attendance_set(['date' => $date, 'empId' => $employee['id'], 'status' => $statuses[$statusText], 'in' => $asTime($value('in')), 'out' => $asTime($value('out'))]);
            $count++;
        }
        if (!$count) fail('The CSV does not contain any attendance records.', 422, 'attendanceCsv');
        db()->commit();
    } catch (ApiError $e) {
        if (db()->inTransaction()) db()->rollBack();
        fclose($handle);
        fail("CSV row $row: " . $e->getMessage(), $e->status, $e->field);
    } catch (Throwable $e) {
        if (db()->inTransaction()) db()->rollBack();
        fclose($handle);
        throw $e;
    }
    fclose($handle);
    return ['imported' => $count];
}

function act_attendance_clock(array $in): array
{
    $id = int_in($in, 'empId');
    $action = one_of((string) ($in['slot'] ?? ''), ['amIn', 'amOut', 'pmIn', 'pmOut', 'amUndertime', 'pmUndertime', 'otIn', 'otOut'], 'Clock action');
    $slot = ['amUndertime' => 'amOut', 'pmUndertime' => 'pmOut'][$action] ?? $action;
    ensure_biometrics();
    ensure_leave_extras(); // leave_requests.day_length; before the transaction: DDL commits
    sync_assignment_attendance();
    db()->beginTransaction();
    try {
        $employee = q('SELECT status FROM employees WHERE id = ? FOR UPDATE', [$id])->fetchColumn();
        if ($employee !== 'Active') fail('Only active employees can clock in or out.');
        $clock = new DateTimeImmutable();
        $day = $clock->format('Y-m-d');
        $now = $clock->format('H:i');
        $leave = attendance_leave_part($id, $day); // half-day leave: they clock the half they work
        if ($leave === 'full') fail('Clocking in or out is unavailable during approved leave.');
        $record = q('SELECT TIME_FORMAT(time_in, "%H:%i") AS `in`, TIME_FORMAT(time_out, "%H:%i") AS `out`
                     FROM attendance WHERE work_date = ? AND emp_id = ? FOR UPDATE', [$day, $id])->fetch() ?: [];
        $slots = attendance_day_slots($id, $day, $record, false); // which button comes next: as they clocked it
        $settings = settings();
        $window = attendance_clock_windows(
            $slots,
            attendance_day_is_automatic($id, $day),
            $settings['workStart'] ?? '08:00',
            $settings['workEnd'] ?? '17:00',
            $leave
        )[$action] ?? null;
        if ($window === null || $now < $window[0] || $now >= $window[1]) {
            fail('This clock action is unavailable right now. Refresh the page to see your available action.', 409);
        }
        // Keep manual entry times when recording the first web punch of the day.
        if ($record && !attendance_day_punches($id, $day)) {
            foreach (['amIn', 'amOut', 'pmIn', 'pmOut'] as $existingSlot) {
                if (!$slots[$existingSlot]) continue;
                q('INSERT INTO attendance_punches (emp_id, punched_at, source) VALUES (?, ?, ?)',
                    [$id, $day . ' ' . $slots[$existingSlot] . ':00', 'web:' . $existingSlot]);
            }
        }
        q('INSERT INTO attendance_punches (emp_id, punched_at, source) VALUES (?, ?, ?)',
            [$id, $day . ' ' . $now . ':00', 'web:' . $slot]);
        sync_attendance_from_punches($id, $day);
        q("UPDATE attendance SET status = 'office' WHERE emp_id = ? AND work_date = ?", [$id, $day]);
        db()->commit();
    } catch (Throwable $e) {
        if (db()->inTransaction()) db()->rollBack();
        throw $e;
    }
    return [];
}

/* ---------- Schedule ---------- */
function act_event_save(array $in, array $user = []): array
{
    $id = int_in($in, 'id', false);
    $part = one_of((string) ($in['noWork'] ?? ''), array_merge([''], NO_WORK_PARTS), 'No work');
    $noWork = (int) array_search($part, NO_WORK_PARTS, true); // 0: an ordinary work day
    // A no-work day covers the office hours (or that half of them) unless HR says otherwise.
    $hours = $noWork ? settings() : [];
    if ($part === 'am') $hours['workEnd'] = '12:00';
    if ($part === 'pm') $hours['workStart'] = '13:00';
    $start = time_in($in, 'start') ?? $hours['workStart'] ?? fail('Start time is required.', 422, 'start');
    $end = time_in($in, 'end') ?? $hours['workEnd'] ?? fail('End time is required.', 422, 'end');
    if ($end <= $start) fail('The event must end after it starts.', 422, 'end');
    ensure_announcements(); // adds events.for_employees on older databases
    if ($id) event_editable($id);
    $was = $id ? q('SELECT event_date, no_work FROM events WHERE id = ?', [$id])->fetch() : null;
    $importance = one_of(str_in($in, 'importance', 10, false) ?: 'normal', array_keys(EVENT_IMPORTANCE), 'Importance');
    $vals = [date_in($in, 'date'), $start, $end, str_in($in, 'title', 160, true, 'Title'), str_in($in, 'detail', 255, false), 1, $importance, $noWork]; // every event is for everyone
    if ($id) {
        q('UPDATE events SET event_date=?, start_time=?, end_time=?, title=?, detail=?, for_employees=?, importance=?, no_work=? WHERE id = ?', array_merge($vals, [$id]));
        if ($was['event_date'] !== $vals[0]) q('UPDATE events SET done_at = NULL WHERE id = ?', [$id]); // moved to another day: still to happen
    } else q('INSERT INTO events (event_date,start_time,end_time,title,detail,for_employees,importance,no_work,created_at,created_by) VALUES (?,?,?,?,?,?,?,?,NOW(),?)', array_merge($vals, [($user['id'] ?? 0) ?: null])); // everyone else is notified of it (calendar_event_updates)
    event_no_work_changed(array_filter([$noWork ? $vals[0] : null, !empty($was['no_work']) ? $was['event_date'] : null]));
    return [];
}

/* Leave isn't charged for days without work, so requests covering these dates are counted again. */
function event_no_work_changed(array $dates): void
{
    if (!$dates) return;
    dtr_no_work_days(true);
    foreach (array_unique($dates) as $date) leave_days_recount($date);
}

/* Only events HR added can be changed here; the ones a Special Order put on the calendar follow the SO. */
function event_editable(int $id): void
{
    $source = q('SELECT source FROM events WHERE id = ?', [$id])->fetch();
    if (!$source) fail('That event no longer exists.', 404);
    if ($source['source'] !== null) fail('This event was added by a Special Order, so it can’t be edited or deleted here. Change the Special Order instead.', 422);
}

/* Mark an event as done, or undo it. It stays on the calendar, crossed out; attendance isn't affected. */
function act_event_done(array $in): array
{
    ensure_announcements();
    $id = int_in($in, 'id');
    event_editable($id);
    if (!empty($in['done'])) q('UPDATE events SET done_at = NOW() WHERE id = ? AND done_at IS NULL', [$id]);
    else q('UPDATE events SET done_at = NULL WHERE id = ?', [$id]);
    return [];
}

function act_event_delete(array $in): array
{
    ensure_announcements();
    $id = int_in($in, 'id');
    event_editable($id);
    $was = q('SELECT event_date, no_work FROM events WHERE id = ?', [$id])->fetch();
    q('DELETE FROM events WHERE id = ?', [$id]);
    if (!empty($was['no_work'])) event_no_work_changed([$was['event_date']]);
    return [];
}

/* ---------- Recruitment ---------- */
function act_position_save(array $in): array
{
    ensure_position_type_capacity(); // before any transaction: DDL commits
    $id = int_in($in, 'id', false);
    $vals = [
        str_in($in, 'title', 160, true, 'Role title'),
        one_of(str_in($in, 'type', 40, true, 'Employment type'), EMPLOYEE_TYPES, 'Employment type'),
        str_in($in, 'location', 80, false),
    ];
    // Department isn't asked for now; an existing role keeps the one it has.
    if ($id) q('UPDATE positions SET title=?, emp_type=?, location=? WHERE id = ?', array_merge($vals, [$id]));
    else {
        q("INSERT INTO positions (title,emp_type,location,department,status,created_at) VALUES (?,?,?,'Unassigned','open',?)", array_merge($vals, [today()]));
        $id = (int) db()->lastInsertId();
    }
    return ['id' => $id];
}

function act_position_status(array $in): array
{
    q('UPDATE positions SET status = ? WHERE id = ?', [one_of((string) ($in['status'] ?? ''), ['open', 'closed'], 'Status'), int_in($in, 'id')]);
    return [];
}

function act_position_delete(array $in): array
{
    q('DELETE FROM positions WHERE id = ?', [int_in($in, 'id')]);
    return [];
}

function act_candidate_save(array $in): array
{
    $pid = int_in($in, 'positionId');
    if (!q('SELECT id FROM positions WHERE id = ?', [$pid])->fetch()) fail('That role no longer exists.', 404);
    $email = str_in($in, 'email', 160, false);
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) fail('Enter a valid email address, or leave it blank.', 422, 'email');
    q("INSERT INTO candidates (position_id,name,email,source,stage,applied_at) VALUES (?,?,?,?,'Applied',?)",
        [$pid, str_in($in, 'name', 160, true, 'Name'), $email, str_in($in, 'source', 60, false), today()]);
    return [];
}

function act_candidate_move(array $in): array
{
    $stage = one_of((string) ($in['stage'] ?? ''), array_merge(STAGES, ['Rejected']), 'Stage');
    q('UPDATE candidates SET stage = ? WHERE id = ?', [$stage, int_in($in, 'id')]);
    return [];
}

/* ---------- Settings & account ---------- */
function act_employee_position_add(array $in): array
{
    $type = one_of(str_in($in, 'type', 40, true, 'Employment type'), EMPLOYEE_TYPES, 'Employment type');
    $name = str_in($in, 'name', 120, true, 'Position name');
    $code = str_in($in, 'code', 24, false, 'Abbreviation');
    $normalizedName = mb_strtolower($name, 'UTF-8');
    foreach (array_keys(employee_position_options()[$type]) as $savedName) {
        if (mb_strtolower($savedName, 'UTF-8') === $normalizedName) fail('This position already exists for that employment type.', 422, 'name');
    }
    $key = 'employee-position:' . sha1($type . ':' . $normalizedName);
    try {
        q('INSERT INTO settings (k, v) VALUES (?, ?)', [$key, json_encode(compact('type', 'name', 'code'))]);
    } catch (PDOException $e) {
        if ((int) ($e->errorInfo[1] ?? 0) === 1062) fail('This position already exists for that employment type.', 422, 'name');
        throw $e;
    }
    return [];
}

/* Remove a position HR added (the built-in ones stay). People who already hold it keep their title. */
function act_employee_position_delete(array $in): array
{
    $deleted = q("DELETE FROM settings WHERE k = ? AND k LIKE 'employee-position:%'", [str_in($in, 'id', 80, true, 'Position')]);
    if (!$deleted->rowCount()) fail('That position is no longer on the list.', 404);
    return [];
}

/* Official vehicles, picked on the Special Order (Plate Number). Kept in settings like custom positions. */
function act_vehicle_add(array $in): array
{
    $plate = mb_strtoupper(preg_replace('/\s+/', ' ', str_in($in, 'plate', 20, true, 'Plate number')), 'UTF-8');
    $name = str_in($in, 'name', 80, false, 'Vehicle');
    foreach (official_vehicles() as $vehicle) {
        if ($vehicle['plate'] === $plate) fail('This plate number is already on the list.', 422, 'plate');
    }
    q('INSERT INTO settings (k, v) VALUES (?, ?)', ['vehicle:' . sha1($plate), json_encode(['plate' => $plate, 'name' => $name])]);
    return [];
}

function act_vehicle_delete(array $in): array
{
    q("DELETE FROM settings WHERE k = ? AND k LIKE 'vehicle:%'", [str_in($in, 'id', 60, true, 'Vehicle')]);
    return [];
}

function act_settings_save(array $in): array
{
    set_setting('company', str_in($in, 'company', 80, true, 'Agency name'));
    set_setting('workspace', str_in($in, 'workspace', 80, true, 'Office name'));
    $allow = [];
    foreach (LEAVE_TYPES as $t) {
        $v = (int) ($in['allowances'][$t] ?? 0);
        if ($v < 0 || $v > 365) fail("$t allowance must be between 0 and 365 days.");
        $allow[$t] = $v;
    }
    set_setting('allowances', $allow);
    if (array_key_exists('leaveRecommenderName', $in)) {
        set_setting('leaveRecommenderName', str_in($in, 'leaveRecommenderName', 80, false));
        set_setting('leaveRecommenderTitle', str_in($in, 'leaveRecommenderTitle', 80, false));
        set_setting('useChapterPresident', str_in($in, 'useChapterPresident', 80, false));
    }
    if (array_key_exists('workStart', $in) || array_key_exists('workEnd', $in)) {
        $start = time_in($in, 'workStart') ?? fail('Enter when office hours start.', 422, 'workStart');
        $end = time_in($in, 'workEnd') ?? fail('Enter when office hours end.', 422, 'workEnd');
        if ($end <= $start) fail('Office hours must end after they start.', 422, 'workEnd');
        set_setting('workStart', $start);
        set_setting('workEnd', $end);
    }
    return [];
}

/* ---------- Company updates (HR only; see authorize_action) ---------- */
function act_announcement_save(array $in, array $user): array
{
    ensure_announcements();
    q('INSERT INTO announcements (title, body, created_by) VALUES (?, ?, ?)', [
        str_in($in, 'title', 120, true, 'Headline'), str_in($in, 'body', 500, false, 'Message'), $user['id'] ?: null,
    ]);
    return ['id' => (int) db()->lastInsertId()];
}

function act_announcement_delete(array $in): array
{
    ensure_announcements();
    q('DELETE FROM announcements WHERE id = ?', [int_in($in, 'id')]);
    return [];
}

function act_workspace_view(array $in): array
{
    foreach (['selfEmpId', 'supervisorId'] as $k) {
        if (array_key_exists($k, $in)) set_setting($k, int_in($in, $k, false));
    }
    return [];
}

function act_profile_save(array $in, array $user): array
{
    $name = str_in($in, 'name', 120, true, 'Display name');
    $role = str_in($in, 'role', 120, true, 'Role title');
    if (($in['newPassword'] ?? '') !== '') {
        [$oldHash, $newHash] = account_password_hashes($in, $user['id']);
        $updated = q('UPDATE users SET display_name = ?, role_title = ?, password_hash = ? WHERE id = ? AND password_hash = ?',
            [$name, $role, $newHash, $user['id'], $oldHash]);
        if (!$updated->rowCount()) fail('Your password changed. Enter your current password and try again.', 422, 'currentPassword');
    } else {
        q('UPDATE users SET display_name = ?, role_title = ? WHERE id = ?', [$name, $role, $user['id']]);
    }
    return [];
}

function act_profile_photo(array $file, array $user): array
{
    $code = $file['error'] ?? UPLOAD_ERR_NO_FILE;
    if ($code !== UPLOAD_ERR_OK) fail($code === UPLOAD_ERR_INI_SIZE ? 'The image exceeds the server upload limit.' : 'Choose a profile image first.', 422, 'profileImage');
    if (($file['size'] ?? 0) > 2 * 1024 * 1024) fail('Choose an image smaller than 2 MB.', 422, 'profileImage');
    $tmp = $file['tmp_name'] ?? '';
    if (!is_uploaded_file($tmp)) fail('The uploaded image could not be verified.', 422, 'profileImage');
    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    if (!$finfo) fail('The server could not verify the image type.', 500);
    $mime = finfo_file($finfo, $tmp);
    finfo_close($finfo);
    $allowed = ['image/jpeg', 'image/png', 'image/webp'];
    $image = @getimagesize($tmp);
    if (!in_array($mime, $allowed, true) || !$image || ($image['mime'] ?? '') !== $mime) fail('Use a JPG, PNG, or WebP image.', 422, 'profileImage');
    if ($image[0] > 2048 || $image[1] > 2048) fail('Image dimensions must be 2048 × 2048 pixels or smaller.', 422, 'profileImage');
    $contents = file_get_contents($tmp);
    if ($contents === false) fail('The uploaded image could not be read.', 500);
    q('UPDATE users SET profile_image=?, profile_image_type=?, profile_image_updated_at=NOW() WHERE id=?', [$contents, $mime, $user['id']]);
    return [];
}

function act_profile_photo_remove(array $user): array
{
    q('UPDATE users SET profile_image=NULL, profile_image_type=NULL, profile_image_updated_at=NULL WHERE id=?', [$user['id']]);
    return [];
}

function act_password_change(array $in, array $user): array
{
    [$oldHash, $newHash] = account_password_hashes($in, $user['id'], true);
    $updated = q('UPDATE users SET password_hash = ?, must_change_password = 0 WHERE id = ? AND password_hash = ?', [$newHash, $user['id'], $oldHash]);
    if (!$updated->rowCount()) fail('Your password changed. Enter your current password and try again.', 422, 'currentPassword');
    return [];
}

/* People choose their own sign-in username (My profile › Account), confirmed with their password.
   The built-in administrator keeps "admin": that name is what marks it as the Super Admin (ensure_staff_roles). */
function act_username_change(array $in, array $user): array
{
    if (!is_string($in['username'] ?? null)) fail('Enter a username.', 422, 'username');
    $username = strtolower(str_in($in, 'username', 60, true, 'Username'));
    if (!preg_match('/^[a-z0-9._-]{3,60}$/', $username)) fail('Use 3 to 60 letters, numbers, periods, hyphens, or underscores.', 422, 'username');
    $password = $in['currentPassword'] ?? '';
    if (!is_string($password) || $password === '') fail('Enter your current password.', 422, 'currentPassword');
    $hash = verified_account_password_hash($password, $user['id']);
    $account = q("SELECT username FROM users WHERE id = ? AND account_role = 'employee'", [$user['id']])->fetch();
    if (!$account) fail('The administrator account’s username can’t be changed.', 403);
    if ($username === $account['username']) fail('That’s already your username. Enter a different one.', 422, 'username');
    if ($username === DEFAULT_ADMIN_USERNAME) fail('That username is already taken. Choose another.', 422, 'username');
    try {
        $updated = q('UPDATE users SET username = ? WHERE id = ? AND BINARY password_hash = BINARY ?', [$username, $user['id'], $hash]);
    } catch (PDOException $e) {
        if ((int) ($e->errorInfo[1] ?? 0) !== 1062) throw $e;
        fail('That username is already taken. Choose another.', 422, 'username');
    }
    if (!$updated->rowCount()) fail('Your account details changed. Check your current password and try again.', 422, 'currentPassword');
    return ['from' => $account['username'], 'to' => $username];
}

function act_admin_create(array $in): array
{
    if (!is_string($in['name'] ?? null)) fail('Enter a display name.', 422, 'name');
    if (!is_string($in['username'] ?? null)) fail('Enter a username.', 422, 'username');
    $name = str_in($in, 'name', 120, true, 'Display name');
    $username = strtolower(str_in($in, 'username', 60, true, 'Username'));
    if (!preg_match('/^[a-z0-9._-]{3,60}$/', $username)) {
        fail('Use 3 to 60 letters, numbers, periods, hyphens, or underscores.', 422, 'username');
    }

    $password = $in['newPassword'] ?? '';
    if (!is_string($password) || mb_strlen($password) < 8) {
        fail('Use at least 8 characters for the temporary password.', 422, 'newPassword');
    }
    if (strlen($password) > 72 || strpos($password, "\0") !== false) {
        fail('Use a password of up to 72 bytes without null characters.', 422, 'newPassword');
    }
    if (($in['confirmPassword'] ?? '') !== $password) {
        fail('The passwords must match.', 422, 'confirmPassword');
    }

    try {
        q("INSERT INTO users (username, display_name, role_title, password_hash, account_role, must_change_password)
           VALUES (?, ?, 'HR administrator', ?, 'admin', 1)",
            [$username, $name, password_hash($password, PASSWORD_DEFAULT)]);
    } catch (PDOException $e) {
        if ((int) ($e->errorInfo[1] ?? 0) === 1062) {
            fail('That username is already taken. Choose another.', 422, 'username');
        }
        throw $e;
    }
    return ['id' => (int) db()->lastInsertId()];
}

/* ---------- Employee sign-in accounts (HR administrators only; see authorize_action) ---------- */
function temporary_password_in(array $in): string
{
    $password = (string) ($in['password'] ?? '');
    if (strlen($password) < 8) fail('Use a temporary password with at least 8 characters.', 422, 'password');
    if (strlen($password) > 72 || strpos($password, "\0") !== false) fail('Use a password of up to 72 bytes without null characters.', 422, 'password');
    return $password;
}

function act_account_create(array $in): array
{
    ensure_account_columns();
    $employee = employee_exists(int_in($in, 'empId'));
    if ($employee['status'] !== 'Active') fail('Only active employees can be given sign-in access.');
    if (q("SELECT id FROM users WHERE employee_id = ?", [$employee['id']])->fetch()) fail('This employee already has sign-in access.');
    $username = strtolower(str_in($in, 'username', 60, true, 'Username'));
    if (!preg_match('/^[a-z0-9._-]{3,60}$/', $username)) fail('Usernames use 3–60 letters, numbers, dots, dashes or underscores.', 422, 'username');
    if (q('SELECT id FROM users WHERE username = ?', [$username])->fetch()) fail('That username is already taken. Choose another.', 422, 'username');
    q("INSERT INTO users (username, display_name, role_title, password_hash, account_role, employee_id, must_change_password) VALUES (?,?,?,?,'employee',?,1)", [
        $username, $employee['first_name'] . ' ' . $employee['last_name'], $employee['title'],
        password_hash(temporary_password_in($in), PASSWORD_DEFAULT), $employee['id'],
    ]);
    return ['id' => (int) $employee['id']];
}

function act_account_password(array $in): array
{
    ensure_account_columns();
    $employeeId = int_in($in, 'empId');
    $updated = q("UPDATE users SET password_hash = ?, must_change_password = 1 WHERE employee_id = ? AND account_role = 'employee'",
        [password_hash(temporary_password_in($in), PASSWORD_DEFAULT), $employeeId]);
    if (!$updated->rowCount()) fail('This employee does not have sign-in access.', 404);
    return ['id' => $employeeId];
}

function act_account_remove(array $in): array
{
    ensure_account_columns();
    $employeeId = int_in($in, 'empId');
    q("DELETE FROM users WHERE employee_id = ? AND account_role = 'employee'", [$employeeId]);
    return ['id' => $employeeId];
}

function account_password_hashes(array $in, int $userId, bool $requireConfirmation = false): array
{
    $current = $in['currentPassword'] ?? '';
    $new = $in['newPassword'] ?? '';
    if (!is_string($current) || $current === '') fail('Enter your current password.', 422, 'currentPassword');
    if (!is_string($new) || mb_strlen($new) < 8) fail('Use at least 8 characters for the new password.', 422, 'newPassword');
    if (strlen($new) > 72 || strpos($new, "\0") !== false) fail('Use a password of up to 72 bytes without null characters.', 422, 'newPassword');
    if ($requireConfirmation && ($in['confirmPassword'] ?? '') !== $new) {
        fail('The new passwords must match.', 422, 'confirmPassword');
    }
    return [verified_account_password_hash($current, $userId), password_hash($new, PASSWORD_DEFAULT)];
}

function verified_account_password_hash(string $current, int $userId): string
{
    $oldHash = q('SELECT password_hash FROM users WHERE id = ?', [$userId])->fetchColumn();
    if (!$oldHash || !password_verify($current, $oldHash)) fail('Your current password is not correct.', 422, 'currentPassword');
    return $oldHash;
}

require_once __DIR__ . '/dtr.php';
require_once __DIR__ . '/profile.php';
