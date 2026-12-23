<?php
declare(strict_types=1);

/* "Scan with phone": the signed copy of a COE or a Special Order, photographed with a phone by the
   Secretary, or the other roles that prepare them (signed_copy_refusal). The desktop shows a QR code,
   the phone scans the pages (views/pages/coe-scan.php), and the PDF waits in coe_scans until it is sent from the desktop
   (act_coe_send, act_special_order_sign). It began with the COE, hence the names. */

const COE_SCAN_MINUTES = 20;
const COE_SCAN_MAX_PAGES = 10;
// By request type: its name, the paper it is printed on (height ÷ width: legal, A4), and the pages it usually has.
const COE_SCAN_DOCUMENTS = [
    'coe' => ['name' => 'COE', 'ratio' => 14 / 8.5, 'pages' => ''],
    'special_order' => ['name' => 'Special Order', 'ratio' => 297 / 210, 'pages' => 'SO, travel authority and participants'],
];

function ensure_coe_scan_table(): void
{
    static $checked = false;
    if ($checked) return;
    if (!q("SELECT 1 FROM information_schema.tables WHERE table_schema=? AND table_name='coe_scans'", [DB_NAME])->fetchColumn()) {
        db()->exec("CREATE TABLE IF NOT EXISTS coe_scans (
            request_id INT PRIMARY KEY,
            user_id INT NOT NULL,
            session_hash CHAR(64) NOT NULL,
            token_hash CHAR(64) NULL UNIQUE,
            expires_at DATETIME NULL,
            revision CHAR(32) NULL,
            file_name VARCHAR(160) NULL,
            pdf MEDIUMBLOB NULL,
            CONSTRAINT fk_coe_scan_request FOREIGN KEY (request_id) REFERENCES employee_requests(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }
    $checked = true;
}

function coe_scan_lock_request(int $id): void
{
    ensure_special_orders();
    $r = q("SELECT request_type, status, so_group_id, generated_at, signed_at, so_reviewed_at FROM employee_requests WHERE id=? AND request_type IN ('coe', 'special_order') FOR UPDATE", [$id])->fetch();
    if (!$r) fail('That request no longer exists.', 404);
    if ($r['request_type'] !== 'special_order') return;
    if ($r['so_group_id'] !== null) fail('This person is a participant of another Special Order. Open that Special Order instead.', 409);
    if ($r['signed_at']) fail('The signed copy of this Special Order was already sent.', 409);
    if (!$r['generated_at'] || !$r['so_reviewed_at'] || $r['status'] === 'rejected') fail('This Special Order isn’t ready for its signed copy.', 409);
}

function coe_scan_pair(int $id, int $userId, string $sessionHash): array
{
    $token = bin2hex(random_bytes(24));
    ensure_special_orders(); // before the transaction: DDL commits it
    db()->beginTransaction();
    try {
        coe_scan_lock_request($id);
        q('INSERT INTO coe_scans (request_id, user_id, session_hash, token_hash, expires_at)
           VALUES (?, ?, ?, ?, TIMESTAMPADD(MINUTE, ?, UTC_TIMESTAMP()))
           ON DUPLICATE KEY UPDATE user_id=VALUES(user_id), session_hash=VALUES(session_hash),
               token_hash=VALUES(token_hash), expires_at=VALUES(expires_at)',
            [$id, $userId, $sessionHash, hash('sha256', $token), COE_SCAN_MINUTES]);
        $revision = q('SELECT revision FROM coe_scans WHERE request_id=?', [$id])->fetchColumn();
        db()->commit();
    } catch (Throwable $e) {
        db()->rollBack();
        throw $e;
    }
    return ['token' => $token, 'previousRevision' => $revision];
}

function coe_scan_pairing(string $token): array
{
    if (!preg_match('/^[a-f0-9]{48}$/D', $token)) fail('This scan link is invalid.', 404);
    $pair = q("SELECT s.request_id, r.request_type, u.username, u.password_hash,
                      CONCAT(e.first_name, ' ', e.last_name) AS employee_name
               FROM coe_scans s JOIN users u ON u.id=s.user_id AND BINARY u.session_token_hash=BINARY s.session_hash
               JOIN employee_requests r ON r.id=s.request_id
               JOIN employees e ON e.id=r.emp_id
               WHERE s.token_hash=? AND s.expires_at > UTC_TIMESTAMP() AND (" . STAFF_ACCESS_SQL . " OR (u.employee_id=r.emp_id AND e.status='Active'))
                     AND u.session_expires_at > UTC_TIMESTAMP(6)", [hash('sha256', $token)])->fetch();
    if (!$pair) {
        fail('This scan link is no longer available. Generate a new QR code on the desktop.', 410);
    }
    return $pair;
}

function coe_scan_attach(string $token, int $id, array $file): void
{
    db()->beginTransaction();
    try {
        coe_scan_lock_request($id);
        coe_scan_pairing($token);
        $update = q('UPDATE coe_scans SET token_hash=NULL, expires_at=NULL, revision=?, file_name=?, pdf=?
                     WHERE request_id=? AND token_hash=? AND expires_at > UTC_TIMESTAMP()',
            [bin2hex(random_bytes(16)), $file['name'], $file['bytes'], $id, hash('sha256', $token)]);
        if (!$update->rowCount()) fail('This scan link has expired. Generate a new QR code.', 410);
        db()->commit();
    } catch (Throwable $e) {
        db()->rollBack();
        throw $e;
    }
}

function coe_scan_draft(int $id, string $revision, bool $lock = false): array
{
    $draft = q('SELECT file_name AS name, pdf AS bytes FROM coe_scans WHERE request_id=? AND revision=?'
        . ($lock ? ' FOR UPDATE' : ''), [$id, $revision])->fetch();
    if (!$draft) fail('The attachment changed or was already sent. Review the current attachment before sending.', 409);
    return $draft + ['type' => 'application/pdf'];
}

/* On this computer's own localhost: the address phones on the same Wi-Fi reach it at, such as http://192.168.1.10, or ''.
   It is looked up each time, as it changes with the network. COE_SCAN_LAN_ORIGIN in api/config.php overrides it. */
function lan_origin(): string
{
    $url = parse_url('http://' . ($_SERVER['HTTP_HOST'] ?? ''));
    if (!in_array($url['host'] ?? '', ['localhost', '127.0.0.1', '[::1]'], true)
        || !in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)) return '';
    if (defined('COE_SCAN_LAN_ORIGIN')) return COE_SCAN_LAN_ORIGIN;
    // A UDP socket sends nothing when opened: it only shows which of the computer's addresses is used for the network.
    $socket = @stream_socket_client('udp://192.0.2.1:9', $code, $message, 1);
    $ip = $socket ? (string) strstr((string) stream_socket_get_name($socket, false), ':', true) : '';
    if ($socket) fclose($socket);
    if (!preg_match('/^(?:10\.|192\.168\.|172\.(?:1[6-9]|2[0-9]|3[01])\.)/', $ip)) return '';
    return (empty($_SERVER['HTTPS']) || $_SERVER['HTTPS'] === 'off' ? 'http://' : 'https://') . $ip . (isset($url['port']) ? ':' . $url['port'] : '');
}

function coe_scan_qr(string $url): string
{
    require_once __DIR__ . '/vendor/tcpdf-qr/qrcode.php';
    $matrix = (new QRcode($url, 'M'))->getBarcodeArray();
    $size = $matrix['num_rows'] + 8;
    $path = '';
    foreach ($matrix['bcode'] as $y => $row) {
        foreach ($row as $x => $dark) {
            if ($dark) $path .= 'M' . ($x + 4) . ' ' . ($y + 4) . 'h1v1h-1z';
        }
    }
    $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $size . ' ' . $size
        . '" shape-rendering="crispEdges"><path fill="#fff" d="M0 0h' . $size . 'v' . $size
        . 'H0z"/><path d="' . $path . '"/></svg>';
    return 'data:image/svg+xml;base64,' . base64_encode($svg);
}

/* The most a scan's pages may take: the attachment limit, less when the database accepts smaller pieces
   (max_allowed_packet, 1 MB on a plain XAMPP). The phone makes its pages fit. */
function coe_scan_byte_limit(): int
{
    $packet = (int) q('SELECT @@max_allowed_packet')->fetchColumn();
    return (int) min(4 * 1024 * 1024, max(256 * 1024, $packet * 0.9 - 32 * 1024));
}

/* One PDF from the phone's JPG pages, in order. Each JPG goes in as it is, on a page of its own shape. $files are from
   leave_attachment_upload(), $paths their temporary files (for the camera's rotation, on a photo sent without the scanner). */
function coe_scan_pages_pdf(array $files, array $paths, string $name): array
{
    if (!$files) fail('Take a photo of the signed document first.', 422);
    if (count($files) > COE_SCAN_MAX_PAGES) fail('A scan can have up to ' . COE_SCAN_MAX_PAGES . ' pages.', 422);
    $objects = ['<< /Type /Catalog /Pages 2 0 R >>', ''];
    $kids = [];
    foreach ($files as $i => $file) {
        $image = @getimagesizefromstring($file['bytes']);
        if ($file['type'] !== 'image/jpeg' || !$image || $image[2] !== IMAGETYPE_JPEG || !in_array($image['channels'] ?? 0, [1, 3], true) || ($image['bits'] ?? 0) !== 8) {
            fail('Page ' . ($i + 1) . ' isn’t a JPG photo. Take it again.', 422);
        }
        [$width, $height] = $image;
        $orientation = function_exists('exif_read_data') ? (int) (@exif_read_data($paths[$i])['Orientation'] ?? 1) : 1;
        $rotated = in_array($orientation, [5, 6, 7, 8], true);
        // In points: A4 is 595 wide, the 8.5-inch papers (letter, folio, legal) 612.
        $ratio = max($width, $height) / min($width, $height);
        $scale = (abs($ratio - 297 / 210) < 0.02 ? 595.28 : 612) / min($width, $height);
        $w = round($width * $scale, 2);
        $h = round($height * $scale, 2);
        [$pageW, $pageH] = $rotated ? [$h, $w] : [$w, $h];
        $matrices = [
            1 => [$w, 0, 0, $h, 0, 0],
            2 => [-$w, 0, 0, $h, $w, 0],
            3 => [-$w, 0, 0, -$h, $w, $h],
            4 => [$w, 0, 0, -$h, 0, $h],
            5 => [0, -$w, -$h, 0, $h, $w],
            6 => [0, -$w, $h, 0, 0, $w],
            7 => [0, $w, $h, 0, 0, 0],
            8 => [0, $w, -$h, 0, $h, 0],
        ];
        $content = 'q ' . implode(' ', $matrices[$orientation] ?? $matrices[1]) . " cm /Scan Do Q\n";
        $page = count($objects) + 1;
        $kids[] = $page . ' 0 R';
        $objects[] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 $pageW $pageH] /Resources << /XObject << /Scan " . ($page + 2) . ' 0 R >> >> /Contents ' . ($page + 1) . ' 0 R >>';
        $objects[] = '<< /Length ' . strlen($content) . " >>\nstream\n" . $content . 'endstream';
        $objects[] = "<< /Type /XObject /Subtype /Image /Width $width /Height $height /ColorSpace /" . ($image['channels'] === 1 ? 'DeviceGray' : 'DeviceRGB')
            . ' /BitsPerComponent 8 /Filter /DCTDecode /Length ' . strlen($file['bytes']) . " >>\nstream\n" . $file['bytes'] . "\nendstream";
    }
    $objects[1] = '<< /Type /Pages /Count ' . count($kids) . ' /Kids [' . implode(' ', $kids) . '] >>';
    $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
    $total = count($objects) + 1;
    $xref = "xref\n0 $total\n0000000000 65535 f \n";
    foreach ($objects as $index => $object) {
        $xref .= sprintf("%010d 00000 n \n", strlen($pdf));
        $pdf .= ($index + 1) . " 0 obj\n$object\nendobj\n";
    }
    $start = strlen($pdf);
    $pdf .= $xref . "trailer\n<< /Size $total /Root 1 0 R >>\nstartxref\n$start\n%%EOF\n";
    if (strlen($pdf) > coe_scan_byte_limit() + 24 * 1024) fail('This scan is too large. Remove a page, or attach a smaller file on the desktop.', 422);
    return ['name' => $name, 'bytes' => $pdf, 'type' => 'application/pdf'];
}

/* ---------- Reopening ----------
   The wrong file was sent: the request goes back to the open ones, as it was before its signed copy (the COE still
   verified, the SO still prepared), so the right one can be sent. The replaced file is kept in signed_copy_reopens,
   out of everyone's view, with who reopened it and why. */
function ensure_signed_copy_reopens(): void
{
    static $checked = false;
    if ($checked) return;
    // Check first: CREATE TABLE, even "IF NOT EXISTS", silently commits an open transaction.
    if (!q("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = ? AND table_name = 'signed_copy_reopens'", [DB_NAME])->fetchColumn()) q("CREATE TABLE IF NOT EXISTS signed_copy_reopens (
        id INT AUTO_INCREMENT PRIMARY KEY,
        request_id INT NOT NULL,
        reason VARCHAR(200) NOT NULL,
        user_id INT NULL,
        user_name VARCHAR(120) NOT NULL DEFAULT '',
        created_at DATETIME NOT NULL,
        file MEDIUMBLOB NULL,
        file_name VARCHAR(160) NULL,
        file_type VARCHAR(60) NULL,
        INDEX idx_reopen_request (request_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $checked = true;
}

function act_signed_copy_reopen(array $in, array $user): array
{
    if (!can_reopen_signed_copy($user)) fail('Only the Office Head or the Secretary can reopen a sent COE or Special Order.', 403);
    $id = int_in($in, 'id');
    $reason = str_in($in, 'reason', 200, true, 'Reason');
    ensure_special_orders();
    ensure_profile_details();
    ensure_coe_scan_table();
    ensure_so_revisions();
    ensure_signed_copy_reopens();
    db()->beginTransaction();
    try {
        $r = q("SELECT id, request_type, so_group_id, coe_document_id, signed_at, status FROM employee_requests
                WHERE id = ? AND request_type IN ('coe', 'special_order') FOR UPDATE", [$id])->fetch();
        if (!$r) fail('That request no longer exists.', 404);
        if ($r['so_group_id'] !== null) fail('This person is a participant of another Special Order. Open that Special Order instead.', 409);
        $isCoe = $r['request_type'] === 'coe';
        if (!($isCoe ? $r['coe_document_id'] : $r['signed_at'])) fail('This request is already open.', 409);
        $by = [$reason, $user['id'], mb_substr((string) ($user['name'] ?? ''), 0, 120), $id];
        if ($isCoe) {
            q('INSERT INTO signed_copy_reopens (request_id, reason, user_id, user_name, created_at, file, file_name, file_type)
               SELECT r.id, ?, ?, ?, NOW(), d.file, d.file_name, d.file_type FROM employee_requests r
               LEFT JOIN employee_documents d ON d.id = r.coe_document_id AND d.emp_id = r.emp_id WHERE r.id = ?', $by);
            q('DELETE d FROM employee_documents d JOIN employee_requests r ON r.coe_document_id = d.id AND r.emp_id = d.emp_id WHERE r.id = ?', [$id]);
            q('UPDATE employee_requests SET coe_document_id = NULL WHERE id = ?', [$id]);
        } else {
            q('INSERT INTO signed_copy_reopens (request_id, reason, user_id, user_name, created_at, file, file_name, file_type)
               SELECT id, ?, ?, ?, NOW(), signed_file, signed_file_name, signed_file_type FROM employee_requests WHERE id = ?', $by);
            special_order_remove_from_calendar($id);
            // decided_at stays: once the right copy is sent, the automatic attendance covers the days since the first one too.
            q("UPDATE employee_requests SET status = 'pending', signed_at = NULL, emailed_at = NULL, email_error = NULL WHERE id = ? OR so_group_id = ?", [$id, $id]);
            q('UPDATE employee_requests SET signed_file = NULL, signed_file_name = NULL, signed_file_type = NULL, signed_by = NULL, calendar_added = 0 WHERE id = ?', [$id]);
            special_order_record_revision($id, $user, 'reopen');
        }
        q('DELETE FROM coe_scans WHERE request_id = ?', [$id]);
        db()->commit();
    } catch (Throwable $e) {
        if (db()->inTransaction()) db()->rollBack();
        throw $e;
    }
    return ['id' => $id, 'type' => $r['request_type']];
}

/* The last time this request was reopened, or null. */
function signed_copy_reopened(int $id): ?array
{
    ensure_signed_copy_reopens();
    return q('SELECT reason, user_name, created_at FROM signed_copy_reopens WHERE request_id = ? ORDER BY id DESC LIMIT 1', [$id])->fetch() ?: null;
}

/* On an open request that was reopened: who, when and why. */
function signed_copy_reopened_note(int $id): void
{
    if (!$r = signed_copy_reopened($id)) return;
    echo '<p class="signed-copy-reopened"><strong>Reopened' . ($r['user_name'] !== '' ? ' by ' . h($r['user_name']) : '') . ' on ' . h(date('M j, Y', strtotime($r['created_at']))) . ':</strong> '
        . h($r['reason']) . '</p>';
}

/* "Reopen" on an archived request, for those who can. */
function signed_copy_reopen_form(int $id, bool $isCoe): void
{
    echo '<details class="form-disclosure" data-form-dialog="confirm"><summary class="btn">Reopen</summary><p>'
        . ($isCoe ? 'Use this when the wrong file was sent. The COE goes back to Open requests and the employee can no longer open the file that was sent. Then the correct signed copy can be sent.'
            : 'Use this when the wrong file was sent. The Special Order goes back to Open requests, comes off the work calendar, and the file that was sent can no longer be opened. Then the correct signed copy can be sent.')
        . ' Copies already emailed can’t be taken back.</p>';
    post_form('signedcopy.reopen', ['id' => $id]);
    field('reason', 'What was wrong? The employee will see this.', '', 'text', true, '', ['maxlength' => '200', 'placeholder' => 'e.g. Page 2 is missing']);
    end_form('Reopen');
    echo '</details>';
}
