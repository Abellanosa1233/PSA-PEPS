<?php
declare(strict_types=1);

/* Personal Data Sheet (CS Form 212): what each employee's PDS holds, how it is stored, and saving it.

   DRAFT: the sections and fields follow the CSC form until HR confirms what the office's PDS keeps.
   Everything about the form is described once, in pds_schema(): the page (views/pages/pds.php) shows and
   edits whatever is listed there, so adding, removing or renaming a field later is a change here only.

   Storage: one row per employee in employee_pds, the answers as JSON. A few fields are the employee's own
   record (name, mobile no., residential address, email) and are read from and saved to `employees`
   instead ('source'), so the PDS and the rest of the system never disagree. The email is the sign-in
   address and is changed in Edit employee only. HR edits the PDS; employees view their own. */

const PDS_TEXT_MAX = 160;
const PDS_LONG_MAX = 1000;
const PDS_TABLE_MAX_ROWS = 40;

function pds_schema(): array
{
    $yesNo = ['Yes', 'No'];
    return [
        ['key' => 'personal', 'no' => 'I', 'title' => 'Personal information', 'fields' => [
            ['key' => 'surname', 'label' => 'Surname', 'source' => 'last_name', 'required' => true, 'max' => 80],
            ['key' => 'firstName', 'label' => 'First name', 'source' => 'first_name', 'required' => true, 'max' => 80],
            ['key' => 'middleName', 'label' => 'Middle name'],
            ['key' => 'nameExtension', 'label' => 'Name extension (Jr., Sr.)', 'max' => 20],
            ['key' => 'birthDate', 'label' => 'Date of birth', 'type' => 'date'],
            ['key' => 'birthPlace', 'label' => 'Place of birth'],
            ['key' => 'sex', 'label' => 'Sex', 'type' => 'select', 'options' => ['Male', 'Female']],
            ['key' => 'civilStatus', 'label' => 'Civil status', 'type' => 'select', 'options' => ['Single', 'Married', 'Widowed', 'Separated', 'Others']],
            ['key' => 'citizenship', 'label' => 'Citizenship'],
            ['key' => 'height', 'label' => 'Height (m)', 'max' => 10],
            ['key' => 'weight', 'label' => 'Weight (kg)', 'max' => 10],
            ['key' => 'bloodType', 'label' => 'Blood type', 'type' => 'select', 'options' => ['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-']],
            ['key' => 'gsis', 'label' => 'GSIS ID no.', 'max' => 40],
            ['key' => 'pagibig', 'label' => 'Pag-IBIG ID no.', 'max' => 40],
            ['key' => 'philhealth', 'label' => 'PhilHealth no.', 'max' => 40],
            ['key' => 'sss', 'label' => 'SSS no.', 'max' => 40],
            ['key' => 'tin', 'label' => 'TIN', 'max' => 40],
            ['key' => 'agencyNo', 'label' => 'Agency employee no.', 'max' => 40],
            ['key' => 'residentialAddress', 'label' => 'Residential address', 'source' => 'home_address', 'wide' => true, 'max' => 255],
            ['key' => 'permanentAddress', 'label' => 'Permanent address', 'wide' => true, 'max' => 255],
            ['key' => 'telephone', 'label' => 'Telephone no.', 'max' => 40],
            ['key' => 'mobile', 'label' => 'Mobile no.', 'source' => 'phone', 'max' => 40],
            ['key' => 'email', 'label' => 'Email address', 'source' => 'email', 'readonly' => 'The sign-in email: change it in Edit employee.'],
        ]],
        ['key' => 'family', 'no' => 'II', 'title' => 'Family background', 'fields' => [
            ['key' => 'spouseName', 'label' => 'Spouse’s name'],
            ['key' => 'spouseOccupation', 'label' => 'Spouse’s occupation'],
            ['key' => 'spouseEmployer', 'label' => 'Spouse’s employer / business name'],
            ['key' => 'spouseTelephone', 'label' => 'Spouse’s telephone no.', 'max' => 40],
            ['key' => 'fatherName', 'label' => 'Father’s name'],
            ['key' => 'motherName', 'label' => 'Mother’s maiden name'],
        ], 'tables' => [
            ['key' => 'children', 'label' => 'Children', 'empty' => 'No children listed.', 'columns' => [
                ['key' => 'name', 'label' => 'Name'],
                ['key' => 'birthDate', 'label' => 'Date of birth', 'type' => 'date'],
            ]],
        ]],
        ['key' => 'education', 'no' => 'III', 'title' => 'Educational background', 'tables' => [
            ['key' => 'education', 'empty' => 'No schools listed.', 'columns' => [
                ['key' => 'level', 'label' => 'Level', 'type' => 'select', 'options' => ['Elementary', 'Secondary', 'Vocational / trade course', 'College', 'Graduate studies']],
                ['key' => 'school', 'label' => 'Name of school'],
                ['key' => 'degree', 'label' => 'Degree / course'],
                ['key' => 'from', 'label' => 'From (year)', 'max' => 10],
                ['key' => 'to', 'label' => 'To (year)', 'max' => 10],
                ['key' => 'units', 'label' => 'Highest level / units earned', 'max' => 60],
                ['key' => 'graduated', 'label' => 'Year graduated', 'max' => 10],
                ['key' => 'honors', 'label' => 'Honors received'],
            ], 'starter' => 'levels'],
        ]],
        ['key' => 'eligibility', 'no' => 'IV', 'title' => 'Civil service eligibility', 'tables' => [
            ['key' => 'eligibility', 'empty' => 'No eligibility listed.', 'columns' => [
                ['key' => 'name', 'label' => 'Eligibility'],
                ['key' => 'rating', 'label' => 'Rating', 'max' => 20],
                ['key' => 'examDate', 'label' => 'Date of exam', 'type' => 'date'],
                ['key' => 'examPlace', 'label' => 'Place of exam'],
                ['key' => 'licenseNo', 'label' => 'License no.', 'max' => 40],
                ['key' => 'licenseValidity', 'label' => 'License valid until', 'type' => 'date'],
            ]],
        ]],
        ['key' => 'work', 'no' => 'V', 'title' => 'Work experience', 'note' => 'Starting with the most recent', 'tables' => [
            ['key' => 'work', 'empty' => 'No work experience listed.', 'columns' => [
                ['key' => 'from', 'label' => 'From', 'type' => 'date'],
                ['key' => 'to', 'label' => 'To', 'max' => 20, 'placeholder' => 'Date or Present'],
                ['key' => 'position', 'label' => 'Position title'],
                ['key' => 'office', 'label' => 'Department / agency / office'],
                ['key' => 'salary', 'label' => 'Monthly salary', 'max' => 30],
                ['key' => 'appointment', 'label' => 'Status of appointment', 'max' => 60],
                ['key' => 'government', 'label' => 'Government service', 'type' => 'select', 'options' => $yesNo],
            ], 'starter' => 'current job'],
        ]],
        ['key' => 'voluntary', 'no' => 'VI', 'title' => 'Voluntary work', 'tables' => [
            ['key' => 'voluntary', 'empty' => 'No voluntary work listed.', 'columns' => [
                ['key' => 'organization', 'label' => 'Organization'],
                ['key' => 'from', 'label' => 'From', 'type' => 'date'],
                ['key' => 'to', 'label' => 'To', 'type' => 'date'],
                ['key' => 'hours', 'label' => 'Number of hours', 'max' => 10],
                ['key' => 'position', 'label' => 'Position / nature of work'],
            ]],
        ]],
        ['key' => 'training', 'no' => 'VII', 'title' => 'Learning and development', 'note' => 'Trainings and seminars attended', 'tables' => [
            ['key' => 'training', 'empty' => 'No trainings listed.', 'columns' => [
                ['key' => 'title', 'label' => 'Title of training'],
                ['key' => 'from', 'label' => 'From', 'type' => 'date'],
                ['key' => 'to', 'label' => 'To', 'type' => 'date'],
                ['key' => 'hours', 'label' => 'Number of hours', 'max' => 10],
                ['key' => 'type', 'label' => 'Type (managerial, technical…)', 'max' => 60],
                ['key' => 'sponsor', 'label' => 'Conducted / sponsored by'],
            ]],
        ]],
        ['key' => 'other', 'no' => 'VIII', 'title' => 'Other information', 'fields' => [
            ['key' => 'skills', 'label' => 'Special skills and hobbies', 'type' => 'textarea', 'wide' => true],
            ['key' => 'distinctions', 'label' => 'Non-academic distinctions / recognition', 'type' => 'textarea', 'wide' => true],
            ['key' => 'memberships', 'label' => 'Membership in associations / organizations', 'type' => 'textarea', 'wide' => true],
        ]],
        ['key' => 'references', 'no' => 'IX', 'title' => 'References and declaration', 'tables' => [
            ['key' => 'references', 'empty' => 'No references listed.', 'columns' => [
                ['key' => 'name', 'label' => 'Name'],
                ['key' => 'address', 'label' => 'Address', 'max' => 255],
                ['key' => 'telephone', 'label' => 'Telephone no.', 'max' => 40],
            ]],
        ], 'fields' => [
            ['key' => 'govId', 'label' => 'Government-issued ID'],
            ['key' => 'govIdNo', 'label' => 'ID / license / passport no.', 'max' => 60],
            ['key' => 'govIdIssued', 'label' => 'Date / place of issuance'],
        ]],
    ];
}

/* The employee's own record, by the column a 'source' field names. */
const PDS_SOURCE_KEYS = ['last_name' => 'lastName', 'first_name' => 'firstName', 'home_address' => 'homeAddress', 'phone' => 'phone', 'email' => 'email'];

function ensure_employee_pds(): void
{
    static $checked = false;
    if ($checked) return;
    q('CREATE TABLE IF NOT EXISTS employee_pds (
        emp_id INT NOT NULL PRIMARY KEY,
        data MEDIUMTEXT NOT NULL,
        updated_at DATETIME NOT NULL,
        updated_by INT NULL
    )');
    $checked = true;
}

/* What is stored for the employee: ['data' => [...], 'updatedAt' => ..., 'updatedBy' => name]. */
function pds_stored(int $empId): array
{
    ensure_employee_pds();
    $row = q('SELECT p.data, p.updated_at, u.display_name, CONCAT(e.first_name, " ", e.last_name) AS employee_name
              FROM employee_pds p LEFT JOIN users u ON u.id = p.updated_by LEFT JOIN employees e ON e.id = u.employee_id
              WHERE p.emp_id = ?', [$empId])->fetch();
    if (!$row) return ['data' => [], 'updatedAt' => null, 'updatedBy' => null];
    $data = json_decode((string) $row['data'], true);
    return ['data' => is_array($data) ? $data : [], 'updatedAt' => $row['updated_at'], 'updatedBy' => $row['employee_name'] ?: $row['display_name']];
}

/* Every field's value for the page: the stored answers, with 'source' fields from the employee record
   ($employee as build_state() gives it). */
function pds_values(array $employee, array $stored): array
{
    $values = $stored;
    foreach (pds_schema() as $section) {
        foreach ($section['fields'] ?? [] as $field) {
            if (isset($field['source'])) $values[$field['key']] = (string) ($employee[PDS_SOURCE_KEYS[$field['source']]] ?? '');
        }
    }
    return $values;
}

/* The rows a table starts with when nothing is saved yet: the school levels to fill in, or the job the
   employee holds now (from their record). */
function pds_starter_rows(array $table, array $employee): array
{
    if (($table['starter'] ?? '') === 'levels') {
        return array_map(function ($level) { return ['level' => $level]; }, $table['columns'][0]['options']);
    }
    if (($table['starter'] ?? '') === 'current job') {
        return [[
            'from' => (string) ($employee['startDate'] ?? ''), 'to' => !empty($employee['endDate']) ? (string) $employee['endDate'] : 'Present',
            'position' => ($employee['title'] ?? '') === 'Employee' ? '' : (string) ($employee['title'] ?? ''),
            'office' => 'Philippine Statistics Authority · ' . (PSA_BRANCHES[employee_branch($employee)] ?? system_office()),
            'appointment' => (string) ($employee['type'] ?? ''), 'government' => 'Yes',
        ]];
    }
    return [];
}

/* One posted value, checked against its field: trimmed, not too long, a real date, one of the options. */
function pds_clean(array $field, $raw): string
{
    $value = is_string($raw) ? trim(str_replace(["\r\n", "\r"], "\n", $raw)) : '';
    $label = $field['label'];
    $type = $field['type'] ?? 'text';
    if ($type !== 'textarea') $value = preg_replace('/\s+/u', ' ', $value);
    if ($value === '') return '';
    $max = $field['max'] ?? ($type === 'textarea' ? PDS_LONG_MAX : PDS_TEXT_MAX);
    if (mb_strlen($value) > $max) fail($label . ' can be at most ' . $max . ' characters.', 422);
    if ($type === 'date') {
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if (!$d || $d->format('Y-m-d') !== $value) fail($label . ' must be a real date.', 422);
    }
    if ($type === 'select' && !in_array($value, $field['options'], true)) fail('Choose one of the options for ' . $label . '.', 422);
    return $value;
}

/* HR saves an employee's whole PDS. Returns what changed (by label) for the notice and the system log. */
function act_pds_save(array $in, array $user = []): array
{
    ensure_employee_pds(); // before anything is written: DDL commits
    $empId = int_in($in, 'empId');
    $employee = q('SELECT * FROM employees WHERE id = ?', [$empId])->fetch();
    if (!$employee) fail('That employee no longer exists.', 404);
    $posted = is_array($in['pds'] ?? null) ? $in['pds'] : [];
    $old = pds_stored($empId)['data'];

    $data = [];
    $record = [];
    $changes = [];
    foreach (pds_schema() as $section) {
        foreach ($section['fields'] ?? [] as $field) {
            if (!empty($field['readonly'])) continue;
            $value = pds_clean($field, $posted[$field['key']] ?? '');
            if (isset($field['source'])) {
                if ($value === '' && !empty($field['required'])) fail($field['label'] . ' is required.', 422);
                if ($value !== (string) $employee[$field['source']]) { $record[$field['source']] = $value; $changes[] = $field['label']; }
                continue;
            }
            if ($value !== '') $data[$field['key']] = $value;
            if ($value !== (string) ($old[$field['key']] ?? '')) $changes[] = $field['label'];
        }
        foreach ($section['tables'] ?? [] as $table) {
            $rows = [];
            foreach (array_values(is_array($posted[$table['key']] ?? null) ? $posted[$table['key']] : []) as $postedRow) {
                if (!is_array($postedRow)) continue;
                $row = [];
                foreach ($table['columns'] as $column) {
                    $value = pds_clean(['label' => ($table['label'] ?? $section['title']) . ': ' . $column['label']] + $column, $postedRow[$column['key']] ?? '');
                    if ($value !== '') $row[$column['key']] = $value;
                }
                // A row with nothing typed in it (or only a school level picked) is left out.
                if (array_diff_key($row, ['level' => true])) $rows[] = $row;
            }
            if (count($rows) > PDS_TABLE_MAX_ROWS) fail(($table['label'] ?? $section['title']) . ' can have at most ' . PDS_TABLE_MAX_ROWS . ' rows.', 422);
            if ($rows) $data[$table['key']] = $rows;
            if ($rows !== ($old[$table['key']] ?? [])) $changes[] = $table['label'] ?? $section['title'];
        }
    }

    if (!$changes) return ['changed' => false, 'empId' => $empId];
    if ($record) {
        $sets = implode(', ', array_map(function ($column) { return $column . ' = ?'; }, array_keys($record)));
        q('UPDATE employees SET ' . $sets . ' WHERE id = ?', array_merge(array_values($record), [$empId]));
    }
    q('INSERT INTO employee_pds (emp_id, data, updated_at, updated_by) VALUES (?, ?, NOW(), ?)
       ON DUPLICATE KEY UPDATE data = VALUES(data), updated_at = VALUES(updated_at), updated_by = VALUES(updated_by)',
        [$empId, json_encode($data, JSON_UNESCAPED_UNICODE), ((int) ($user['id'] ?? 0)) ?: null]);
    return ['changed' => true, 'empId' => $empId, 'changes' => array_values(array_unique($changes))];
}
