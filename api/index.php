<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

/** @return never */
function respond(array $body, int $status = 200)
{
    http_response_code($status);
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
if (PHP_VERSION_ID < 70200) {
    respond(['error' => 'HRMS requires PHP 7.2 or newer. Apache is running PHP ' . PHP_VERSION . '.'], 503);
}

require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/seed.php';
require __DIR__ . '/lib/state.php';
require __DIR__ . '/lib/actions.php';
require __DIR__ . '/lib/special-orders.php';
require __DIR__ . '/lib/messages.php';
require __DIR__ . '/lib/email-notify.php';
require __DIR__ . '/lib/hr-requests.php';
require __DIR__ . '/lib/pds.php';
require __DIR__ . '/lib/dispatch.php';

try {
    $action = (string) ($_GET['action'] ?? '');
    $method = $_SERVER['REQUEST_METHOD'];
    $in = [];
    if ($method === 'POST') {
        // Custom header blocks cross-site form posts (browsers cannot set it without CORS approval).
        if (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'HorizonHRMS') fail('Request rejected.', 400);
        $in = json_decode((string) file_get_contents('php://input'), true);
        if (!is_array($in)) $in = [];
    }

    switch ($action) {
        case 'session.status':
            if ($method !== 'GET') fail('Use GET.', 405);
            start_session();
            $sessionStatus = !empty($_SESSION['account_session_replaced']) ? 'replaced' : account_session_status();
            if ($sessionStatus !== 'active') {
                unset($_SESSION['uid'], $_SESSION['account_session_token']);
                if ($sessionStatus === 'replaced') $_SESSION['account_session_replaced'] = true;
            }
            session_write_close();
            respond(['status' => $sessionStatus]);

        case 'status':
            $ok = installed();
            respond(['installed' => $ok, 'hasUsers' => $ok && has_users(), 'user' => $ok ? current_user() : null, 'needsSetupKey' => setup_key_required()]);

        case 'profile.image':
            $user = require_user();
            // Your own photo, or (for Chat's pictures and read receipts) that of someone you share a chat with.
            $photoOf = isset($_GET['user']) ? (int) $_GET['user'] : (int) $user['id'];
            if ($photoOf !== (int) $user['id']) {
                try {
                    $shared = q('SELECT 1 FROM chat_members a JOIN chat_members b ON b.conversation_id = a.conversation_id WHERE a.user_id = ? AND b.user_id = ? LIMIT 1',
                        [$user['id'], $photoOf])->fetchColumn();
                } catch (Throwable $e) {
                    $shared = false; // Chat not set up yet
                }
                if (!$shared) fail('No profile image is set.', 404);
            }
            $image = q('SELECT profile_image, profile_image_type FROM users WHERE id=?', [$photoOf])->fetch();
            if (!$image || !$image['profile_image'] || !in_array($image['profile_image_type'], ['image/jpeg', 'image/png', 'image/webp'], true)) fail('No profile image is set.', 404);
            header('Content-Type: ' . $image['profile_image_type']);
            header('Cache-Control: private, max-age=3600');
            header('Content-Length: ' . strlen($image['profile_image']));
            echo $image['profile_image'];
            exit;

        case 'install':
        case 'setup':
        case 'login':
            if ($method !== 'POST') fail('Use POST.', 405);
            respond(account_action($action, $in));

        case 'logout':
            respond(account_action($action, $in));

        case 'state':
            respond(build_state(require_user()));
    }

    $handler = action_handler($action);
    if ($method !== 'POST') fail('Use POST.', 405);
    $user = require_user();
    authorize_action($action, $in, $user);
    ensure_request_actors(); // before any action's transaction (api/lib/request-actors.php)
    $logBefore = system_log_snapshot($action, $in);
    $changeBefore = record_change_snapshot($action, $in, $user);
    $result = record_change_held($action, $user) ? record_change_hold($action, $handler, $in, $user) : $handler($in, $user); // an employee's own edit waits for HR
    system_log_record($action, $in, $user, $result, $logBefore);
    record_change_record($action, $user, $changeBefore);
    bell_touch($action);
    email_notify($action, $in, $user, $result);
    respond(['result' => $result, 'state' => build_state($user)]);
} catch (ApiError $e) {
    if (db_in_tx()) db()->rollBack();
    if ($e->status === 403 && !empty($user) && !empty($action)) system_log_blocked($action, $in ?? [], $user, $e->getMessage());
    respond(['error' => $e->getMessage()], $e->status);
} catch (Throwable $e) {
    if (db_in_tx()) db()->rollBack();
    error_log('[horizon-hrms] ' . $e);
    respond(['error' => 'Something went wrong on the server. Details were written to the Apache error log.'], 500);
}

function db_in_tx(): bool
{
    try { return db()->inTransaction(); } catch (Throwable $e) { return false; }
}
