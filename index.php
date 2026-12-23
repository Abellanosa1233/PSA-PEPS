<?php
declare(strict_types=1);

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
if (PHP_VERSION_ID < 70200) {
    http_response_code(503);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'HRMS requires PHP 7.2 or newer. Apache is running PHP ', PHP_VERSION,
        '. Start Apache from an XAMPP installation that includes PHP 7.2 or newer.';
    exit;
}
require_once __DIR__ . '/api/lib/bootstrap.php';
require __DIR__ . '/api/lib/seed.php';
require __DIR__ . '/api/lib/state.php';
require __DIR__ . '/api/lib/actions.php';
require __DIR__ . '/api/lib/special-orders.php';
require __DIR__ . '/api/lib/messages.php';
require __DIR__ . '/api/lib/email-notify.php';
require __DIR__ . '/api/lib/hr-requests.php';
require __DIR__ . '/api/lib/pds.php';
require __DIR__ . '/api/lib/chat.php';
require __DIR__ . '/api/lib/dispatch.php';
require __DIR__ . '/api/lib/web.php';

$pages = [
    'overview' => 'Overview', 'attendance' => 'Attendance',
    'time-off' => 'Time off', 'special-orders' => 'Special Orders', 'recruitment' => 'Recruitment',
    'special-order-print' => 'Special Order', // printable SO/RTA (HR, or an employee listed on it)
    'special-order-edit' => 'Special Order (SO/RTA)', // the employee, then the Secretary, types on the SO/RTA itself
    'special-order-request' => 'Request Special Order', // employee fills in the blanks on the SO
    'special-order-file' => 'Signed Special Order', // the stored signed copy (HR, or the employee it was issued to)
    'reports' => 'Reports', 'supervisor' => 'Team',
    'system-log' => 'System log', // who changed what (Office Head, HR Head, Admin / HR)
    'preferences' => 'Settings', 'help' => 'Help & resources',
    'dtr' => 'Daily Time Record',
    'attendance-calendar' => 'Attendance calendar', // a month of attendance (HR: everyone or one person; employee: their own)
    'pds' => 'Personal Data Sheet', // the employee's PDS (HR: any employee; employee: their own). Draft layout for now
    'record-change' => 'Changes to details', // before/after of a change to someone's details, to proofread (api/lib/record-changes.php)
    'work-calendar' => 'Work calendar',
    // Employee-account pages
    'my-time-off' => 'My time off', 'my-attendance' => 'My attendance', 'my-profile' => 'My profile',
    'request-leave' => 'Request leave',
    'leave-form' => 'Application for Leave', // printable CS Form No. 6 for one leave request (HR, or the employee who sent it)
    'coe-requests' => 'Certificate of Employment', // HR's COE list; same sidebar name as the employee's COE page
    'my-coe' => 'Certificate of Employment', // employee: request a COE and see your requests
    'messages' => 'Mail', // internal mail between HR and employees: subjects, attachments, email alerts and replies
    // Chat lives at "messenger": the free host (InfinityFree) blocks any web address containing "chat".
    'messenger' => 'Chat', // instant messenger: one-to-one and group chats (api/lib/chat.php)
    'messenger-file' => 'Chat file', // a picture or file sent in a chat, for its members only
    'message' => 'Message', // one conversation
    'message-file' => 'Message attachment', // download, for the sender or recipient only
    'contact-hr' => 'Contact HR', // employee: requests to the whole HR team (api/lib/hr-requests.php)
    'hr-requests' => 'HR requests', // HR: answer what employees sent through Contact HR
    'hr-request-file' => 'HR request attachment', // for the employee who sent it, or HR
    'coe-certificate' => 'Certificate of Employment',
    'document' => 'Document', // a document HR shared (My profile)
    'leave-file' => 'Leave attachment', // download of a supporting document (HR, or the employee who sent it)
];
$employeeOnlyPages = ['my-time-off', 'my-attendance', 'my-profile', 'request-leave', 'special-order-request', 'my-coe', 'contact-hr'];
$path = rawurldecode(explode('?', $_SERVER['REQUEST_URI'] ?? '', 2)[0]);
$route = basename($path);
// The Employees page was folded into the Personal Data Sheet: its list is the PDS list, and an employee's profile
// is their PDS's "Employment & access" tab. Old links and bookmarks go there.
if ($route === 'employees') {
    $query = $_GET;
    if (!empty($query['id']) && !isset($query['edit'])) $query['tab'] = 'record';
    header('Location: pds' . ($query ? '?' . http_build_query($query) : ''), true, 301);
    exit;
}
// The old "Personal" page (pick an employee, see their attendance, leave and orders) was removed: My profile replaces it.
if ($route === 'self-service') {
    header('Location: my-profile', true, 301);
    exit;
}
$entry = $path === '' || substr($path, -1) === '/' || $route === 'index.php';
$legacyPage = $_GET['page'] ?? null;
$page = $entry ? (is_string($legacyPage) ? $legacyPage : 'overview') : ($route === 'settings' ? 'preferences' : $route);
if (!isset($pages[$page])) $page = 'overview';
$method = $_SERVER['REQUEST_METHOD'];
if ($entry && ($method === 'GET' || $method === 'HEAD') && ($legacyPage !== null || $route === 'index.php')) {
    $parameters = $_GET;
    unset($parameters['page']);
    header('Location: ' . page_url($page, $parameters), true, 302);
    exit;
}
$user = null;
$state = null;
$error = '';
$notice = '';
$errorLevel = 'failure';
$errorField = null;
$formError = [];
$isPost = $method === 'POST';
$query = array_intersect_key($_GET, array_flip(['id', 'date', 'q', 'department', 'status', 'month', 'emp', 'half', 'type', 'todayStatus', 'week', 'p', 'archive', 'candidate', 'candidates', 'rolesPage', 'leavePage', 'requestPage', 'orderRequestPage', 'stage', 'topic', 'via', 'tab',
    'section', 'balCat', 'balName', 'balType', 'balYear', 'balShow', 'balPage'])); // Time off › Leave balances and its filters
$screen = 'Sign in';
$theme = 'light';
// Bring in email replies to system messages, at most every 2 minutes and on any page (even the sign-in
// page), so they arrive whether or not the person ever signs in. tools/check-email-replies.php does the
// same on a schedule. Never stops the page if Gmail can't be reached.
try {
    if (installed()) message_poll_if_due();
} catch (Throwable $e) {
    error_log((string) $e);
}
/* The signed-in account for the live checks below, without extending the sign-in, so an open tab
   doesn't keep an idle account signed in forever. 0 when signed out (or an offboarded employee). */
function quiet_signed_in_user_id(): int
{
    start_session();
    $uid = (int) ($_SESSION['uid'] ?? 0);
    $ok = $uid && installed() && account_session_status() === 'active';
    session_write_close();
    if (!$ok) return 0;
    $account = q('SELECT u.account_role, e.status FROM users u LEFT JOIN employees e ON e.id = u.employee_id WHERE u.id = ?', [$uid])->fetch();
    return $account && ($account['account_role'] === 'admin'
        || ($account['account_role'] === 'employee' && $account['status'] === 'Active')) ? $uid : 0;
}
if (!$entry && $route === 'coe-scan') {
    require __DIR__ . '/api/coe-scan-web.php';
    exit;
}
if (!$entry && $route === 'notification-read' && $method === 'POST') {
    // Marks bell notifications read (views/partials/notification-bell.php): the one opened, or all shown.
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    try {
        $readUser = current_user(false);
        $token = (string) ($_SESSION['web_csrf'] ?? '');
        session_write_close();
        if (!$readUser || $token === '' || !hash_equals($token, (string) ($_POST['_token'] ?? ''))) {
            http_response_code(403);
            echo '{"ok":false}';
            exit;
        }
        notification_mark_read((int) $readUser['id'], (array) ($_POST['keys'] ?? []));
        echo '{"ok":true}';
    } catch (Throwable $e) {
        error_log((string) $e);
        http_response_code(500);
        echo '{"ok":false}';
    }
    exit;
}
if (!$entry && $route === 'notifications-live') {
    // The notification bell, re-rendered (views/partials/notification-bell.php), plus the sidebar's request counts,
    // for assets/js/messages-live.js. Doesn't extend the sign-in.
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    try {
        $liveUser = current_user(false);
        session_write_close();
        if (!$liveUser) {
            http_response_code(401);
            echo '{"signedIn":false}';
            exit;
        }
        $version = bell_version(); // before reading the data, so a change meanwhile is fetched next time
        $bell = notification_data(build_state($liveUser), $liveUser);
        ob_start();
        notification_bell($bell);
        $counts = $bell['documentRole'] ? [] : [
            $bell['reviewPage'] => $bell['pendingCount'] - count($bell['pendingCorrections']),
            'attendance' => count($bell['pendingCorrections']),
        ];
        if (is_admin($liveUser)) $counts += ['special-orders' => $bell['openSpecialOrders'], 'coe-requests' => $bell['openCoeRequests']]; // the Secretary has these too
        echo json_encode(['signedIn' => true, 'html' => ob_get_clean(), 'counts' => $counts, 'version' => $version]);
    } catch (Throwable $e) {
        error_log((string) $e);
        http_response_code(500);
        echo '{"error":true}';
    }
    exit;
}
if (!$entry && $route === 'attendance-live') {
    // "Who is in today" on HR's Attendance page (views/partials/attendance-present.php), refreshed every minute by that
    // page. Doesn't extend the sign-in.
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    try {
        $liveUser = current_user(false);
        session_write_close();
        if (!$liveUser || !is_admin($liveUser)) {
            http_response_code($liveUser ? 403 : 401);
            echo $liveUser ? '{"error":true}' : '{"signedIn":false}';
            exit;
        }
        require_once __DIR__ . '/views/partials/attendance-present.php';
        ob_start();
        attendance_presence_card(attendance_presence(build_state($liveUser)));
        echo json_encode(['signedIn' => true, 'html' => ob_get_clean()]);
    } catch (Throwable $e) {
        error_log((string) $e);
        http_response_code(500);
        echo '{"error":true}';
    }
    exit;
}
if (!$entry && $route === 'leave-days-live') {
    // Request leave (views/pages/request-leave.php): counts 6.C again when the dates or day length change, with the
    // signed-in employee's own balances for that year. Saves nothing.
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    try {
        $liveUser = current_user(false);
        session_write_close();
        $empId = (int) ($liveUser['employeeId'] ?? 0);
        if (!$empId) {
            http_response_code($liveUser ? 403 : 401);
            echo '{"signedIn":false}';
            exit;
        }
        $start = date_in($_GET, 'start', true, 'First day');
        $end = date_in($_GET, 'end', true, 'Last day');
        $dayLength = one_of((string) ($_GET['dayLength'] ?? 'full'), ['full', 'am', 'pm'], 'Day length');
        [$days, $note] = leave_request_count($start, $end, $dayLength);
        echo json_encode(['days' => $days, 'note' => $note, 'balances' => leave_request_balances(settings(), leave_rows_for($empId), $empId, substr($start, 0, 4), date('Y-m-d'))]);
    } catch (ApiError $e) {
        http_response_code(422);
        echo json_encode(['error' => $e->getMessage()]);
    } catch (Throwable $e) {
        error_log((string) $e);
        http_response_code(500);
        echo '{"error":true}';
    }
    exit;
}
if (!$entry && $route === 'message-live') {
    // Live Mail and Chat counts (assets/js/messages-live.js), on every page: Mail's unread count and
    // fingerprint, Chat's unread count, and HR requests (hr_request_live_counts), and the notification bell's version (bell_version). Also marks the account online for Chat.
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    try {
        $uid = quiet_signed_in_user_id();
        if (!$uid) {
            http_response_code(401);
            echo '{"signedIn":false}';
            exit;
        }
        chat_touch($uid);
        echo json_encode(['signedIn' => true, 'bell' => bell_version(), 'chatUnread' => chat_unread_total($uid)] + hr_request_live_counts($uid) + message_live_state($uid));
    } catch (Throwable $e) {
        error_log((string) $e);
        http_response_code(500);
        echo '{"error":true}';
    }
    exit;
}
if (!$entry && $route === 'messenger-api') {
    // Chat (assets/js/messenger.js), as JSON. Checking for news doesn't extend the sign-in; sending,
    // typing and managing groups do (they are the person using the system) and need the form token.
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    try {
        if ($method === 'POST') {
            start_session();
            $chatUser = current_user();
            if ($chatUser && !hash_equals((string) ($_SESSION['web_csrf'] ?? ''), (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) {
                http_response_code(403);
                echo json_encode(['error' => 'This page expired. Reload it and try again.']);
                exit;
            }
            session_write_close();
            $chatIn = $_POST;
        } else {
            $uid = quiet_signed_in_user_id();
            $chatUser = $uid ? ['id' => $uid] : null;
            $chatIn = $_GET;
        }
        if (!$chatUser) {
            http_response_code(401);
            echo '{"signedIn":false}';
            exit;
        }
        echo json_encode(chat_api($chatUser, (string) ($chatIn['op'] ?? 'poll'), $chatIn, $method === 'POST'), JSON_UNESCAPED_UNICODE);
    } catch (ApiError $e) {
        http_response_code($e->status >= 400 && $e->status < 600 ? $e->status : 422);
        echo json_encode(['error' => $e->getMessage()]);
    } catch (Throwable $e) {
        error_log((string) $e);
        http_response_code(500);
        echo json_encode(['error' => 'Something went wrong. Try again.']);
    }
    exit;
}
try {
    start_session();
    if (!isset($_SESSION['web_csrf'])) $_SESSION['web_csrf'] = bin2hex(random_bytes(32));
    $theme = $_SESSION['web_theme'] ?? 'light';
    // A notification from the other workspace (views/partials/notification-bell.php) opens in that workspace.
    if (!$isPost && in_array($_GET['workspace'] ?? '', ['hr', 'self'], true)) {
        $_SESSION['workspace'] = $_GET['workspace'];
        $rest = $_GET;
        unset($rest['workspace']);
        header('Location: ' . strtok($_SERVER['REQUEST_URI'], '?') . ($rest ? '?' . http_build_query($rest) : ''), true, 302);
        exit;
    }
    $user = current_user();
    if (!$user && !empty($_SESSION['account_session_replaced'])) {
        unset($_SESSION['account_session_replaced']);
        if (!isset($_GET['sessionEnded'])) {
            $sessionReplaced = true;
            require __DIR__ . '/views/layouts/site.php';
            exit;
        }
    }
    if ($user && !is_admin($user)) {
        // Employee accounts only see their own pages (and their team, if they supervise anyone).
        $pages['supervisor'] = 'Team';
        if ($page === 'preferences') {
            if (!$isPost) {
                header('Location: ' . page_url('my-profile'), true, 302);
                exit;
            }
            $page = 'my-profile';
        }
        $allowedPages = array_merge(['overview', 'help', 'dtr', 'attendance-calendar', 'pds', 'record-change', 'leave-file', 'leave-form', 'document', 'work-calendar', 'special-orders', 'special-order-file', 'special-order-print', 'special-order-edit', 'messages', 'message', 'message-file', 'messenger', 'messenger-file', 'hr-request-file'], $employeeOnlyPages);
        if ($user['hasTeam']) $allowedPages[] = 'supervisor';
        if (!in_array($page, $allowedPages, true)) {
            if (!$isPost) {
                header('Location: ' . page_url('overview'), true, 302);
                exit;
            }
            $page = 'overview';
        }
    } elseif ($user && !empty($user['staffRole']) && in_array($page, $employeeOnlyPages, true) && !$isPost) {
        // Someone with a role opening one of their own pages (e.g. from a notification): show it in My workspace.
        $_SESSION['workspace'] = 'self';
        header('Location: ' . $_SERVER['REQUEST_URI'], true, 302);
        exit;
    } elseif ($user && is_document_role($user) && !staff_page_allowed($user, $page)) {
        // Secretary / Temporary access: COE and Special Order pages only.
        if (!$isPost) {
            header('Location: ' . page_url('special-orders'), true, 302);
            exit;
        }
        $page = 'special-orders';
    } elseif ($user && in_array($page, $employeeOnlyPages, true) && !$isPost) {
        // An administrator account with no employee record has no personal pages.
        header('Location: ' . page_url('overview'), true, 302);
        exit;
    }
    if ($user && $page === 'system-log' && !can_view_system_log($user) && !$isPost) {
        header('Location: ' . page_url('overview'), true, 302);
        exit;
    }
    if ($user && $page === 'request-leave' && isset($_GET['clear']) && !$isPost) {
        // Cancel on Request leave: forget the half-filled form.
        unset($_SESSION['leave_draft'], $_SESSION['leave_previewed']);
        header('Location: ' . page_url('my-time-off'), true, 302);
        exit;
    }
    if ($user && $page === 'special-orders' && isset($_GET['clear']) && !$isPost) {
        // Cancel on Request Special Order: forget the half-filled request.
        unset($_SESSION['so_draft']);
        header('Location: ' . page_url('special-orders'), true, 302);
        exit;
    }
    if (installed() && !has_users()) ensure_default_admin();
    $screen = !installed() ? 'Install HRMS' : (has_users() ? 'Sign in' : 'Create administrator');
    if ($isPost) {
        unset($_SESSION['web_form_error'], $_SESSION['web_notice']);
        if (!hash_equals($_SESSION['web_csrf'], (string) ($_POST['_token'] ?? ''))) {
            fail('This form expired. Reload the page and try again.', 403);
        }
        $action = (string) ($_POST['_action'] ?? '');
        if ($page === 'request-leave' && ($_POST['_leave_preview'] ?? '') === '1') {
            $action = 'leave.preview';
        }
        if (in_array($action, ['install', 'setup', 'login', 'logout'], true)) {
            account_action($action, $_POST);
            if ($action === 'logout') {
                start_session();
                session_regenerate_id(true);
            }
        } elseif ($action === 'leave.preview') {
            // "Check days & balance": keep what was typed (in the session, not the address bar,
            // since the reason is personal) and show the page again with the numbers worked out.
            require_user();
            $_SESSION['leave_draft'] = array_map('strval', array_intersect_key(array_filter($_POST, 'is_string'), array_flip(['type', 'start', 'end', 'dayLength', 'reason', 'detail', 'detailText', 'commutation'])));
            $_SESSION['leave_previewed'] = true;
            header('Location: ' . page_url('request-leave'), true, 303);
            exit;
        } elseif ($action === 'theme') {
            require_user();
            $_SESSION['web_theme'] = one_of((string) ($_POST['theme'] ?? ''), ['system', 'light', 'dark'], 'Theme');
            if (($_SERVER['HTTP_X_HORIZON_VIEW'] ?? '') === 'theme-toggle') {
                http_response_code(204);
                exit;
            }
        } else {
            $user = require_user();
            $input = $_POST;
            if ($action === 'leave.create' && $page === 'request-leave') {
                // Keep what was typed so a failed submission (e.g. a missing reason) doesn't clear the form.
                $_SESSION['leave_draft'] = array_map('strval', array_intersect_key(array_filter($_POST, 'is_string'), array_flip(['type', 'start', 'end', 'dayLength', 'reason', 'detail', 'detailText', 'commutation'])));
            }
            if (in_array($action, ['employee.request.create', 'specialorder.update'], true) && $page === 'special-order-request') {
                // Keep what was typed on the Special Order so a missing field doesn't clear it.
                $_SESSION['so_draft'] = array_map('strval', array_filter($_POST, 'is_string'));
                $_SESSION['so_draft']['p'] = array_values(array_map('strval', array_filter((array) ($_POST['p'] ?? []), 'is_scalar')));
                foreach (['acc', 'tt'] as $key) {
                    $_SESSION['so_draft'][$key] = array_map('strval', array_filter((array) ($_POST[$key] ?? []), 'is_scalar'));
                }
            }
            authorize_action($action, $input, $user);
            $logBefore = system_log_snapshot($action, $input);
            $changeBefore = record_change_snapshot($action, $input, $user); // for the other side to proofread (api/lib/record-changes.php)
            if ($action === 'profile.photo') $result = act_profile_photo($_FILES['profileImage'] ?? [], $user);
            elseif ($action === 'profile.photo.remove') $result = act_profile_photo_remove($user);
            elseif ($action === 'employee.import') $result = act_employee_import($_FILES['employeeCsv'] ?? []);
            elseif ($action === 'attendance.import') $result = act_attendance_import($_FILES['attendanceCsv'] ?? []);
            elseif ($action === 'attendance.biometrics') $result = act_attendance_biometrics($_FILES['biometricLog'] ?? []);
            elseif ($action === 'leave.import.preview') $result = act_leave_import_preview($_FILES['workbook'] ?? []); // api/lib/leave-import.php
            elseif ($action === 'specialorder.sign') $result = act_special_order_sign($input, $user, leave_attachment_upload($_FILES['signedFile'] ?? [], 'signedFile'));
            elseif ($action === 'message.send') $result = act_message_send($input, $user, message_attachment_upload($_FILES['attachment'] ?? []));
            elseif ($action === 'correction.create') $result = act_correction_create($input, $user, message_attachment_upload($_FILES['attachment'] ?? [])); // sent as an HR request, with the file
            elseif ($action === 'hrrequest.send') $result = act_hr_request_send($input, $user, message_attachment_upload($_FILES['attachment'] ?? []));
            elseif ($action === 'hrrequest.reply') $result = act_hr_request_reply($input, $user, message_attachment_upload($_FILES['attachment'] ?? []));
            elseif ($action === 'specialorder.generate') $result = act_special_order_generate($input, $user, is_admin($user) ? leave_attachment_upload($_FILES['soHeaderLogo'] ?? [], 'soHeaderLogo', 5) : null); // the header logo is HR's
            elseif ($action === 'document.upload') $result = act_document_upload($input, $user, leave_attachment_upload($_FILES['document'] ?? [], 'document'));
            elseif ($action === 'coe.send') $result = act_coe_send($input, $user, leave_attachment_upload($_FILES['certificatePdf'] ?? [], 'certificatePdf', COE_PDF_MAX_MB));
            elseif ($action === 'leave.create') {
                ensure_request_actors();
                $result = act_leave_create($input, $user, leave_attachment_upload($_FILES['attachment'] ?? []));
                if ($page === 'request-leave') unset($_SESSION['leave_draft']);
            } else {
                $handler = action_handler($action);
                ensure_request_actors(); // before any action's transaction: the columns for who filed a request (request-actors.php)
                $result = record_change_held($action, $user) ? record_change_hold($action, $handler, $input, $user) : $handler($input, $user); // an employee's own edit waits for HR
                if (in_array($action, ['employee.request.create', 'specialorder.update'], true) && $page === 'special-order-request') unset($_SESSION['so_draft']);
            }
            system_log_record($action, $input, $user, $result, $logBefore);
            record_change_record($action, $user, $changeBefore);
            bell_touch($action);
            email_notify($action, $input, $user, $result); // sent after the page is answered
        }
        if ($action !== 'theme' && ($result['changed'] ?? true) !== false) {
            if ($action === 'logout') unset($_SESSION['web_notice']);
            elseif ($action === 'employee.import') $_SESSION['web_notice'] = ($result['imported'] ? $result['imported'] . ' new employee' . ($result['imported'] === 1 ? '' : 's') . ' added.' : 'No new employees to add.')
                . ($result['skipped'] ? ' ' . $result['skipped'] . ' ' . ($result['skipped'] === 1 ? 'was' : 'were') . ' already on record and left as ' . ($result['skipped'] === 1 ? 'it was' : 'they were') . '.' : '');
            elseif ($action === 'attendance.import') $_SESSION['web_notice'] = $result['imported'] . ' attendance record' . ($result['imported'] === 1 ? '' : 's') . ' imported successfully.';
            elseif ($action === 'attendance.biometrics') $_SESSION['web_notice'] = biometric_import_message($result);
            elseif ($action === 'leave.import.preview') $_SESSION['web_notice'] = 'Workbook read: ' . $result['people'] . ' people, ' . $result['matched'] . ' matched to employees. Check the matches below, then import.';
            elseif ($action === 'leave.import.apply') $_SESSION['web_notice'] = 'Workbook imported: credits for ' . $result['credits'] . ' employee' . ($result['credits'] === 1 ? '' : 's') . ', ' . $result['leaves'] . ' leave record' . ($result['leaves'] === 1 ? '' : 's') . ' and ' . $result['coc'] . ' COC batch' . ($result['coc'] === 1 ? '' : 'es') . ($result['skipped'] ? '. ' . $result['skipped'] . ' leave record' . ($result['skipped'] === 1 ? ' was' : 's were') . ' already on record and left as they were' : '') . '.';
            elseif ($action === 'leave.import.cancel') $_SESSION['web_notice'] = 'Workbook import discarded. Nothing was changed.';
            elseif ($action === 'specialorder.sign') $_SESSION['web_notice'] = special_order_message($result);
            elseif ($action === 'specialorder.email') $_SESSION['web_notice'] = special_order_email_message($result);
            elseif ($action === 'signedcopy.reopen') $_SESSION['web_notice'] = ($result['type'] === 'coe' ? 'COE' : 'Special Order') . ' reopened. It’s back in Open requests, ready for the correct signed copy.';
            elseif ($action === 'coe.send') $_SESSION['web_notice'] = is_admin($user)
                ? 'Signed COE saved' . ($result['emailError'] === null ? ' and emailed to the employee.' : '. Email failed. ' . $result['emailError'])
                : 'Signed COE saved. You can open it here any time' . ($result['emailError'] === null ? ', and a copy was emailed to you.' : '.');
            elseif ($action === 'email.settings') $_SESSION['web_notice'] = 'Email notifications are ' . ($result['on'] ? 'on.' : 'off.');
            elseif ($action === 'email.test') $_SESSION['web_notice'] = 'Test email sent to ' . $result['to'] . '. Check the inbox, and the spam folder too.';
            elseif ($action === 'profile.notify.save') $_SESSION['web_notice'] = !empty($input['on']) ? 'You’ll get email notifications.' : 'You’ll no longer get email notifications. They still show under the bell.';
            elseif ($action === 'specialorder.update') $_SESSION['web_notice'] = 'Special Order request updated.';
            elseif ($action === 'specialorder.review') $_SESSION['web_notice'] = 'Special Order approved. Print it for the CSS’s signature, then scan and send the signed copy.';
            elseif ($action === 'specialorder.return') $_SESSION['web_notice'] = 'Special Order returned to the employee, with your note.';
            elseif ($action === 'role.set') $_SESSION['web_notice'] = $result['name'] . '’s system access is now: ' . $result['role'] . '.';
            elseif ($action === 'role.transfer') $_SESSION['web_notice'] = 'Transfer to ' . $result['name'] . ' sent. It takes effect once the Office Head approves it.';
            elseif ($action === 'role.stepdown') $_SESSION['web_notice'] = 'You stepped down as ' . $result['from'] . '. Your system access is now: ' . $result['role'] . '.';
            elseif ($action === 'role.office.stepdown') $_SESSION['web_notice'] = 'You stepped down as Office Head.' . ($result['leaving'] ? ' You are offboarded as of ' . $result['lastDay'] . '.' : ' You are now ' . $result['next'] . '.') . ' The Super Admin or a Developer appoints the next Office Head.';
            elseif ($action === 'role.office.handover') $_SESSION['web_notice'] = $result['name'] . ' is now the ' . OFFICE_HEAD_POSITION . ' and Office Head.' . ($result['outgoing'] !== '' ? ' ' . $result['outgoing'] . ($result['leaving'] ? ' is offboarded as of ' . $result['lastDay'] . '.' : ' is now ' . $result['next'] . '.') : '');
            elseif ($action === 'role.transfer.cancel') $_SESSION['web_notice'] = 'HR Head transfer to ' . $result['name'] . ' cancelled.';
            elseif ($action === 'role.transfer.decide') $_SESSION['web_notice'] = (($input['status'] ?? '') === 'approved' ? $result['name'] . ' is now the HR Head. ' . $result['from'] . ' is now an Admin.' : 'HR Head transfer declined. ' . $result['from'] . ' stays HR Head.');
            elseif ($action === 'workspace.switch') $_SESSION['web_notice'] = $result['to'] === 'hr' ? 'You are in the HR workspace.' : 'You are in My workspace: your own records.';
            elseif ($action === 'message.send') $_SESSION['web_notice'] = 'Message sent.' . ($result['emailed'] ? ' An email alert went to the recipient.' : '');
            elseif ($action === 'hrrequest.send') $_SESSION['web_notice'] = 'Your request was sent to HR. Their reply will show up here.';
            elseif ($action === 'hrrequest.reply') $_SESSION['web_notice'] = $result['fromHr'] ? 'Reply sent. The employee can read it in Contact HR.' : 'Sent to HR.';
            elseif ($action === 'hrrequest.close') $_SESSION['web_notice'] = 'Request marked as resolved.';
            elseif ($action === 'hrrequest.reopen') $_SESSION['web_notice'] = 'Request reopened. It’s waiting for HR again.';
            elseif ($action === 'correction.decide' && $page === 'hr-requests') $_SESSION['web_notice'] = (($input['status'] ?? '') === 'approved' ? 'Correction approved. The DTR now shows the corrected time' : 'Correction declined') . ', and the employee was told in this request.';
            elseif ($action === 'hrrequest.accept') $_SESSION['web_notice'] = 'You accepted this request. Only you can work on it now, until you pass it on.';
            elseif ($action === 'hrrequest.transfer') $_SESSION['web_notice'] = $result['self'] ? 'You took over this request.' : 'Request passed to ' . $result['to'] . '.';
            elseif ($action === 'specialorder.numbering') $_SESSION['web_notice'] = 'SO numbering saved. The next Special Order of ' . $result['year'] . ' will be No. ' . $result['next'] . '.';
            elseif ($action === 'specialorder.generate') $_SESSION['web_notice'] = is_admin($user) ? 'Special Order with ' . $result['participants'] . ' participant' . ($result['participants'] === 1 ? '' : 's') . ' saved.' : ($result['sent'] ? 'Special Order sent to the Secretary for review.' : 'Special Order changes saved.');
            elseif ($action === 'employee.save' && !empty($result['onboarded'])) $_SESSION['web_notice'] = 'Employee added and sign-in details sent by email.';
            elseif ($action === 'dtr.edit') $_SESSION['web_notice'] = ($result['removed'] ? 'HR edit removed. ' : 'DTR updated. ') . 'The record for ' . date('M j, Y', strtotime($result['date'])) . ($result['removed'] ? ' is back to the recorded times.' : ' now shows the times you entered.');
            elseif (!empty($result['held'])) { $_SESSION['web_notice'] = 'Sent to HR. Your details change once HR confirms them with you.'; unset($_SESSION['pds_draft']); }
            elseif ($action === 'pds.save') { $_SESSION['web_notice'] = 'Personal Data Sheet saved.'; unset($_SESSION['pds_draft']); }
            else $_SESSION['web_notice'] = action_success_message($action, $_POST);
        }
        unset($query['candidate']);
        if (in_array($action, ['employee.save', 'position.save'], true)) {
            $query['id'] = $result['id'];
        } elseif (in_array($action, ['employee.delete', 'position.delete'], true)) {
            unset($query['id'], $query['tab']);
        } elseif ($action === 'event.save' && in_array($page, ['overview', 'work-calendar'], true)) {
            $query['date'] = $_POST['date'];
        }
        $destination = $action === 'login' ? 'overview' : ($action === 'employee.save' ? 'pds' : ($action === 'leave.create' && $page === 'request-leave' ? 'my-time-off' : $page));
        if (in_array($action, ['employee.request.create', 'specialorder.update'], true) && $page === 'special-order-request') {
            // Next: the SO itself, until it has been filled in and sent to the Secretary.
            $filled = q('SELECT generated_at IS NOT NULL FROM employee_requests WHERE id = ?', [(int) $result['id']])->fetchColumn();
            $destination = $filled ? 'special-orders' : 'special-order-edit';
            $query = $filled ? [] : ['id' => $result['id']];
        }
        if ($action === 'specialorder.generate' && !is_admin($user)) { $destination = 'special-orders'; $query = ['open' => $result['id']]; }
        if (in_array($action, ['specialorder.review', 'specialorder.return'], true)) $query = ['open' => $result['id']];
        if ($action === 'message.send') { $destination = 'message'; $query = ['id' => $result['thread']]; } // open the conversation
        if (in_array($action, ['hrrequest.send', 'hrrequest.reply', 'hrrequest.close', 'hrrequest.reopen', 'hrrequest.accept', 'hrrequest.transfer'], true)) $query = ['id' => $result['id']]; // open the request
        if ($action === 'hrrequest.transfer' && empty($result['stillOpen'])) $query = []; // passed on: back to the list
        if ($action === 'login') $query = [];
        if ($action === 'workspace.switch' || (in_array($action, ['role.office.handover', 'role.office.stepdown', 'role.stepdown'], true) && !is_admin(current_user() ?? []))) { $destination = 'overview'; $query = []; }
        if (in_array($action, ['email.settings', 'email.test'], true)) $query = ['tab' => 'email'];
        if ($action === 'signedcopy.reopen') $query = $result['type'] === 'coe' ? ['id' => $result['id']] : ['open' => $result['id']]; // show it, now among the open ones
        if ($action === 'coe.send') $query = $page === 'coe-requests' ? ['archive' => '1'] : [];
        if (strpos($action, 'leave.import.') === 0) $query = $page === 'time-off' ? ['section' => 'balances'] : ['tab' => 'admin']; // back to the import: Time off › Leave balances or Settings › Admin tools
        if (in_array($action, ['leave.credits.save', 'coc.add', 'coc.delete', 'leave.balance.adjust'], true) && !empty($result['empId'])) $query['leaveOpen'] = $result['empId']; // reopen their leave dialog
        if ($action === 'employee.save' && ($_POST['_employee_modal'] ?? '') === '1') {
            $destination = $page;
            if (empty($_GET['id'])) unset($query['id']);
        }
        header('Location: ' . page_url($destination, $query), true, 303);
        exit;
    }
    if ($method === 'GET' && $page === 'coe-requests' && $user && is_admin($user)
        && ($_SERVER['HTTP_X_HORIZON_VIEW'] ?? '') === 'coe-search') {
        $coeSearchFragment = true;
        $state = ['user' => $user];
        require __DIR__ . '/views/pages/coe-requests.php';
        exit;
    }
    if (($_SERVER['HTTP_X_HORIZON_VIEW'] ?? '') !== 'live-search') { // assets/js/live-search.js reads only the list
        $notice = $_SESSION['web_notice'] ?? '';
        unset($_SESSION['web_notice']);
        if (($_SESSION['web_form_error']['page'] ?? null) === $page) {
            $formError = $_SESSION['web_form_error'];
            $error = $formError['message'];
            $errorLevel = $formError['level'] ?? 'failure';
            unset($_SESSION['web_form_error']);
        }
    }
} catch (ApiError $e) {
    if ($e->status === 403 && $isPost && !empty($user) && !empty($action)) system_log_blocked($action, $input ?? [], $user, $e->getMessage());
    $error = $e->getMessage();
    $errorField = $e->field;
    if ($e->status >= 500) $errorLevel = 'error';
    if (!$isPost) http_response_code($e->status);
} catch (Throwable $e) {
    error_log((string) $e);
    $error = 'Something went wrong on the server.';
    $errorLevel = 'error';
    if (!$isPost) http_response_code(500);
}

if ($isPost) {
    try {
        if (db()->inTransaction()) db()->rollBack();
    } catch (Throwable $e) {
        error_log((string) $e);
    }
    $employeeModal = $page === 'pds'
        && ($_POST['_action'] ?? '') === 'employee.save'
        && ($_POST['_employee_modal'] ?? '') === '1';
    $fields = array_flip(['id', 'firstName', 'lastName', 'email', 'phone', 'title', 'department', 'type', 'location', 'startDate', 'salary', 'managerId', 'biometricId', 'salaryGrade', 'loginUsername']); // never the password
    $sharedForm = $_POST['_shared_form'] ?? '';
    $sharedFormFields = [
        'leave.create' => ['empId', 'type', 'start', 'end', 'reason', 'detail', 'detailText', 'approveNow'],
        'coe.request' => ['activity', 'activityOther', 'position', 'project', 'area', 'trainingStart', 'trainingEnd', 'start', 'end'],
        'coe.update' => ['requestId', 'activity', 'activityOther', 'position', 'project', 'area', 'trainingStart', 'trainingEnd', 'start', 'end'],
        'coe.verify' => ['requestId', 'activity', 'activityOther', 'position', 'project', 'area', 'trainingStart', 'trainingEnd', 'start', 'end'],
        'coe.send' => ['requestId', 'draftRevision'],
        'event.save' => ['id', 'date', 'title', 'detail', 'start', 'end', 'importance', 'noWork'],
        'position.save' => ['id', 'title', 'department', 'type', 'location'],
        'candidate.save' => ['positionId', 'name', 'email', 'source'],
        'profile.save' => ['name', 'role'],
        'profile.personal.save' => ['firstName', 'lastName', 'preferredName', 'personalEmail', 'phone', 'homeAddress'],
        'profile.email.save' => ['workEmail'],
        'profile.photo' => [],
        'profile.emergency.save' => ['emergencyName', 'emergencyRelationship', 'emergencyPhone'],
        'password.change' => [],
        'username.change' => ['username'],
        'admin.create' => ['name', 'username'],
        'employee.position.add' => ['type', 'name', 'code'],
        'vehicle.add' => ['plate', 'name'],
        'hrrequest.send' => ['topic', 'subject', 'body'],
    ];
    $sharedFields = is_string($sharedForm) ? ($sharedFormFields[$sharedForm] ?? null) : null;
    $_SESSION['web_form_error'] = [
        'page' => $page,
        'message' => $error,
        'level' => $errorLevel,
        'field' => $errorField,
        'employeeModal' => $employeeModal,
        'values' => $employeeModal
            ? array_filter(array_intersect_key($_POST, $fields), 'is_string')
            : (($_POST['_action'] ?? '') === 'login' ? ['username' => is_string($_POST['username'] ?? null) ? $_POST['username'] : ''] : []),
        'shared' => $sharedFields !== null ? [
            'action' => $sharedForm,
            'message' => $error,
            'field' => $errorField,
            'values' => array_filter(array_intersect_key($_POST, array_flip($sharedFields)), 'is_string'),
        ] : null,
    ];
    if (($_POST['_action'] ?? '') === 'pds.save' && $page === 'pds') {
        $_SESSION['pds_draft'] = ['empId' => (int) ($_POST['empId'] ?? 0), 'pds' => is_array($_POST['pds'] ?? null) ? $_POST['pds'] : []];
        $query['pdsEdit'] = '1';
    }
    header('Location: ' . page_url($page, $query), true, 303);
    exit;
}

if ($user) {
    try {
        if (db()->inTransaction()) db()->rollBack();
        $state = build_state($user);
        if (is_admin($user)) {
            if ($page === 'pds' && isset($_GET['template'])) employee_import_template();
            if ($page === 'attendance' && isset($_GET['template'])) attendance_import_template();
            if (isset($_GET['export'])) {
                system_log_export($user, $page);
                export_page($page, $state);
            }
        }
    } catch (Throwable $e) {
        error_log((string) $e);
        $error = 'The workspace data could not be loaded.';
        $errorLevel = 'error';
        http_response_code(500);
    }
}
if ($user && in_array($page, ['leave-file', 'document', 'special-order-file', 'message-file', 'messenger-file', 'hr-request-file'], true)) {
    // A leave request's supporting document, a document HR shared on My profile, a signed Special Order,
    // or a message attachment. Access is checked by leave_attachment_for() / document_for() /
    // special_order_file_for() / message_attachment_for().
    $id = (int) ($_GET['id'] ?? 0);
    if ($page === 'messenger-file') {
        $file = chat_attachment_for($user, $id);
    } elseif ($page === 'message-file') {
        $file = message_attachment_for($user, $id);
    } elseif ($page === 'hr-request-file') {
        $file = hr_request_attachment_for($user, $id);
    } elseif ($page === 'special-order-file') {
        $row = special_order_file_for($user, $id);
        $file = $row ? ['bytes' => $row['signed_file'], 'name' => $row['signed_file_name'], 'type' => $row['signed_file_type']] : null;
    } else {
        $row = $page === 'leave-file' ? leave_attachment_for($user, $id) : document_for($user, $id);
        $file = !$row ? null : ($page === 'leave-file'
            ? ['bytes' => $row['attachment'], 'name' => $row['attachment_name'], 'type' => $row['attachment_type']]
            : ['bytes' => $row['file'], 'name' => $row['file_name'], 'type' => $row['file_type']]);
    }
    if (!$file) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'This document was not found, or you do not have access to it.';
        exit;
    }
    if (in_array($page, ['leave-file', 'document', 'special-order-file'], true)) system_log_open($user, $page, $id);
    // PDFs and images open in the browser; Word and Excel files download.
    $viewable = in_array($file['type'], ['application/pdf', 'image/jpeg', 'image/png', 'image/gif'], true);
    header('Content-Type: ' . ($viewable ? $file['type'] : 'application/octet-stream'));
    header('Content-Disposition: ' . ($viewable ? 'inline' : 'attachment') . '; filename="' . str_replace(['"', "\r", "\n"], '', $file['name'] ?: 'document') . '"');
    header('Content-Length: ' . strlen($file['bytes']));
    header('Cache-Control: private, no-store');
    header("Content-Security-Policy: default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox");
    echo $file['bytes'];
    exit;
}
if ($user && $state && $page === 'coe-certificate' && is_admin($user)) {
    $certificate = coe_requests_for_staff($user, (int) ($_GET['id'] ?? 0))[0] ?? null;
    $chiefSpecialists = $certificate ? current_chief_statistical_specialists() : [];
    if ($certificate) system_log_open($user, 'coe-certificate', (int) ($_GET['id'] ?? 0));
    require __DIR__ . '/views/pages/coe-certificate.php';
    exit;
}
if ($user && $state && $page === 'dtr') {
    // The DTR is a standalone printable page, without the app's sidebar and header.
    require __DIR__ . '/views/pages/dtr.php';
    exit;
}
if ($user && $state && $page === 'leave-form') {
    // The leave form (CS Form No. 6) is a standalone printable page. An employee's $state has only their own requests.
    require __DIR__ . '/views/pages/leave-form.php';
    exit;
}
if ($user && $state && is_admin($user) && in_array($page, ['special-order-edit', 'special-order-print'], true)) {
    // HR opens a Special Order once the employee has sent it (the lists don't show it before that).
    foreach ($state['employeeRequests'] as $r) {
        if ($r['id'] !== (int) ($_GET['id'] ?? 0) || !special_order_unsent($r)) continue;
        $_SESSION['web_notice'] = SO_UNSENT_REASON;
        header('Location: ' . page_url('special-orders'), true, 302);
        exit;
    }
}
if ($user && $state && $page === 'special-order-print') {
    // The SO/RTA is a standalone printable page. An employee may open only an SO they are listed on;
    // it shows the other participants' names and positions, as the printed list does, and nothing else.
    if (!is_admin($user)) {
        $requested = (int) ($_GET['id'] ?? 0);
        $lead = (int) q("SELECT COALESCE(so_group_id, id) FROM employee_requests WHERE id = ? AND request_type = 'special_order'", [$requested])->fetchColumn();
        $listed = $lead && q('SELECT COUNT(*) FROM employee_requests WHERE (id = ? OR so_group_id = ?) AND emp_id = ?', [$lead, $lead, (int) $user['employeeId']])->fetchColumn();
        if (!$listed) {
            header('Location: ' . page_url('special-orders'), true, 302);
            exit;
        }
        $state = build_state(['accountRole' => 'admin'] + $user);
    }
    system_log_open($user, 'special-order-print', (int) ($_GET['id'] ?? 0)); // HR only (system_log_access)
    require __DIR__ . '/views/pages/special-order-print.php';
    exit;
}
if ($user && $state && $page === 'special-order-edit' && !is_admin($user)) {
    // The SO for an employee: only one they are on (read-only once the Secretary approved it).
    // The editor gets that SO's full details (other participants' names and positions, as on the printed
    // list) in $soState; the rest of the page keeps the employee's own view.
    $requested = (int) ($_GET['id'] ?? 0);
    $lead = (int) q("SELECT COALESCE(so_group_id, id) FROM employee_requests WHERE id = ? AND request_type = 'special_order'", [$requested])->fetchColumn();
    $listed = $lead && q('SELECT COUNT(*) FROM employee_requests WHERE (id = ? OR so_group_id = ?) AND emp_id = ?', [$lead, $lead, (int) $user['employeeId']])->fetchColumn();
    $open = $lead && q("SELECT status <> 'rejected' FROM employee_requests WHERE id = ?", [$lead])->fetchColumn();
    if (!$listed || !$open) {
        header('Location: ' . page_url('special-orders'), true, 302);
        exit;
    }
    $soState = build_state(['accountRole' => 'admin'] + $user);
}
require __DIR__ . '/views/layouts/site.php';
