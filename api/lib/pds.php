<?php
declare(strict_types=1);

/* Personal Data Sheet (CS Form 212, Revised 2026): what each employee's PDS holds, how it is stored, and
   saving it.

   The sections and fields follow the template HR gave (CS-Form-No.-212-Revised-2026-Personal-Data-Sheet-PDS.xlsx).
   Everything about the form is described once, in pds_schema(): the page (views/pages/pds.php) shows and
   edits whatever is listed there, so adding, removing or renaming a field later is a change here only.
   The form's continuation sheets (C5–C11) aren't needed: the tables here take as many rows as needed.
   Photo, signature, thumbmark and the oath belong on the printed copy and aren't kept.

   Storage: one row per employee in employee_pds, the answers as JSON. A few fields are the employee's own
   record and are read from and saved to `employees` instead ('source'): surname, first name, mobile no.
   and email, so the PDS and the rest of the system never disagree. The email is the sign-in address and
   is changed in Edit employee only. The residential address parts are kept in the PDS and also make up
   the employee's one-line home address ('composes'). HR edits the PDS; employees edit
   their own, which HR confirms before it is saved (api/lib/record-changes.php).

   Field entries: ['key', 'item' => the form's item number (1–42), 'label', 'type' => text|date|select|textarea, 'options', 'max', 'required',
   'wide', 'placeholder', 'source', 'composes', 'readonly' => hint]. ['heading' => …] starts a group of
   fields ('group' names the group in the system log; 'recordFallback' shows the address on record while
   the parts are still blank; 'copyFrom' offers to copy another group's fields). ['tableAt' => key] places one of the
   section's tables among its fields (Children, item 23, between Spouse and Father). */

const PDS_TEXT_MAX = 160;
const PDS_LONG_MAX = 1000;
const PDS_TABLE_MAX_ROWS = 40;

/* The parts of an address on the form, in order. $prefix is res or perm. */
function pds_address_fields(string $prefix, string $group, bool $composes): array
{
    $parts = [['House', 'House / block / lot no.', 60], ['Street', 'Street', 80], ['Subdivision', 'Subdivision / village', 80],
        ['Barangay', 'Barangay', 80], ['City', 'City / municipality', 80], ['Province', 'Province', 80], ['Zip', 'ZIP code', 10]];
    $fields = [];
    foreach ($parts as [$key, $label, $max]) {
        $fields[] = ['key' => $prefix . $key, 'label' => $label, 'max' => $max, 'group' => $group] + ($composes ? ['composes' => 'home_address'] : []);
    }
    return $fields;
}

/* A Yes/No question with what to give when the answer is Yes. */
function pds_question(string $key, string $label, array $details): array
{
    $fields = [['key' => $key, 'label' => $label, 'type' => 'select', 'options' => ['Yes', 'No'], 'question' => true]];
    foreach ($details as $detail) $fields[] = $detail + ['type' => 'text', 'wide' => true, 'detailOf' => $key];
    return $fields;
}

function pds_schema(): array
{
    static $schema = null;
    if ($schema !== null) return $schema;
    $yesNo = ['Yes', 'No'];
    return $schema = [
        ['key' => 'personal', 'no' => 'I', 'title' => 'Personal information', 'fields' => array_merge([
            ['key' => 'surname', 'item' => '1', 'label' => 'Surname', 'source' => 'last_name', 'required' => true, 'max' => 80],
            ['key' => 'firstName', 'item' => '2', 'label' => 'First name', 'source' => 'first_name', 'required' => true, 'max' => 80],
            ['key' => 'middleName', 'label' => 'Middle name'],
            ['key' => 'nameExtension', 'label' => 'Name extension (Jr., Sr.)', 'max' => 20],
            ['key' => 'birthDate', 'item' => '3', 'label' => 'Date of birth', 'type' => 'date'],
            ['key' => 'birthPlace', 'item' => '4', 'label' => 'Place of birth'],
            ['key' => 'sex', 'item' => '5', 'label' => 'Sex at birth', 'type' => 'select', 'options' => ['Male', 'Female']],
            ['key' => 'civilStatus', 'item' => '6', 'label' => 'Civil status', 'type' => 'select', 'options' => ['Single', 'Married', 'Widow/er', 'Separated', 'Solo Parent', 'Others']],
            ['key' => 'height', 'item' => '7', 'label' => 'Height (m)', 'max' => 10],
            ['key' => 'weight', 'item' => '8', 'label' => 'Weight (kg)', 'max' => 10],
            ['key' => 'bloodType', 'item' => '9', 'label' => 'Blood type', 'type' => 'select', 'options' => ['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-']],
            ['heading' => 'Government ID numbers'],
            ['key' => 'umid', 'item' => '10', 'label' => 'UMID ID no.', 'max' => 40],
            ['key' => 'pagibig', 'item' => '11', 'label' => 'Pag-IBIG ID no.', 'max' => 40, 'placeholder' => '0000-0000-0000'],
            ['key' => 'philhealth', 'item' => '12', 'label' => 'PhilHealth no.', 'max' => 40],
            ['key' => 'philsys', 'item' => '13', 'label' => 'PhilSys Card Number (PCN)', 'max' => 40, 'placeholder' => '000-000-000-000-000-0'],
            ['key' => 'tin', 'item' => '14', 'label' => 'TIN no.', 'max' => 40, 'placeholder' => '000-000-000-000'],
            ['key' => 'agencyNo', 'item' => '15', 'label' => 'Agency employee no.', 'max' => 40],
            ['heading' => 'Citizenship', 'item' => '16'],
            ['key' => 'citizenship', 'label' => 'Citizenship', 'type' => 'select', 'options' => ['Filipino', 'Dual citizenship']],
            ['key' => 'dualBy', 'label' => 'If dual citizenship: by', 'type' => 'select', 'options' => ['Birth', 'Naturalization', 'N/A']],
            ['key' => 'dualCountry', 'label' => 'If dual citizenship: country', 'max' => 80],
            ['heading' => 'Residential address', 'item' => '17', 'recordFallback' => 'homeAddress'],
        ], pds_address_fields('res', 'Residential address', true), [
            ['heading' => 'Permanent address', 'item' => '18', 'copyFrom' => 'res', 'copyTo' => 'perm'],
        ], pds_address_fields('perm', 'Permanent address', false), [
            ['heading' => 'Contact'],
            ['key' => 'telephone', 'item' => '19', 'label' => 'Telephone no.', 'max' => 40],
            ['key' => 'mobile', 'item' => '20', 'label' => 'Mobile no.', 'source' => 'phone', 'max' => 40, 'placeholder' => '0955-957-0236'],
            ['key' => 'email', 'item' => '21', 'label' => 'Email address', 'source' => 'email', 'readonly' => 'The sign-in email: change it in Employment & sign-in.'],
        ])],
        ['key' => 'family', 'no' => 'II', 'title' => 'Family background', 'fields' => [
            ['heading' => 'Spouse', 'item' => '22'],
            ['key' => 'spouseSurname', 'label' => 'Surname', 'group' => 'Spouse'],
            ['key' => 'spouseFirstName', 'label' => 'First name', 'group' => 'Spouse'],
            ['key' => 'spouseMiddleName', 'label' => 'Middle name', 'group' => 'Spouse'],
            ['key' => 'spouseExtension', 'label' => 'Name extension (Jr., Sr.)', 'max' => 20, 'group' => 'Spouse'],
            ['key' => 'spouseOccupation', 'label' => 'Occupation', 'group' => 'Spouse'],
            ['key' => 'spouseEmployer', 'label' => 'Employer / business name', 'group' => 'Spouse'],
            ['key' => 'spouseBusinessAddress', 'label' => 'Business address', 'max' => 255, 'group' => 'Spouse'],
            ['key' => 'spouseTelephone', 'label' => 'Telephone no.', 'max' => 40, 'group' => 'Spouse'],
            ['tableAt' => 'children'],
            ['heading' => 'Father', 'item' => '24'],
            ['key' => 'fatherSurname', 'label' => 'Surname', 'group' => 'Father'],
            ['key' => 'fatherFirstName', 'label' => 'First name', 'group' => 'Father'],
            ['key' => 'fatherMiddleName', 'label' => 'Middle name', 'group' => 'Father'],
            ['key' => 'fatherExtension', 'label' => 'Name extension (Jr., Sr.)', 'max' => 20, 'group' => 'Father'],
            ['heading' => 'Mother’s maiden name', 'item' => '25'],
            ['key' => 'motherSurname', 'label' => 'Surname', 'group' => 'Mother'],
            ['key' => 'motherFirstName', 'label' => 'First name', 'group' => 'Mother'],
            ['key' => 'motherMiddleName', 'label' => 'Middle name', 'group' => 'Mother'],
        ], 'tables' => [
            ['key' => 'children', 'item' => '23', 'label' => 'Children', 'note' => 'Full name; list all', 'empty' => 'No children listed.', 'columns' => [
                ['key' => 'name', 'label' => 'Full name'],
                ['key' => 'birthDate', 'label' => 'Date of birth', 'type' => 'date'],
            ]],
        ]],
        ['key' => 'education', 'no' => 'III', 'title' => 'Educational background', 'tables' => [
            ['key' => 'education', 'item' => '26', 'empty' => 'No schools listed.', 'columns' => [
                ['key' => 'level', 'label' => 'Level', 'type' => 'select', 'options' => ['Elementary', 'Secondary', 'Vocational / trade course', 'College', 'Graduate studies']],
                ['key' => 'school', 'label' => 'Name of school'],
                ['key' => 'degree', 'label' => 'Basic education / degree / course'],
                ['key' => 'from', 'label' => 'From (year)', 'max' => 10],
                ['key' => 'to', 'label' => 'To (year)', 'max' => 10],
                ['key' => 'units', 'label' => 'Highest level / units earned (if not graduated)', 'max' => 60],
                ['key' => 'graduated', 'label' => 'Year graduated', 'max' => 10],
                ['key' => 'honors', 'label' => 'Scholarship / academic honors received'],
            ], 'starter' => 'levels'],
        ]],
        ['key' => 'eligibility', 'no' => 'IV', 'title' => 'Civil service eligibility', 'note' => 'Career service, RA 1080 (board/bar), special laws, CES, CSEE, barangay eligibility, driver’s license', 'tables' => [
            ['key' => 'eligibility', 'item' => '27', 'empty' => 'No eligibility listed.', 'columns' => [
                ['key' => 'name', 'label' => 'Eligibility'],
                ['key' => 'rating', 'label' => 'Rating (if applicable)', 'max' => 20],
                ['key' => 'examDate', 'label' => 'Date of examination / conferment', 'type' => 'date'],
                ['key' => 'examPlace', 'label' => 'Place of examination / conferment'],
                ['key' => 'licenseNo', 'label' => 'License no.', 'max' => 40],
                ['key' => 'licenseValidity', 'label' => 'License valid until', 'type' => 'date'],
            ]],
        ]],
        ['key' => 'work', 'no' => 'V', 'title' => 'Work experience', 'note' => 'Include private employment. Start from the most recent work.', 'tables' => [
            ['key' => 'work', 'item' => '28', 'empty' => 'No work experience listed.', 'columns' => [
                ['key' => 'from', 'label' => 'From', 'type' => 'date'],
                ['key' => 'to', 'label' => 'To', 'max' => 20, 'placeholder' => 'Date or Present'],
                ['key' => 'position', 'label' => 'Position title'],
                ['key' => 'office', 'label' => 'Department / agency / office / company'],
                ['key' => 'salary', 'label' => 'Monthly salary', 'max' => 30],
                ['key' => 'payGrade', 'label' => 'Salary / job / pay grade & step', 'max' => 10, 'placeholder' => '00-0', 'pattern' => '/^\d{1,2}-\d{1,2}$/', 'patternHint' => 'like 11-1'],
                ['key' => 'appointment', 'label' => 'Status of appointment', 'max' => 60],
                ['key' => 'government', 'label' => 'Gov’t service', 'type' => 'select', 'options' => $yesNo],
            ], 'starter' => 'current job'],
        ]],
        ['key' => 'training', 'no' => 'VI', 'title' => 'Learning and development', 'note' => 'L&D interventions / training programs attended', 'tables' => [
            ['key' => 'training', 'item' => '29', 'empty' => 'No trainings listed.', 'columns' => [
                ['key' => 'title', 'label' => 'Title of training / program'],
                ['key' => 'from', 'label' => 'From', 'type' => 'date'],
                ['key' => 'to', 'label' => 'To', 'type' => 'date'],
                ['key' => 'hours', 'label' => 'Number of hours', 'max' => 10],
                ['key' => 'type', 'label' => 'Type of L&D', 'max' => 60, 'placeholder' => 'Managerial, supervisory, technical…'],
                ['key' => 'sponsor', 'label' => 'Conducted / sponsored by'],
            ]],
        ]],
        ['key' => 'voluntary', 'no' => 'VII', 'title' => 'Voluntary work', 'note' => 'Civic, non-government, people or voluntary organizations', 'tables' => [
            ['key' => 'voluntary', 'item' => '30', 'empty' => 'No voluntary work listed.', 'columns' => [
                ['key' => 'organization', 'label' => 'Name & address of organization', 'max' => 255],
                ['key' => 'from', 'label' => 'From', 'type' => 'date'],
                ['key' => 'to', 'label' => 'To', 'type' => 'date'],
                ['key' => 'hours', 'label' => 'Number of hours', 'max' => 10],
                ['key' => 'position', 'label' => 'Position / nature of work'],
            ]],
        ]],
        ['key' => 'other', 'no' => 'VIII', 'title' => 'Other information', 'fields' => [
            ['key' => 'skills', 'item' => '31', 'label' => 'Special skills and hobbies', 'type' => 'textarea', 'wide' => true],
            ['key' => 'distinctions', 'item' => '32', 'label' => 'Non-academic distinctions / recognition', 'type' => 'textarea', 'wide' => true],
            ['key' => 'memberships', 'item' => '33', 'label' => 'Membership in associations / organizations', 'type' => 'textarea', 'wide' => true],
        ]],
        ['key' => 'questions', 'no' => 'IX', 'title' => 'Additional questions', 'note' => 'Items 34–40 of the form', 'fields' => array_merge(
            [['item' => '34', 'heading' => 'Related by consanguinity or affinity to the appointing or recommending authority, the chief of bureau or office, or the person with immediate supervision over you in the bureau or department where you will be appointed:']],
            pds_question('q34a', 'a. Within the third degree?', []),
            pds_question('q34b', 'b. Within the fourth degree (for Local Government Unit career employees)?', [
                ['key' => 'q34Details', 'label' => 'If yes to a or b, give details', 'detailOf' => 'q34a|q34b', 'max' => 255],
            ]),
            [['item' => '35', 'heading' => 'Offenses and charges']],
            pds_question('q35a', 'a. Ever found guilty of any administrative offense?', [['key' => 'q35aDetails', 'label' => 'If yes, give details', 'max' => 255]]),
            pds_question('q35b', 'b. Ever criminally charged before any court?', [
                ['key' => 'q35bDetails', 'label' => 'If yes, give details', 'max' => 255],
                ['key' => 'q35bDateFiled', 'label' => 'Date filed', 'type' => 'date', 'wide' => false],
                ['key' => 'q35bStatus', 'label' => 'Status of case/s', 'max' => 120, 'wide' => false],
            ]),
            [['item' => '36', 'heading' => 'Conviction']],
            pds_question('q36', 'Ever convicted of any crime or violation of any law, decree, ordinance or regulation by any court or tribunal?', [['key' => 'q36Details', 'label' => 'If yes, give details', 'max' => 255]]),
            [['item' => '37', 'heading' => 'Separation from service']],
            pds_question('q37', 'Ever separated from the service (resignation, retirement, dropped from the rolls, dismissal, termination, end of term, finished contract or phased out) in the public or private sector?', [['key' => 'q37Details', 'label' => 'If yes, give details', 'max' => 255]]),
            [['item' => '38', 'heading' => 'Elections']],
            pds_question('q38a', 'a. A candidate in a national or local election held within the last year (except barangay election)?', [['key' => 'q38aDetails', 'label' => 'If yes, give details', 'max' => 255]]),
            pds_question('q38b', 'b. Resigned from the government service during the three-month period before the last election to promote or campaign for a national or local candidate?', [['key' => 'q38bDetails', 'label' => 'If yes, give details', 'max' => 255]]),
            [['item' => '39', 'heading' => 'Immigration']],
            pds_question('q39', 'Acquired the status of an immigrant or permanent resident of another country?', [['key' => 'q39Country', 'label' => 'If yes, which country', 'max' => 80]]),
            [['item' => '40', 'heading' => 'Indigenous Peoples’ Act (RA 8371), Magna Carta for Disabled Persons (RA 7277, as amended) and Expanded Solo Parents Welfare Act (RA 11861)']],
            pds_question('q40a', 'a. A member of any indigenous group?', [['key' => 'q40aSpecify', 'label' => 'If yes, specify', 'max' => 120]]),
            pds_question('q40b', 'b. A person with disability?', [['key' => 'q40bId', 'label' => 'If yes, PWD ID no.', 'max' => 60]]),
            pds_question('q40c', 'c. A solo parent?', [['key' => 'q40cId', 'label' => 'If yes, solo parent ID no.', 'max' => 60]])
        )],
        ['key' => 'references', 'no' => 'X', 'title' => 'References and declaration', 'note' => 'Items 41–42 of the form', 'tables' => [
            ['key' => 'references', 'item' => '41', 'label' => 'References', 'note' => 'Not related by consanguinity or affinity to the applicant / appointee', 'empty' => 'No references listed.', 'columns' => [
                ['key' => 'name', 'label' => 'Name'],
                ['key' => 'address', 'label' => 'Office / residential address', 'max' => 255],
                ['key' => 'contact', 'label' => 'Contact no. and/or email', 'max' => 120],
            ]],
        ], 'fields' => [
            ['heading' => 'Declaration: government-issued ID (passport, GSIS, SSS, PRC, driver’s license, etc.)', 'item' => '42'],
            ['key' => 'govId', 'label' => 'Government-issued ID'],
            ['key' => 'govIdNo', 'label' => 'ID / license / passport no.', 'max' => 60],
            ['key' => 'govIdIssued', 'label' => 'Date / place of issuance'],
            ['key' => 'dateAccomplished', 'label' => 'Date accomplished', 'type' => 'date'],
        ]],
    ];
}

/* The employee's own record, by the column a 'source' field names. */
const PDS_SOURCE_KEYS = ['last_name' => 'lastName', 'first_name' => 'firstName', 'phone' => 'phone', 'email' => 'email'];

function ensure_employee_pds(): void
{
    static $checked = false;
    if ($checked) return;
    if (!db_table_exists('employee_pds')) q('CREATE TABLE employee_pds (
        emp_id INT NOT NULL PRIMARY KEY,
        data MEDIUMTEXT NOT NULL,
        updated_at DATETIME NOT NULL,
        updated_by INT NULL
    )');
    $checked = true;
}

/* What is stored for the employee: ['data' => [...], 'updatedAt' => ..., 'updatedBy' => name]. */
/* MR. or MS. before a name on the Certificate of Employment, from the PDS's sex at birth; '' while it isn't set. */
function coe_honorific(int $empId): string
{
    return ['Male' => 'MR.', 'Female' => 'MS.'][(string) (pds_stored($empId)['data']['sex'] ?? '')] ?? '';
}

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
    if (isset($field['pattern']) && !preg_match($field['pattern'], $value)) fail($label . ' must be written ' . $field['patternHint'] . '.', 422);
    return $value;
}

/* The one-line address the 'composes' fields make, in the form's order; '' when they're all blank. */
function pds_composed(array $data, string $column): string
{
    $parts = [];
    foreach (pds_schema() as $section) {
        foreach ($section['fields'] ?? [] as $field) {
            if (($field['composes'] ?? '') === $column && ($data[$field['key']] ?? '') !== '') $parts[] = $data[$field['key']];
        }
    }
    return implode(', ', $parts);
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
            if (!isset($field['key']) || !empty($field['readonly'])) continue; // headings; the sign-in email
            $value = pds_clean($field, $posted[$field['key']] ?? '');
            if (in_array($field['key'], ['dualBy', 'dualCountry'], true)) {
                if (($posted['citizenship'] ?? '') === 'Filipino') $value = 'N/A';
                elseif ($value === 'N/A') fail($field['label'] . ' is only N/A for Filipino citizenship.', 422);
            }
            $label = $field['group'] ?? $field['label']; // the system log names a group once (Residential address, Spouse)
            if (isset($field['source'])) {
                if ($value === '' && !empty($field['required'])) fail($field['label'] . ' is required.', 422);
                if ($value !== (string) $employee[$field['source']]) { $record[$field['source']] = $value; $changes[] = $label; }
                continue;
            }
            if ($value !== '') $data[$field['key']] = $value;
            if ($value !== (string) ($old[$field['key']] ?? '')) $changes[] = !empty($field['question']) || isset($field['detailOf']) ? $section['title'] : $label;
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
    // Answers from fields the form no longer has (an older layout) count as a change when they go.
    $known = [];
    foreach (pds_schema() as $section) {
        foreach (array_merge($section['fields'] ?? [], $section['tables'] ?? []) as $entry) if (isset($entry['key'])) $known[$entry['key']] = true;
    }
    if (array_diff_key($old, $known)) $changes[] = 'Older answers';
    // The residential address parts also make up the employee's one-line home address (left as it is
    // while the parts are blank).
    $home = pds_composed($data, 'home_address');
    if ($home !== '' && $home !== (string) $employee['home_address']) $record['home_address'] = $home;

    $changes = array_values(array_unique($changes));
    if (!$changes) return ['changed' => false, 'empId' => $empId];
    if ($record) {
        $sets = implode(', ', array_map(function ($column) { return $column . ' = ?'; }, array_keys($record)));
        q('UPDATE employees SET ' . $sets . ' WHERE id = ?', array_merge(array_values($record), [$empId]));
    }
    q('INSERT INTO employee_pds (emp_id, data, updated_at, updated_by) VALUES (?, ?, NOW(), ?)
       ON DUPLICATE KEY UPDATE data = VALUES(data), updated_at = VALUES(updated_at), updated_by = VALUES(updated_by)',
        [$empId, json_encode($data, JSON_UNESCAPED_UNICODE), ((int) ($user['id'] ?? 0)) ?: null]);
    return ['changed' => true, 'empId' => $empId, 'changes' => $changes];
}
