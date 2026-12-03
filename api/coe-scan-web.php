<?php
declare(strict_types=1);

header('Referrer-Policy: no-referrer');
header('X-Frame-Options: DENY');
$operation = is_string($_GET['op'] ?? null) ? $_GET['op'] : '';
$isStaffEndpoint = in_array($operation, ['pair', 'status', 'preview'], true);
$token = is_string($_GET['token'] ?? null) ? $_GET['token'] : '';
$error = '';
$pair = null;
$verified = false;
$success = false;

try {
    start_session();
    if (!isset($_SESSION['web_csrf'])) $_SESSION['web_csrf'] = bin2hex(random_bytes(32));
    $csrf = $_SESSION['web_csrf'];
    $post = $method === 'POST';
    if ($post && (!is_string($_POST['_token'] ?? null) || !hash_equals($csrf, $_POST['_token']))) {
        fail('This form expired. Reload the page and try again.', 403);
    }

    if ($isStaffEndpoint) {
        if (($operation === 'pair' && !$post) || ($operation !== 'pair' && $method !== 'GET')) {
            fail('This operation does not support that request method.', 405);
        }
        if ($operation === 'status') {
            $userId = quiet_signed_in_user_id();
            if (!$userId) fail('Sign in again to check the attachment.', 401);
            $staff = q('SELECT u.account_role, e.status, e.emp_type
                        FROM users u LEFT JOIN employees e ON e.id=u.employee_id WHERE u.id=?', [$userId])->fetch();
            if (!$staff || !can_manage_coe_requests([
                'accountRole' => $staff['account_role'],
                'canViewCoeRequests' => $staff['account_role'] === 'employee'
                    && $staff['status'] === 'Active' && is_coe_focal_employment_type($staff['emp_type']),
            ])) {
                fail('You do not have access to COE attachments.', 403);
            }
        } else {
            $user = current_user();
            $sessionHash = account_session_hash();
            session_write_close();
            if (!$user) fail('Sign in again to manage the attachment.', 401);
            if (!can_manage_coe_requests($user)) {
                fail('You do not have access to COE attachments.', 403);
            }
        }
        ensure_coe_scan_table();
        $id = int_in($_GET, 'id');
        if ($operation === 'preview') {
            $revision = str_in($_GET, 'revision', 32, true);
            $draft = coe_scan_draft($id, $revision);
            header('Content-Type: application/pdf');
            header('Content-Disposition: inline; filename="signed-coe.pdf"');
            header('Content-Length: ' . strlen($draft['bytes']));
            header("Content-Security-Policy: default-src 'none'; sandbox");
            echo $draft['bytes'];
        } elseif ($operation === 'pair') {
            $origin = is_string($_POST['origin'] ?? null) ? $_POST['origin'] : '';
            $host = $_SERVER['HTTP_HOST'] ?? '';
            if ($host === '' || !in_array($origin, ['https://' . $host, 'http://' . $host], true)) {
                fail('Open COE Requests using the address your phone can reach.', 422);
            }
            if (in_array(parse_url($origin, PHP_URL_HOST), ['localhost', '127.0.0.1', '[::1]'], true)) {
                if (!defined('COE_SCAN_LAN_ORIGIN')) {
                    fail('Open PEPS using an address your phone can reach, or configure COE_SCAN_LAN_ORIGIN for local testing.', 422);
                }
                $origin = COE_SCAN_LAN_ORIGIN;
            }
            $path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
            $pairing = coe_scan_pair($id, $user['id'], $sessionHash);
            $url = $origin . $path . '?' . http_build_query(['token' => $pairing['token']]);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['url' => $url, 'qr' => coe_scan_qr($url), 'minutes' => COE_SCAN_MINUTES,
                'previousRevision' => $pairing['previousRevision']]);
        } else {
            $draft = q('SELECT revision, file_name AS name FROM coe_scans WHERE request_id=? AND revision IS NOT NULL', [$id])->fetch();
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['attachment' => $draft ?: null], JSON_INVALID_UTF8_SUBSTITUTE);
        }
        exit;
    }

    if (!empty($_SESSION['coe_scan_success']) && isset($_GET['attached'])) {
        unset($_SESSION['coe_scan_success']);
        $success = true;
    } else {
        ensure_coe_scan_table();
        $pair = coe_scan_pairing($token);
        $verified = hash_equals((string) ($_SESSION['coe_scan_verified'] ?? ''), hash('sha256', $token));
        if ($post && !$verified) {
            $username = is_string($_POST['username'] ?? null) ? strtolower(trim($_POST['username'])) : '';
            $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
            $passwordOk = password_verify($password, $pair['password_hash']);
            if (!$passwordOk || $username !== $pair['username']) {
                usleep(400000);
                fail('Use the same staff username and password as on the desktop.', 401);
            }
            session_regenerate_id(true);
            $_SESSION['coe_scan_verified'] = hash('sha256', $token);
            header('Location: ' . page_url('coe-scan', ['token' => $token]), true, 303);
            exit;
        }
        if ($post) {
            $photo = $_FILES['cameraPhoto'] ?? [];
            $file = leave_attachment_upload($photo, 'cameraPhoto', COE_PDF_MAX_MB);
            if (!$file || $file['type'] !== 'image/jpeg') fail('Take a JPG photo of the signed COE.', 422);
            coe_scan_attach($token, (int) $pair['request_id'], coe_scan_photo_pdf($file, $photo['tmp_name']));
            unset($_SESSION['coe_scan_verified']);
            $_SESSION['coe_scan_success'] = true;
            header('Location: ' . page_url('coe-scan', ['attached' => 1]), true, 303);
            exit;
        }
    }
} catch (Throwable $e) {
    if ($e instanceof ApiError) {
        http_response_code($e->status);
        $error = $e->getMessage();
    } else {
        error_log((string) $e);
        http_response_code(500);
        $error = 'The COE scan could not be processed. Try again.';
    }
    if ($isStaffEndpoint) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error' => $error]);
        exit;
    }
}
require __DIR__ . '/../views/pages/coe-scan.php';
