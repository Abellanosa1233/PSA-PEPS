<?php
declare(strict_types=1);

$configPath = __DIR__ . '/../config.php';
$loopback = ['127.0.0.1', '::1'];
$localRequest = in_array($_SERVER['REMOTE_ADDR'] ?? '', $loopback, true)
    && preg_match('/^(?:localhost|127\.0\.0\.1|\[::1\])(?::[0-9]+)?$/iD', $_SERVER['HTTP_HOST'] ?? '')
    && !isset($_SERVER['HTTP_FORWARDED'])
    && !isset($_SERVER['HTTP_X_FORWARDED_FOR']);

/* The local XAMPP config can expose only the upload page to phones on the same IPv4 subnet. */
function coe_scan_lan_request(string $origin): bool
{
    $url = parse_url($origin);
    $ip = $url['host'] ?? '';
    $remote = $_SERVER['REMOTE_ADDR'] ?? '';
    $expectedHost = $ip . (isset($url['port']) ? ':' . $url['port'] : '');
    return preg_match('/^(?:10\.|192\.168\.|172\.(?:1[6-9]|2[0-9]|3[01])\.)/', $ip)
        && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
        && filter_var($remote, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
        && substr($remote, 0, strrpos($remote, '.')) === substr($ip, 0, strrpos($ip, '.'))
        && ($_SERVER['HTTP_HOST'] ?? '') === $expectedHost
        && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === realpath(__DIR__ . '/../../index.php')
        && basename((string) parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH)) === 'coe-scan'
        && !isset($_GET['op']) && !isset($_SERVER['HTTP_FORWARDED']) && !isset($_SERVER['HTTP_X_FORWARDED_FOR']);
}

if (is_file($configPath)) {
    require $configPath;
} elseif ($localRequest) {
    define('DB_HOST', '127.0.0.1');
    define('DB_PORT', 3306);
    define('DB_NAME', 'horizon_hrms');
    define('DB_USER', 'root');
    define('DB_PASS', '');
    define('APP_TIMEZONE', 'Asia/Manila');
    define('SETUP_KEY', '');
} else {
    http_response_code(503);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => 'This server requires a database configuration. Copy api/config.example.php to api/config.php and fill in your MySQL details.']);
    exit;
}
date_default_timezone_set(APP_TIMEZONE);

// The leave types of the office's Application for Leave (CS Form No. 6, Revised 2020, 6.A), Wellness leave (filed
// under "Others"), the USE union's Compensatory Day Off (its own form) and leave without pay. Requests filed under the
// system's first types were renamed once (ensure_leave_extras).
const LEAVE_TYPES = [
    'Vacation leave', 'Mandatory/forced leave', 'Sick leave', 'Maternity leave', 'Paternity leave', 'Special privilege leave',
    'Solo parent leave', 'Study leave', '10-day VAWC leave', 'Rehabilitation privilege', 'Special leave benefits for women',
    'Special emergency (calamity) leave', 'Adoption leave', 'Wellness leave', 'Compensatory day off (CDO)', 'Compensatory time off (CTO)', 'Leave without pay',
];
const LEAVE_CDO = 'Compensatory day off (CDO)';
// Paid with COC hours (compensatory overtime credits), each batch valid for a year: api/lib/leave-credits.php.
const LEAVE_CTO = 'Compensatory time off (CTO)';
// The boxes of 6.A on the form, with their legal basis; the other types are written under "Others".
const LEAVE_OMNIBUS = ', Rule XVI, Omnibus Rules Implementing E.O. No. 292';
const LEAVE_FORM_TYPES = [
    'Vacation leave' => ['Vacation Leave', 'Sec. 51' . LEAVE_OMNIBUS], 'Mandatory/forced leave' => ['Mandatory/Forced Leave', 'Sec. 25' . LEAVE_OMNIBUS],
    'Sick leave' => ['Sick Leave', 'Sec. 43' . LEAVE_OMNIBUS], 'Maternity leave' => ['Maternity Leave', 'R.A. No. 11210 / IRR issued by CSC, DOLE and SSS'],
    'Paternity leave' => ['Paternity Leave', 'R.A. No. 8187 / CSC MC No. 71, s. 1998, as amended'], 'Special privilege leave' => ['Special Privilege Leave', 'Sec. 21' . LEAVE_OMNIBUS],
    'Solo parent leave' => ['Solo Parent Leave', 'RA No. 8972 / CSC MC No. 8, s. 2004'], 'Study leave' => ['Study Leave', 'Sec. 68' . LEAVE_OMNIBUS],
    '10-day VAWC leave' => ['10-Day VAWC Leave', 'RA No. 9262 / CSC MC No. 15, s. 2005'], 'Rehabilitation privilege' => ['Rehabilitation Privilege', 'Sec. 55' . LEAVE_OMNIBUS],
    'Special leave benefits for women' => ['Special Leave Benefits for Women', 'RA No. 9710 / CSC MC No. 25, s. 2010'],
    'Special emergency (calamity) leave' => ['Special Emergency (Calamity) Leave', 'CSC MC No. 2, s. 2012, as amended'], 'Adoption leave' => ['Adoption Leave', 'R.A. No. 8552'],
];
const LEAVE_OTHERS = ['Wellness leave' => 'Wellness Leave (General Break from Work)', LEAVE_CDO => 'Compensatory Day Off (CDO) – USE members', LEAVE_CTO => 'Compensatory Time Off (CTO)', 'Leave without pay' => 'Leave without pay'];
// "Details of leave" for the printed form (6.B, or "Where day-off will be spent" on the CDO form): the choice, the
// leave types it is for, and what the text box after it asks for ('' = no text box).
const LEAVE_DETAILS = [
    'within' => ['Within the Philippines', ['Vacation leave', 'Special privilege leave'], 'Place'],
    'abroad' => ['Abroad', ['Vacation leave', 'Special privilege leave'], 'Country'],
    'hospital' => ['In hospital', ['Sick leave'], 'Illness'],
    'outpatient' => ['Out patient', ['Sick leave'], 'Illness'],
    'illness' => ['Illness (specify)', ['Special leave benefits for women'], 'Illness'],
    'masters' => ['Completion of Master’s degree', ['Study leave'], ''],
    'bar' => ['BAR/Board examination review', ['Study leave'], ''],
    'inregion' => ['Within Region X', [LEAVE_CDO], 'Place'],
    'outregion' => ['Outside Region X', [LEAVE_CDO], 'Place'],
];
// 6.B choices whose line has to be filled in ("Specify" on the form); a place within the Philippines or Region X may stay blank.
const LEAVE_DETAILS_SPECIFY = ['abroad' => 'the country', 'hospital' => 'the illness', 'outpatient' => 'the illness', 'illness' => 'the illness'];
const DEPARTMENTS = ['Design', 'Engineering', 'People', 'Product', 'Marketing', 'Sales', 'Finance', 'Operations'];
const STAGES = ['Applied', 'Screening', 'Interview', 'Offer', 'Hired'];
// How important a work calendar event is; each has its own color on the calendar (php.css .is-important / .is-urgent).
const EVENT_IMPORTANCE = ['normal' => 'Normal', 'important' => 'Important', 'urgent' => 'Urgent'];
// PSA's four kinds of employment: the only ones for employees and recruitment openings.
const EMPLOYEE_TYPES = ['Regular', 'Job Order', 'Contract of Service Worker', 'Co-Term'];
// Employees at this salary grade or above are COE focal persons: they verify a COE request's details before HR sends it.
const COE_FOCAL_MIN_GRADE = 11;

/* The salary grade of each position: DBM Index of Occupational Services, Occupational Groups, Classes and Salary Grades (CY 2018).
   Without a level, a position has this office's: Statistical Specialist is SS II, Registration Officer RO II, Administrative Assistant ADAS III. */
const POSITION_SALARY_GRADES = [
    'Chief Statistical Specialist' => 24, 'Chief Administrative Officer' => 24, 'Supervising Statistical Specialist' => 22, 'Registration Officer IV' => 22,
    'Senior Statistical Specialist' => 19, 'Accountant III' => 19, 'Registration Officer III' => 18,
    'Statistical Specialist II' => 16, 'Statistical Specialist' => 16, 'Information Systems Analyst II' => 16, 'Administrative Officer IV' => 15,
    'Registration Officer II' => 14, 'Registration Officer' => 14, 'Administrative Officer III' => 14,
    'Accountant I' => 12, 'Information Systems Analyst I' => 12, 'Statistical Analyst' => 11, 'Information Officer I' => 11,
    'Administrative Officer I' => 10, 'Registration Officer I' => 10, 'Assistant Statistician' => 9,
    'Administrative Assistant III' => 9, 'Administrative Assistant' => 9, 'Administrative Assistant II' => 8, 'Administrative Assistant I' => 7,
    'Administrative Aide VI' => 6, 'Administrative Aide IV - Driver' => 4, 'Administrative Aide III' => 3,
];

/* The same for every employment type: Job Order and Contract of Service workers have the grade of their position too. */
function position_salary_grade(string $title): ?int
{
    return POSITION_SALARY_GRADES[$title] ?? null;
}

/* The offices of PSA Region X (RSSO 10), as written on the regional list of participants. This system
   serves one of them, PSO Misamis Oriental (DEFAULT_SYSTEM_OFFICE), and all its employees belong to it;
   the others are for SO participants from other offices. */
// As written on PSA RSSO 10's own list of participants (SO No. 2026-530): the Regional Office and its two
// divisions, then the provincial offices.
const PSA_BRANCHES = [
    'RSSO 10 R.O.' => 'Regional Office (RSSO 10 R.O.)',
    'RSSO 10 CRASD' => 'Regional Office – CRASD (RSSO 10 CRASD)',
    'RSSO 10 SOCD' => 'Regional Office – SOCD (RSSO 10 SOCD)',
    'RSSO 10 Bukidnon' => 'Bukidnon',
    'RSSO 10 Camiguin' => 'Camiguin',
    'RSSO 10 Lanao del Norte' => 'Lanao del Norte',
    'RSSO 10 Misamis Occidental' => 'Misamis Occidental',
    'RSSO 10 Misamis Oriental' => 'Misamis Oriental',
];
const DEFAULT_SYSTEM_OFFICE = 'RSSO 10 Misamis Oriental';

/* PSA positions from the highest to the lowest, for lists that should read by rank (the employee
   form's positions, the SO's "Add someone from another office"). It holds the positions of this
   office and those on the regional list of participants; a position not here (one HR added in
   Settings) comes after them, A–Z. */
const PSA_POSITION_RANK = [
    'Director II',
    'Chief Administrative Officer', 'Chief Statistical Specialist',
    'Supervising Statistical Specialist',
    'Senior Statistical Specialist', 'Accountant III',
    'Administrative Officer IV', 'Registration Officer IV',
    'Information Systems Analyst II', 'Statistical Specialist II', 'Statistical Specialist',
    'Administrative Officer III', 'Registration Officer III',
    'Registration Officer II', 'Registration Officer', 'Accountant I',
    'Information Systems Analyst I', 'Information Officer I', 'Statistical Analyst',
    'Administrative Officer I', 'Registration Officer I', 'Assistant Statistician',
    'Administrative Assistant III', 'Administrative Assistant II', 'Administrative Assistant', 'Administrative Assistant I',
    'Administrative Aide VI', 'Administrative Aide IV - Driver', 'Administrative Aide III',
    'Birth Registration Coordinator',
];

/* Sort position names (array values) by rank: PSA_POSITION_RANK first, the rest A–Z after them. */
function sort_positions_by_rank(array $names): array
{
    $rank = array_flip(PSA_POSITION_RANK);
    usort($names, function ($a, $b) use ($rank) {
        return [$rank[$a] ?? PHP_INT_MAX, strtolower($a)] <=> [$rank[$b] ?? PHP_INT_MAX, strtolower($b)];
    });
    return $names;
}

/* Every position for people from other offices: the ranked list plus this office's own, by rank. */
function psa_positions_by_rank(): array
{
    $names = PSA_POSITION_RANK;
    foreach (employee_position_options() as $group) foreach (array_keys($group) as $name) $names[] = $name;
    return sort_positions_by_rank(array_values(array_unique($names)));
}

/* The office this system serves. Fixed: the system is PSO Misamis Oriental's own. */
function system_office(): string
{
    return DEFAULT_SYSTEM_OFFICE;
}

/* "Misamis Oriental": this system's office without the "RSSO 10" prefix. */
function system_office_area(): string
{
    return trim(preg_replace('/^RSSO 10\s+/', '', system_office()));
}

/* An employee's office: always this system's office, since every employee works there. (An older
   "branch" or office-like "Location" saved before this was fixed is ignored.) */
function employee_branch(array $employee): string
{
    return system_office();
}

/* The office line under "Philippine Statistics Authority" on letterheads (SO/RTA, leave form): the province. */
function system_office_letterhead(): string
{
    return system_office_area();
}

/* Office column of employees (added on existing databases); new employees get this system's office. */
function ensure_employee_branch(): void
{
    static $checked = false;
    if ($checked) return;
    $has = q("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = ? AND table_name = 'employees' AND column_name = 'branch'", [DB_NAME])->fetchColumn();
    if (!$has) q('ALTER TABLE employees ADD COLUMN branch VARCHAR(60) NULL AFTER location');
    // Older sample data put an office name ("RSSO 10 Bukidnon") in Location, which is a home address: clear it.
    $offices = array_keys(PSA_BRANCHES);
    q('UPDATE employees SET location = NULL WHERE location IN (' . implode(',', array_fill(0, count($offices), '?')) . ')', $offices);
    $checked = true;
}

/* Why someone became inactive (act_employee_status). */
const EMPLOYEE_END_REASONS = ['Contract ended or not renewed', 'Resigned', 'Retired', 'Transferred to another office', 'Dismissed', 'Other'];

function ensure_employee_end_reason(): void
{
    static $checked = false;
    if ($checked) return;
    $has = q("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = ? AND table_name = 'employees' AND column_name = 'end_reason'", [DB_NAME])->fetchColumn();
    if (!$has) {
        try {
            q('ALTER TABLE employees ADD COLUMN end_reason VARCHAR(40) NULL AFTER end_date');
        } catch (PDOException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) !== 1060) throw $e; // added by a request running at the same time
        }
    }
    $checked = true;
}

/* Positions HR added in Settings (the built-in list is in employee_position_options), for the list there. */
function employee_custom_positions(): array
{
    $list = [];
    foreach (q("SELECT k, v FROM settings WHERE k LIKE 'employee-position:%'")->fetchAll() as $row) {
        $entry = json_decode((string) $row['v'], true);
        if (!empty($entry['name'])) $list[] = ['id' => $row['k'], 'type' => (string) ($entry['type'] ?? ''), 'name' => (string) $entry['name'], 'code' => (string) ($entry['code'] ?? '')];
    }
    usort($list, function ($a, $b) { return [$a['type'], $a['name']] <=> [$b['type'], $b['name']]; });
    return $list;
}

function employee_position_options(): array
{
    $positions = [
        'Regular' => [
            'Chief Statistical Specialist' => 'CSS', 'Supervising Statistical Specialist' => 'SSS',
            'Senior Statistical Specialist' => 'SrSS', 'Statistical Specialist' => 'SS II',
            'Registration Officer' => 'RO II', 'Accountant I' => '', 'Statistical Analyst' => 'SA',
            'Administrative Officer I' => 'AO I', 'Registration Officer I' => 'RO I',
            'Assistant Statistician' => 'AS', 'Administrative Assistant' => 'ADAS III',
            'Administrative Aide VI' => 'AA VI',
        ],
        'Co-Term' => ['Information Systems Analyst II' => 'ISA II', 'Information Systems Analyst I' => 'ISA I'],
        'Contract of Service Worker' => [
            'Statistical Specialist II' => 'SS II', 'Registration Officer II' => 'RO II',
            'Information Systems Analyst I' => 'ISA I', 'Statistical Analyst' => 'SA', 'Information Officer I' => 'IO I',
            'Assistant Statistician' => 'AS', 'Administrative Assistant' => 'ADAS III',
        ],
        'Job Order' => [
            'Birth Registration Coordinator' => 'BRC', 'Administrative Aide VI' => 'AA VI', 'Administrative Aide IV - Driver' => 'AA IV',
        ],
    ];
    foreach (q("SELECT v FROM settings WHERE k LIKE 'employee-position:%' ORDER BY k")->fetchAll(PDO::FETCH_COLUMN) as $json) {
        $entry = json_decode($json, true);
        if (isset($positions[$entry['type'] ?? '']) && !empty($entry['name'])) {
            $positions[$entry['type']][$entry['name']] = $entry['code'] ?? '';
        }
    }
    foreach ($positions as &$group) {
        foreach ($group as $name => &$code) $code = $code === '' ? $name : "$code – $name";
        unset($code);
        $group = array_replace(array_flip(sort_positions_by_rank(array_keys($group))), $group); // highest rank first
    }
    unset($group);
    return $positions;
}
const ATT_STATUSES = ['office', 'remote', 'away'];

final class ApiError extends Exception
{
    public $status;
    public $field;
    public function __construct(string $message, int $status = 422, ?string $field = null)
    {
        parent::__construct($message);
        $this->status = $status;
        $this->field = $field;
    }
}

/** @return never */
function fail(string $message, int $status = 422, ?string $field = null): void
{
    throw new ApiError($message, $status, $field);
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        try {
            $pdo = new PDO(
                'mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . DB_NAME . ';charset=utf8mb4',
                DB_USER,
                DB_PASS,
                [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES => false,
                ]
            );
            $offset = (new DateTime())->format('P');
            $pdo->exec("SET time_zone = '$offset'");
        } catch (PDOException $e) {
            $code = (int) ($e->errorInfo[1] ?? $e->getCode());
            $messages = [
                1044 => 'The MySQL user does not have access to the database. Check its permissions and DB_USER in api/config.php.',
                1045 => 'MySQL rejected the login. Set DB_USER and DB_PASS in api/config.php to the credentials created on this computer.',
                1049 => 'The database does not exist. Create the database in phpMyAdmin and check DB_NAME in api/config.php.',
                2002 => 'Cannot reach MySQL. Start MySQL in XAMPP and check DB_HOST and DB_PORT in api/config.php.',
                2003 => 'Cannot reach MySQL. Start MySQL in XAMPP and check DB_HOST and DB_PORT in api/config.php.',
            ];
            fail($messages[$code] ?? 'Cannot connect to the database. Check api/config.php and make sure MySQL and the PHP PDO MySQL extension are enabled.', 503);
        }
    }
    return $pdo;
}

function q(string $sql, array $params = []): PDOStatement
{
    $st = db()->prepare($sql);
    $st->execute($params);
    return $st;
}

/* The notification bell's version: goes up after every action that may notify someone. Every open page asks for it
   every few seconds (route "message-live") and fetches its bell again only when it changed (assets/js/messages-live.js). */
function bell_version(): int
{
    return (int) q("SELECT v FROM settings WHERE k = 'bell-version'")->fetchColumn();
}

/* After an action succeeded. Never stops the work itself. */
function bell_touch(string $action): void
{
    if (in_array($action, ['message.send', 'workspace.view', 'workspace.switch', 'password.change', 'username.change'], true)) return; // not in the bell
    try {
        q("INSERT INTO settings (k, v) VALUES ('bell-version', '1') ON DUPLICATE KEY UPDATE v = CAST(v AS UNSIGNED) + 1");
    } catch (Throwable $e) {
        error_log('[bell] ' . $e->getMessage());
    }
}

function installed(): bool
{
    return (bool) q("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = ? AND table_name = 'candidates'", [DB_NAME])->fetchColumn();
}

/* Optional SETUP_KEY in config.php: when set, creating tables and the first
   administrator requires it, so a stranger can't claim a fresh public install. */
function setup_key_required(): bool
{
    return defined('SETUP_KEY') && (string) SETUP_KEY !== '';
}

function check_setup_key(array $in): void
{
    if (setup_key_required() && !hash_equals((string) SETUP_KEY, trim((string) ($in['setupKey'] ?? '')))) {
        fail('The setup key is not correct. Use the SETUP_KEY value from api/config.php.', 403);
    }
}

function has_users(): bool
{
    return installed() && (int) q('SELECT COUNT(*) FROM users')->fetchColumn() > 0;
}

/* Default administrator. When the system has no accounts at all (a fresh install, or an empty
   database was imported) this login is created so someone can sign in and set things up.
   Its password is temporary: the first sign-in is asked to choose a new one. Change it right
   away on a public site, since the default is written here for anyone to read. */
const DEFAULT_ADMIN_USERNAME = 'admin';
const DEFAULT_ADMIN_PASSWORD = 'admin123';

function ensure_default_admin(): bool
{
    if (!installed() || has_users()) return false;
    ensure_account_columns();
    // INSERT ... SELECT with NOT EXISTS: two first visits at once still create only one account.
    $created = q("INSERT INTO users (username, display_name, role_title, password_hash, account_role, must_change_password)
                   SELECT ?, 'Administrator', 'HR administrator', ?, 'admin', 1 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM users)",
        [DEFAULT_ADMIN_USERNAME, password_hash(DEFAULT_ADMIN_PASSWORD, PASSWORD_DEFAULT)]);
    return $created->rowCount() > 0;
}

/* ---------- Session / auth ---------- */
const ACCOUNT_SESSION_IDLE_SECONDS = 1800;

function start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) return;
    ini_set('session.gc_maxlifetime', (string) ACCOUNT_SESSION_IDLE_SECONDS);
    session_name('horizon_hrms');
    if (PHP_VERSION_ID >= 70300) {
        session_set_cookie_params(['httponly' => true, 'samesite' => 'Strict', 'path' => '/']);
    } else {
        // PHP 7.2 takes positional arguments. Append SameSite to the cookie path header.
        session_set_cookie_params(0, '/; SameSite=Strict', '', false, true);
    }
    session_start();
}

function account_session_hash(): ?string
{
    $token = $_SESSION['account_session_token'] ?? null;
    return is_string($token) ? hash('sha256', $token) : null;
}

function release_account_session(): void
{
    $hash = account_session_hash();
    if (empty($_SESSION['uid']) || $hash === null) return;
    ensure_account_columns();
    q('UPDATE users SET session_token_hash = NULL, session_expires_at = NULL
       WHERE id = ? AND session_token_hash = ?', [$_SESSION['uid'], $hash]);
}

function account_session_status(): string
{
    $hash = account_session_hash();
    if (empty($_SESSION['uid']) || $hash === null) return 'ended';
    $account = q('SELECT session_token_hash, session_expires_at > UTC_TIMESTAMP(6) AS active
                  FROM users WHERE id = ?', [$_SESSION['uid']])->fetch();
    if (!$account || $account['session_token_hash'] === null) return 'ended';
    if (!hash_equals($account['session_token_hash'], $hash)) return 'replaced';
    return $account['active'] ? 'active' : 'ended';
}

function sign_in_account(int $id): void
{
    start_session();
    ensure_account_columns();
    $token = bin2hex(random_bytes(32));
    $hash = hash('sha256', $token);
    $previousId = (int) ($_SESSION['uid'] ?? 0);
    if (!session_regenerate_id(true)) fail('Sign-in could not be started. Please try again.', 500);

    // The most recent successful sign-in replaces the token on the account row.
    $claimed = q('UPDATE users SET session_token_hash = ?,
                  session_expires_at = TIMESTAMPADD(SECOND, ?, UTC_TIMESTAMP(6))
                  WHERE id = ?', [$hash, ACCOUNT_SESSION_IDLE_SECONDS, $id]);
    if (!$claimed->rowCount()) {
        fail('This account is no longer available.', 401);
    }

    if ($previousId !== $id) release_account_session();
    $_SESSION['uid'] = $id;
    $_SESSION['account_session_token'] = $token;
    unset($_SESSION['account_session_replaced']);
}

/* The signed-in account. $extend = false (live checks in an open tab) checks the sign-in without extending it, so
   an open tab doesn't keep an idle account signed in. */
function current_user(bool $extend = true): ?array
{
    start_session();
    $hash = account_session_hash();
    if (empty($_SESSION['uid']) || $hash === null || !installed()) return null;
    ensure_account_columns();
    if (!$extend) {
        if (account_session_status() !== 'active') return null;
    } else {
    $refreshed = q('UPDATE users SET session_expires_at = GREATEST(
                        TIMESTAMPADD(SECOND, ?, UTC_TIMESTAMP(6)),
                        TIMESTAMPADD(MICROSECOND, 1, session_expires_at))
                    WHERE id = ? AND session_token_hash = ? AND session_expires_at > UTC_TIMESTAMP(6)',
        [ACCOUNT_SESSION_IDLE_SECONDS, $_SESSION['uid'], $hash]);
    if (!$refreshed->rowCount()) {
        if (account_session_status() === 'replaced') $_SESSION['account_session_replaced'] = true;
        unset($_SESSION['uid'], $_SESSION['account_session_token']);
        return null;
    }
    }
    ensure_profile_image_columns();
    ensure_employee_requests_table();
    ensure_biometrics();
    ensure_employee_branch();
    ensure_employee_end_reason();
    ensure_announcements();
    ensure_leave_extras();
    ensure_attendance_corrections();
    ensure_profile_details();
    ensure_staff_roles();
    $u = q('SELECT u.id, u.username, u.display_name, u.role_title, u.profile_image_updated_at, u.account_role, u.employee_id,
                   u.must_change_password, u.is_super, u.staff_role, u.staff_role_until,
                   e.first_name, e.last_name, e.title, e.status AS employee_status
            FROM users u LEFT JOIN employees e ON e.id = u.employee_id WHERE u.id = ?', [$_SESSION['uid']])->fetch();
    if (!$u || !in_array($u['account_role'], ['admin', 'employee'], true)) return null;
    $isEmployee = $u['account_role'] === 'employee';
    // Employee logins stop working as soon as the employee is offboarded or deleted.
    if ($isEmployee && (!$u['employee_id'] || $u['employee_status'] !== 'Active')) return null;
    // An employee with a role (api/lib/roles.php) works in two workspaces: "hr" shows the HR screens
    // for their role, "self" their own records like any employee. They start in the HR workspace.
    $staffRole = $isEmployee ? effective_staff_role($u['staff_role'], $u['staff_role_until']) : '';
    $hrWorkspace = $staffRole !== '' && ($_SESSION['workspace'] ?? 'hr') === 'hr';
    $employeeId = $isEmployee && !$hrWorkspace ? (int) $u['employee_id'] : null;
    return [
        'id' => (int) $u['id'], 'username' => $u['username'],
        // Employees always see their name and title as HR keeps them in the employee record.
        'name' => $isEmployee ? $u['first_name'] . ' ' . $u['last_name'] : $u['display_name'],
        'role' => $isEmployee ? $u['title'] : $u['role_title'],
        'accountRole' => $isEmployee && !$hrWorkspace ? 'employee' : 'admin',
        'employeeId' => $employeeId,
        'selfEmployeeId' => $isEmployee ? (int) $u['employee_id'] : null, // their own record, in either workspace
        'staffRole' => $isEmployee ? $staffRole : null,                   // '' / hr_head / admin / secretary / temporary
        'staffRoleUntil' => $staffRole === 'temporary' ? $u['staff_role_until'] : null,
        'isSuper' => !$isEmployee && (bool) $u['is_super'],
        'workspace' => $staffRole === '' ? null : ($hrWorkspace ? 'hr' : 'self'),
        'hasTeam' => $employeeId !== null && (int) q("SELECT COUNT(*) FROM employees WHERE manager_id = ? AND status = 'Active'", [$employeeId])->fetchColumn() > 0,
        'mustChangePassword' => (bool) $u['must_change_password'],
        'avatarUrl' => $u['profile_image_updated_at']
            ? 'api/index.php?action=profile.image&v=' . rawurlencode((string) strtotime($u['profile_image_updated_at']))
            : null,
    ];
}

/* Biometric support for databases created before it existed: each employee's ID on the
   biometric device, and every raw time punch (from the device import or web clock-in). */
function ensure_biometrics(): void
{
    static $checked = false;
    if ($checked) return;
    $has = q("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = ? AND table_name = 'employees' AND column_name = 'biometric_id'", [DB_NAME])->fetchColumn();
    if (!$has) q('ALTER TABLE employees ADD COLUMN biometric_id VARCHAR(30) NULL, ADD UNIQUE KEY uq_employees_biometric (biometric_id)');
    // Check first: in MySQL any CREATE TABLE, even "IF NOT EXISTS" on an existing table,
    // silently commits an open transaction.
    $exists = q("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = ? AND table_name = 'attendance_punches'", [DB_NAME])->fetchColumn();
    if (!$exists) db()->exec("CREATE TABLE attendance_punches (
        id INT AUTO_INCREMENT PRIMARY KEY, emp_id INT NOT NULL, punched_at DATETIME NOT NULL,
        source VARCHAR(20) NOT NULL DEFAULT 'biometric', created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_punch (emp_id, punched_at), INDEX idx_punch_time (punched_at),
        CONSTRAINT fk_punch_emp FOREIGN KEY (emp_id) REFERENCES employees(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $checked = true;
}

/* Company updates that HR posts for everyone (shown on the employee Overview). */
function ensure_announcements(): void
{
    static $checked = false;
    if ($checked) return;
    // Check first: CREATE TABLE would silently commit an open transaction.
    $exists = q("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = ? AND table_name = 'announcements'", [DB_NAME])->fetchColumn();
    if (!$exists) db()->exec("CREATE TABLE announcements (
        id INT AUTO_INCREMENT PRIMARY KEY, title VARCHAR(120) NOT NULL, body VARCHAR(500) NOT NULL DEFAULT '',
        created_by INT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        CONSTRAINT fk_announcement_user FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    // Calendar events are HR-only unless HR ticks "Show on employees' schedule".
    $col = q("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = ? AND table_name = 'events' AND column_name = 'for_employees'", [DB_NAME])->fetchColumn();
    if (!$col) q('ALTER TABLE events ADD COLUMN for_employees TINYINT(1) NOT NULL DEFAULT 0');
    // When an event was added, so employees are told of new ones (employee_updates). Older events have none.
    $col = q("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = ? AND table_name = 'events' AND column_name = 'created_at'", [DB_NAME])->fetchColumn();
    if (!$col) q('ALTER TABLE events ADD COLUMN created_at DATETIME NULL');
    $col = q("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = ? AND table_name = 'events' AND column_name = 'importance'", [DB_NAME])->fetchColumn();
    if (!$col) q("ALTER TABLE events ADD COLUMN importance VARCHAR(10) NOT NULL DEFAULT 'normal'");
    // What made the event: NULL = HR added it (editable), 'special_order' = a signed SO (special_order_add_to_calendar).
    $col = q("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = ? AND table_name = 'events' AND column_name = 'source'", [DB_NAME])->fetchColumn();
    if (!$col) {
        q('ALTER TABLE events ADD COLUMN source VARCHAR(30) NULL');
        q("UPDATE events SET source = 'special_order' WHERE created_at IS NULL AND title LIKE 'SO %'"); // SO events made before the column
    }
    // Who added it: they aren't notified of their own event (calendar_event_updates).
    $col = q("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = ? AND table_name = 'events' AND column_name = 'created_by'", [DB_NAME])->fetchColumn();
    if (!$col) q('ALTER TABLE events ADD COLUMN created_by INT NULL');
    // A no-work day (a sudden break, an office party): nobody is counted absent (dtr_day_off).
    $col = q("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = ? AND table_name = 'events' AND column_name = 'no_work'", [DB_NAME])->fetchColumn();
    if (!$col) q('ALTER TABLE events ADD COLUMN no_work TINYINT(1) NOT NULL DEFAULT 0');
    // When HR marked it as done (act_event_done): it stays on the calendar, crossed out.
    $col = q("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = ? AND table_name = 'events' AND column_name = 'done_at'", [DB_NAME])->fetchColumn();
    if (!$col) q('ALTER TABLE events ADD COLUMN done_at DATETIME NULL');
    // Everything on the work calendar is for everyone (HR events, SO events); events from before were sometimes HR's only.
    q('UPDATE events SET for_employees = 1 WHERE for_employees = 0');
    $checked = true;
}

/* Half-day leave and supporting documents on leave requests (older databases stored
   whole days only). Every change is checked first, because DDL commits open transactions. */
function ensure_leave_extras(): void
{
    static $checked = false;
    if ($checked) return;
    $cols = [];
    foreach (q("SELECT COLUMN_NAME, DATA_TYPE FROM information_schema.columns WHERE table_schema = ? AND table_name = 'leave_requests'", [DB_NAME])->fetchAll() as $c) {
        $cols[$c['COLUMN_NAME']] = strtolower($c['DATA_TYPE']);
    }
    if (($cols['days'] ?? 'decimal') !== 'decimal') q('ALTER TABLE leave_requests MODIFY days DECIMAL(5,1) NOT NULL');
    if (!isset($cols['day_length'])) q("ALTER TABLE leave_requests ADD COLUMN day_length VARCHAR(10) NOT NULL DEFAULT 'full'");
    // When it was filed, to the second (was the date only), so the newest request can be listed first.
    if (($cols['created_at'] ?? 'datetime') === 'date') q('ALTER TABLE leave_requests MODIFY created_at DATETIME NOT NULL');
    if (!isset($cols['attachment'])) q('ALTER TABLE leave_requests ADD COLUMN attachment MEDIUMBLOB NULL, ADD COLUMN attachment_name VARCHAR(160) NULL, ADD COLUMN attachment_type VARCHAR(60) NULL');
    if (!isset($cols['detail'])) q("ALTER TABLE leave_requests ADD COLUMN detail VARCHAR(12) NOT NULL DEFAULT '', ADD COLUMN detail_text VARCHAR(100) NOT NULL DEFAULT ''");
    // 6.D Commutation ('requested', 'not' or '' when not asked), and HR's reason when it declines a request.
    if (!isset($cols['commutation'])) q("ALTER TABLE leave_requests ADD COLUMN commutation VARCHAR(12) NOT NULL DEFAULT '', ADD COLUMN decision_note VARCHAR(255) NOT NULL DEFAULT ''");
    // Once: requests filed before holidays and no-work days were left out of the count (leave_days_count) get those days back.
    if (!q("SELECT 1 FROM settings WHERE k = 'leaveDaysRecounted'")->fetchColumn()) {
        foreach (q("SELECT id, start_date, end_date, day_length, days FROM leave_requests WHERE status IN ('pending', 'approved')")->fetchAll() as $l) {
            $days = leave_days_count($l['start_date'], $l['end_date'], $l['day_length'] ?: 'full');
            if ($days < (float) $l['days']) q('UPDATE leave_requests SET days = ? WHERE id = ?', [$days, $l['id']]);
        }
        set_setting('leaveDaysRecounted', date('Y-m-d'));
    }
    // Once: the system's first leave types become the office's (CS Form No. 6). Parental leave follows the PDS's sex
    // at birth (maternity unless it says Male). The old allowances had no CSC basis, so they go back to the defaults.
    if (!q("SELECT 1 FROM settings WHERE k = 'leaveTypesCsc'")->fetchColumn()) {
        foreach (['Annual leave' => 'Vacation leave', 'Personal leave' => 'Special privilege leave', 'Unpaid leave' => 'Leave without pay'] as $old => $new) {
            q('UPDATE leave_requests SET leave_type = ? WHERE leave_type = ?', [$new, $old]);
        }
        foreach (q("SELECT id, emp_id FROM leave_requests WHERE leave_type = 'Parental leave'")->fetchAll() as $l) {
            $sex = function_exists('pds_stored') ? (string) (pds_stored((int) $l['emp_id'])['data']['sex'] ?? '') : '';
            q('UPDATE leave_requests SET leave_type = ? WHERE id = ?', [$sex === 'Male' ? 'Paternity leave' : 'Maternity leave', $l['id']]);
        }
        q("DELETE FROM settings WHERE k = 'allowances'");
        set_setting('leaveTypesCsc', date('Y-m-d'));
    }
    // Once: CDO is 6 days a year, as in the office's leave monitoring workbook (it was 5 before). A value HR changed stays.
    if (!q("SELECT 1 FROM settings WHERE k = 'leaveCdoSix'")->fetchColumn()) {
        $saved = json_decode((string) q("SELECT v FROM settings WHERE k = 'allowances'")->fetchColumn(), true);
        if (is_array($saved) && (float) ($saved[LEAVE_CDO] ?? 0) === 5.0) {
            $saved[LEAVE_CDO] = 6;
            set_setting('allowances', $saved);
        }
        set_setting('leaveCdoSix', date('Y-m-d'));
    }
    ensure_leave_credits();
    $checked = true;
}

/* Whether a table exists. Setup code checks this before CREATE TABLE: in MySQL any CREATE TABLE, even
   "IF NOT EXISTS" on a table that is already there, silently commits an open transaction. */
function db_table_exists(string $table): bool
{
    return (bool) q('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = ? AND table_name = ?', [DB_NAME, $table])->fetchColumn();
}

/* Employees ask HR to fix a missing or wrong time; an approved correction replaces that day's times. */
function ensure_attendance_corrections(): void
{
    static $checked = false;
    if ($checked) return;
    // Check first: CREATE TABLE would silently commit an open transaction.
    $exists = q("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = ? AND table_name = 'attendance_corrections'", [DB_NAME])->fetchColumn();
    if (!$exists) db()->exec("CREATE TABLE attendance_corrections (
        id INT AUTO_INCREMENT PRIMARY KEY, emp_id INT NOT NULL, work_date DATE NOT NULL,
        time_in TIME NULL, time_out TIME NULL, reason VARCHAR(255) NOT NULL,
        status VARCHAR(20) NOT NULL DEFAULT 'pending', created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        decided_at DATETIME NULL, decided_by INT NULL,
        INDEX idx_correction_status (status), INDEX idx_correction_emp_date (emp_id, work_date),
        CONSTRAINT fk_correction_emp FOREIGN KEY (emp_id) REFERENCES employees(id) ON DELETE CASCADE,
        CONSTRAINT fk_correction_user FOREIGN KEY (decided_by) REFERENCES users(id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    // The explanation can be longer now that it is the request's message (up to 1,000 characters).
    if ((int) q("SELECT CHARACTER_MAXIMUM_LENGTH FROM information_schema.columns WHERE table_schema = ? AND table_name = 'attendance_corrections' AND column_name = 'reason'", [DB_NAME])->fetchColumn() < 1000) {
        q('ALTER TABLE attendance_corrections MODIFY reason VARCHAR(1000) NOT NULL');
    }
    // The DTR's four times the employee asks for (correction_asked): morning in/out, afternoon in/out. Older
    // corrections have only time_in / time_out (first check-in, last check-out).
    if (!q("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = ? AND table_name = 'attendance_corrections' AND column_name = 'am_in'", [DB_NAME])->fetchColumn()) {
        q('ALTER TABLE attendance_corrections ADD COLUMN am_in TIME NULL, ADD COLUMN am_out TIME NULL, ADD COLUMN pm_in TIME NULL, ADD COLUMN pm_out TIME NULL');
    }
    // The HR request (Contact HR ticket) the correction was sent as; HR decides it there (api/lib/hr-requests.php).
    if (!q("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = ? AND table_name = 'attendance_corrections' AND column_name = 'hr_request_id'", [DB_NAME])->fetchColumn()) {
        q('ALTER TABLE attendance_corrections ADD COLUMN hr_request_id INT NULL, ADD INDEX idx_correction_request (hr_request_id)');
    }
    $checked = true;
}

/* My profile: personal and emergency details the employee keeps up to date, and documents HR
   shares (for one employee, or everyone when emp_id is NULL) with acknowledgements. */
function ensure_profile_details(): void
{
    static $checked = false;
    if ($checked) return;
    $cols = array_flip(q("SELECT COLUMN_NAME FROM information_schema.columns WHERE table_schema = ? AND table_name = 'employees'", [DB_NAME])->fetchAll(PDO::FETCH_COLUMN));
    $add = [];
    foreach (['preferred_name' => 'VARCHAR(80) NULL', 'personal_email' => 'VARCHAR(160) NULL', 'home_address' => 'VARCHAR(255) NULL',
              'emergency_name' => 'VARCHAR(120) NULL', 'emergency_relationship' => 'VARCHAR(60) NULL', 'emergency_phone' => 'VARCHAR(40) NULL'] as $name => $def) {
        if (!isset($cols[$name])) $add[] = "ADD COLUMN $name $def";
    }
    if ($add) q('ALTER TABLE employees ' . implode(', ', $add));
    // Check first: CREATE TABLE would silently commit an open transaction.
    $tables = array_flip(q("SELECT table_name FROM information_schema.tables WHERE table_schema = ? AND table_name IN ('employee_documents', 'document_acknowledgements')", [DB_NAME])->fetchAll(PDO::FETCH_COLUMN));
    if (!isset($tables['employee_documents'])) db()->exec("CREATE TABLE employee_documents (
        id INT AUTO_INCREMENT PRIMARY KEY, emp_id INT NULL, title VARCHAR(120) NOT NULL, note VARCHAR(160) NOT NULL DEFAULT '',
        requires_ack TINYINT(1) NOT NULL DEFAULT 0, file MEDIUMBLOB NOT NULL, file_name VARCHAR(160) NOT NULL, file_type VARCHAR(60) NOT NULL,
        created_by INT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, INDEX idx_document_emp (emp_id),
        CONSTRAINT fk_document_emp FOREIGN KEY (emp_id) REFERENCES employees(id) ON DELETE CASCADE,
        CONSTRAINT fk_document_user FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    if (!isset($tables['document_acknowledgements'])) db()->exec("CREATE TABLE document_acknowledgements (
        document_id INT NOT NULL, emp_id INT NOT NULL, acknowledged_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (document_id, emp_id),
        CONSTRAINT fk_ack_document FOREIGN KEY (document_id) REFERENCES employee_documents(id) ON DELETE CASCADE,
        CONSTRAINT fk_ack_emp FOREIGN KEY (emp_id) REFERENCES employees(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $checked = true;
}

/* "½ day", "1 day", "2.5 days" */
function days_label($days): string
{
    $d = (float) $days;
    if ($d == 0.5) return '½ day';
    $n = $d == floor($d) ? (string) (int) $d : rtrim(rtrim(number_format($d, 1), '0'), '.');
    return $n . ($d == 1 ? ' day' : ' days');
}

function is_admin(array $user): bool
{
    return ($user['accountRole'] ?? null) === 'admin';
}

/* Adds employee-account columns to databases created before employee logins existed. */
function ensure_account_columns(): void
{
    static $checked = false;
    if ($checked) return;
    $columns = array_flip(q('SELECT COLUMN_NAME FROM information_schema.columns WHERE table_schema = ? AND table_name = ?', [DB_NAME, 'users'])->fetchAll(PDO::FETCH_COLUMN));
    if (!isset($columns['account_role'])) q("ALTER TABLE users ADD COLUMN account_role VARCHAR(20) NOT NULL DEFAULT 'admin'");
    if (!isset($columns['must_change_password'])) q('ALTER TABLE users ADD COLUMN must_change_password TINYINT(1) NOT NULL DEFAULT 0');
    if (!isset($columns['employee_id'])) q('ALTER TABLE users ADD COLUMN employee_id INT NULL, ADD UNIQUE KEY uq_users_employee (employee_id)');
    foreach (['session_token_hash' => 'CHAR(64) NULL', 'session_expires_at' => 'DATETIME(6) NULL'] as $column => $definition) {
        if (isset($columns[$column])) continue;
        try {
            q("ALTER TABLE users ADD COLUMN $column $definition");
        } catch (PDOException $e) {
            // Another request can add the column between the metadata query and ALTER.
            if ((int) ($e->errorInfo[1] ?? 0) !== 1060) throw $e;
        }
    }
    $hasFk = (int) q("SELECT COUNT(*) FROM information_schema.table_constraints WHERE table_schema = ? AND table_name = 'users' AND constraint_name = 'fk_users_employee'", [DB_NAME])->fetchColumn();
    if (!$hasFk) {
        q("DELETE FROM users WHERE account_role = 'employee' AND (employee_id IS NULL OR employee_id NOT IN (SELECT id FROM employees))");
        q('ALTER TABLE users ADD CONSTRAINT fk_users_employee FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE');
    }
    $checked = true;
}

function ensure_profile_image_columns(): void
{
    static $checked = false;
    if ($checked) return;
    $columns = q('SELECT COLUMN_NAME FROM information_schema.columns WHERE table_schema = ? AND table_name = ?', [DB_NAME, 'users'])->fetchAll(PDO::FETCH_COLUMN);
    $columns = array_flip($columns);
    foreach (['profile_image' => 'MEDIUMBLOB NULL', 'profile_image_type' => 'VARCHAR(30) NULL', 'profile_image_updated_at' => 'DATETIME NULL'] as $name => $definition) {
        if (!isset($columns[$name])) q("ALTER TABLE users ADD COLUMN $name $definition");
    }
    $checked = true;
}

function ensure_employee_requests_table(): void
{
    static $checked = false;
    if ($checked) return;
    $exists = q('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = ? AND table_name = ?', [DB_NAME, 'employee_requests'])->fetchColumn();
    if (!$exists) {
        db()->exec("CREATE TABLE employee_requests (
            id INT AUTO_INCREMENT PRIMARY KEY, emp_id INT NOT NULL, request_type VARCHAR(24) NOT NULL, coe_document_id INT NULL,
            purpose VARCHAR(160) NOT NULL, destination VARCHAR(160) NOT NULL DEFAULT '',
            start_date DATE NOT NULL, end_date DATE NULL, details VARCHAR(1000) NOT NULL DEFAULT '',
            status VARCHAR(20) NOT NULL DEFAULT 'pending', decision_role VARCHAR(24) NULL,
            decided_by_user_id INT NULL, decided_by_employee_id INT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, decided_at DATETIME NULL,
            INDEX idx_employee_request_status (status), INDEX idx_employee_request_emp (emp_id),
            CONSTRAINT fk_employee_request_emp FOREIGN KEY (emp_id) REFERENCES employees(id) ON DELETE CASCADE,
            CONSTRAINT fk_employee_request_user FOREIGN KEY (decided_by_user_id) REFERENCES users(id) ON DELETE SET NULL,
            CONSTRAINT fk_employee_request_reviewer FOREIGN KEY (decided_by_employee_id) REFERENCES employees(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }
    if ($exists && !q("SELECT 1 FROM information_schema.columns WHERE table_schema=? AND table_name='employee_requests' AND column_name='coe_document_id'", [DB_NAME])->fetchColumn()) {
        try {
            q('ALTER TABLE employee_requests ADD COLUMN coe_document_id INT NULL');
        } catch (PDOException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) !== 1060) throw $e;
        }
    }
    $checked = true;
}

/* Each employee's salary grade (SG 1–33), set by HR on Employment & access. Added for databases created before
   it existed, and filled in once from the current job in each Personal Data Sheet ("11-1" is SG 11, step 1), then
   (also once) from the position of those still without one. After that save_employee keeps it in step with the position. */
function ensure_salary_grade(): void
{
    static $checked = false;
    if ($checked) return;
    $checked = true;
    if (q("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = ? AND table_name = 'employees' AND column_name = 'salary_grade'", [DB_NAME])->fetchColumn()) {
        fill_salary_grades_from_positions();
        return;
    }
    q('ALTER TABLE employees ADD COLUMN salary_grade TINYINT UNSIGNED NULL');
    if (!db_table_exists('employee_pds')) {
        fill_salary_grades_from_positions();
        return;
    }
    foreach (q('SELECT emp_id, data FROM employee_pds')->fetchAll() as $row) {
        $data = json_decode((string) $row['data'], true);
        foreach ((array) ($data['work'] ?? []) as $job) {
            if (preg_match('/^(\d{1,2})-/', (string) ($job['payGrade'] ?? ''), $m) && (int) $m[1] >= 1 && (int) $m[1] <= 33) {
                q('UPDATE employees SET salary_grade = ? WHERE id = ?', [(int) $m[1], $row['emp_id']]);
                break;
            }
        }
    }
    fill_salary_grades_from_positions();
}

/* 'salary-grades-filled' is 1 where only Regular and Co-Term staff were filled in: the others are done then, and 2 means everyone was. */
function fill_salary_grades_from_positions(): void
{
    $filled = (int) q("SELECT v FROM settings WHERE k = 'salary-grades-filled'")->fetchColumn();
    if ($filled >= 2) return;
    foreach (q('SELECT id, title, emp_type FROM employees WHERE salary_grade IS NULL')->fetchAll() as $e) {
        if ($filled === 1 && in_array($e['emp_type'], ['Regular', 'Co-Term'], true)) continue; // HR may have cleared it since
        $grade = position_salary_grade((string) $e['title']);
        if ($grade !== null) q('UPDATE employees SET salary_grade = ? WHERE id = ? AND salary_grade IS NULL', [$grade, $e['id']]);
    }
    q("INSERT INTO settings (k, v) VALUES ('salary-grades-filled', '2') ON DUPLICATE KEY UPDATE v = '2'");
}

/* Who verified a COE request (a focal person, SG 11 and above) and when. HR sends the certificate only once it's verified. */
function ensure_coe_verification(): void
{
    static $checked = false;
    if ($checked) return;
    $checked = true;
    ensure_employee_requests_table();
    if (q("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = ? AND table_name = 'employee_requests' AND column_name = 'coe_verified_at'", [DB_NAME])->fetchColumn()) return;
    q("ALTER TABLE employee_requests ADD COLUMN coe_verified_at DATETIME NULL, ADD COLUMN coe_verified_by INT NULL, ADD COLUMN coe_verified_name VARCHAR(160) NOT NULL DEFAULT ''");
}

function require_user(): array
{
    $u = current_user();
    if (!$u) fail('Your session has ended. Sign in again.', 401);
    return $u;
}

/* ---------- Settings ---------- */
function default_settings(): array
{
    return [
        'company' => 'Philippine Statistics Authority',
        'workspace' => 'PSO Misamis Oriental', // office name, under the agency name in the sidebar
        'currency' => 'PHP',
        // Days a year per leave type (CSC rules; HR can change them in Settings).
        'allowances' => [
            'Vacation leave' => 15, 'Mandatory/forced leave' => 5, 'Sick leave' => 15, 'Maternity leave' => 105, 'Paternity leave' => 7,
            'Special privilege leave' => 3, 'Solo parent leave' => 7, 'Study leave' => 180, '10-day VAWC leave' => 10,
            'Rehabilitation privilege' => 180, 'Special leave benefits for women' => 60, 'Special emergency (calamity) leave' => 5,
            'Adoption leave' => 60, 'Wellness leave' => 5, LEAVE_CDO => 6, LEAVE_CTO => 0, 'Leave without pay' => 30,
        ],
        // Who signs the printed leave forms besides the HR Head (7.A / noted by) and the Office Head (7.C, approved by).
        'leaveRecommenderName' => 'JERWIN A. ASIÑERO', // 7.B Recommendation
        'leaveRecommenderTitle' => 'Senior Statistical Specialist',
        'useChapterPresident' => 'JERWIN A. ASIÑERO', // CDO form: verified by the USE Chapter President
        'selfEmpId' => null,
        'supervisorId' => null,
        'workStart' => '08:00', // office hours, shown as each employee's schedule
        'workEnd' => '17:00',
        'soNumberStart' => [], // per year, the first number the system may give: ['2027' => 15] (special_order_next_number)
    ];
}

function settings(): array
{
    $s = default_settings();
    foreach (q('SELECT k, v FROM settings')->fetchAll() as $row) {
        if (!array_key_exists($row['k'], $s)) continue;
        $s[$row['k']] = json_decode($row['v'], true);
    }
    // The starting template's placeholder office name.
    if ($s['workspace'] === 'People workspace') $s['workspace'] = default_settings()['workspace'];
    // Every leave type has an allowance, in LEAVE_TYPES order, even one added after HR last saved Settings.
    $saved = is_array($s['allowances']) ? $s['allowances'] : [];
    $s['allowances'] = [];
    foreach (LEAVE_TYPES as $t) $s['allowances'][$t] = $saved[$t] ?? default_settings()['allowances'][$t];
    return $s;
}

function set_setting(string $k, $v): void
{
    q('INSERT INTO settings (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)', [$k, json_encode($v)]);
}

/* ---------- Input helpers ---------- */
function str_in(array $in, string $key, int $max = 255, bool $required = true, string $label = ''): string
{
    $v = trim((string) ($in[$key] ?? ''));
    if ($required && $v === '') fail(($label ?: ucfirst($key)) . ' is required.', 422, $key);
    if (mb_strlen($v) > $max) fail(($label ?: ucfirst($key)) . " must be $max characters or fewer.", 422, $key);
    return $v;
}

function date_in(array $in, string $key, bool $required = true, string $label = 'Date'): ?string
{
    $v = trim((string) ($in[$key] ?? ''));
    if ($v === '') {
        if ($required) fail("$label is required.", 422, $key);
        return null;
    }
    $d = DateTime::createFromFormat('!Y-m-d', $v);
    if (!$d || $d->format('Y-m-d') !== $v) fail("$label must be a valid date.", 422, $key);
    return $v;
}

function time_in(array $in, string $key): ?string
{
    $v = trim((string) ($in[$key] ?? ''));
    if ($v === '') return null;
    if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $v)) fail('Times must look like 09:30.', 422, $key);
    return $v;
}

function int_in(array $in, string $key, bool $required = true): ?int
{
    $v = $in[$key] ?? null;
    if ($v === null || $v === '') {
        if ($required) fail(ucfirst($key) . ' is required.');
        return null;
    }
    if (!is_numeric($v)) fail(ucfirst($key) . ' must be a number.');
    return (int) $v;
}

function one_of(string $v, array $allowed, string $label): string
{
    if (!in_array($v, $allowed, true)) fail("$label is not valid.");
    return $v;
}

/* Philippine phone numbers, stored as +63 917 123 4567 / +63 2 8123 4567 / +63 32 123 4567.
   Accepts 09171234567, 0917-123-4567, +639171234567, (02) 8123 4567, (032) 123 4567 … */
function ph_phone(string $raw, ?string $field = null): string
{
    $raw = trim($raw);
    if ($raw === '') return '';
    $d = preg_replace('/[\s\-().]/', '', $raw);
    if (preg_match('/^(?:\+?63|0)?(9\d{9})$/', $d, $m)) {
        $n = $m[1];
        return '+63 ' . substr($n, 0, 3) . ' ' . substr($n, 3, 3) . ' ' . substr($n, 6);
    }
    if (preg_match('/^(?:\+?63|0)(2\d{8})$/', $d, $m)) {
        $n = $m[1];
        return '+63 2 ' . substr($n, 1, 4) . ' ' . substr($n, 5);
    }
    if (preg_match('/^(?:\+?63|0)([3-8]\d{8})$/', $d, $m)) {
        $n = $m[1];
        return '+63 ' . substr($n, 0, 2) . ' ' . substr($n, 2, 3) . ' ' . substr($n, 5);
    }
    fail('Enter a Philippine number, like 0917 123 4567 or (02) 8123 4567.', 422, $field);
}

function today(): string
{
    return date('Y-m-d');
}

function period_end(string $period): string
{
    return (new DateTime($period . '-01'))->format('Y-m-t');
}

require_once __DIR__ . '/roles.php';
require_once __DIR__ . '/system-log.php';
require_once __DIR__ . '/record-changes.php';
require_once __DIR__ . '/request-actors.php';
require_once __DIR__ . '/leave-credits.php';
require_once __DIR__ . '/leave-import.php';
require_once __DIR__ . '/employee-template.php';
