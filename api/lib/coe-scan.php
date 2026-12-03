<?php
declare(strict_types=1);

const COE_SCAN_MINUTES = 10;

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
    if (!q("SELECT id FROM employee_requests WHERE id=? AND request_type='coe' FOR UPDATE", [$id])->fetchColumn()) {
        fail('That COE request no longer exists.', 404);
    }
}

function coe_scan_pair(int $id, int $userId, string $sessionHash): array
{
    $token = bin2hex(random_bytes(24));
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
    $pair = q("SELECT s.request_id, s.user_id, u.account_role, u.username, u.password_hash,
                      staff.status, staff.emp_type,
                      CONCAT(e.first_name, ' ', e.last_name) AS employee_name
               FROM coe_scans s JOIN users u ON u.id=s.user_id AND BINARY u.session_token_hash=BINARY s.session_hash
               LEFT JOIN employees staff ON staff.id=u.employee_id
               JOIN employee_requests r ON r.id=s.request_id
               JOIN employees e ON e.id=r.emp_id
               WHERE s.token_hash=? AND s.expires_at > UTC_TIMESTAMP()
                     AND u.session_expires_at > UTC_TIMESTAMP(6)", [hash('sha256', $token)])->fetch();
    if (!$pair || ($pair['account_role'] !== 'admin'
        && ($pair['account_role'] !== 'employee' || $pair['status'] !== 'Active'
            || !is_coe_focal_employment_type($pair['emp_type'])))) {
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

/* Embed the camera JPEG directly, keeping the scan legible without JPEG recompression. */
function coe_scan_photo_pdf(array $file, string $temporaryPath): array
{
    $image = @getimagesizefromstring($file['bytes']);
    if (!$image || $image[2] !== IMAGETYPE_JPEG || !in_array($image['channels'] ?? 0, [1, 3], true)
        || ($image['bits'] ?? 0) !== 8) {
        fail('Take a new JPG photo of the signed COE.', 422);
    }
    [$width, $height] = $image;
    $orientation = function_exists('exif_read_data') ? (int) (@exif_read_data($temporaryPath)['Orientation'] ?? 1) : 1;
    $rotated = in_array($orientation, [5, 6, 7, 8], true);
    $scale = min(555 / ($rotated ? $height : $width), 802 / ($rotated ? $width : $height));
    $w = max(1, (int) round($width * $scale));
    $h = max(1, (int) round($height * $scale));
    $x = (int) ((595 - ($rotated ? $h : $w)) / 2);
    $y = (int) ((842 - ($rotated ? $w : $h)) / 2);
    $matrices = [
        1 => [$w, 0, 0, $h, $x, $y],
        2 => [-$w, 0, 0, $h, $x + $w, $y],
        3 => [-$w, 0, 0, -$h, $x + $w, $y + $h],
        4 => [$w, 0, 0, -$h, $x, $y + $h],
        5 => [0, -$w, -$h, 0, $x + $h, $y + $w],
        6 => [0, -$w, $h, 0, $x, $y + $w],
        7 => [0, $w, $h, 0, $x, $y],
        8 => [0, $w, -$h, 0, $x + $h, $y],
    ];
    $content = 'q ' . implode(' ', $matrices[$orientation] ?? $matrices[1]) . " cm /Scan Do Q\n";
    $colors = $image['channels'] === 1 ? 'DeviceGray' : 'DeviceRGB';
    $objects = [
        '<< /Type /Catalog /Pages 2 0 R >>',
        '<< /Type /Pages /Count 1 /Kids [3 0 R] >>',
        '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /XObject << /Scan 5 0 R >> >> /Contents 4 0 R >>',
        '<< /Length ' . strlen($content) . " >>\nstream\n" . $content . 'endstream',
        "<< /Type /XObject /Subtype /Image /Width $width /Height $height /ColorSpace /$colors /BitsPerComponent 8"
            . ' /Filter /DCTDecode /Length ' . strlen($file['bytes']) . " >>\nstream\n" . $file['bytes'] . "\nendstream",
    ];
    $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
    $xref = "xref\n0 6\n0000000000 65535 f \n";
    foreach ($objects as $index => $object) {
        $xref .= sprintf("%010d 00000 n \n", strlen($pdf));
        $pdf .= ($index + 1) . " 0 obj\n$object\nendobj\n";
    }
    $pdf .= $xref . "trailer\n<< /Size 6 /Root 1 0 R >>\nstartxref\n" . strlen($pdf) . "\n%%EOF\n";
    if (strlen($pdf) > COE_PDF_MAX_MB * 1024 * 1024) fail('This scan is too large. Upload a smaller file.', 422);
    return ['name' => 'Signed COE scan.pdf', 'bytes' => $pdf, 'type' => 'application/pdf'];
}
