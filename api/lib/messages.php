<?php
declare(strict_types=1);

/* Internal messaging between HRMS accounts (HR administrators and employees). Messages stay in
   the system's own database; nothing goes through Gmail or PSA mail except an optional "you have
   a new message" alert to the recipient's email on file. Attachments (for confirmations and
   approvals) are saved as files in storage/messages, which the web server never serves directly:
   message_attachment_for() checks the reader is the sender or recipient first. */

const MESSAGE_ATTACHMENT_MAX_MB = 10;

function ensure_messages(): void
{
    static $checked = false;
    if ($checked) return;
    // Check first: CREATE TABLE would silently commit an open transaction.
    $exists = q("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = ? AND table_name = 'messages'", [DB_NAME])->fetchColumn();
    if (!$exists) db()->exec("CREATE TABLE messages (
        id INT AUTO_INCREMENT PRIMARY KEY,
        thread_id INT NULL,                       -- the first message of the conversation (NULL on that message)
        sender_id INT NOT NULL, recipient_id INT NOT NULL,
        subject VARCHAR(160) NOT NULL, body TEXT NOT NULL,
        attachment_path VARCHAR(80) NULL, attachment_name VARCHAR(160) NULL,
        attachment_type VARCHAR(100) NULL, attachment_size INT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, read_at DATETIME NULL,
        email_error VARCHAR(255) NULL,
        INDEX idx_message_recipient (recipient_id, read_at), INDEX idx_message_sender (sender_id), INDEX idx_message_thread (thread_id),
        CONSTRAINT fk_message_sender FOREIGN KEY (sender_id) REFERENCES users(id) ON DELETE CASCADE,
        CONSTRAINT fk_message_recipient FOREIGN KEY (recipient_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $checked = true;
}

function message_storage_dir(): string
{
    $dir = __DIR__ . '/../../storage/messages';
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) fail('Attachments can’t be saved on this server: the storage folder isn’t writable.', 500);
    // Never served by Apache; files go out only through message_attachment_for().
    $guard = dirname($dir) . '/.htaccess';
    if (!is_file($guard)) @file_put_contents($guard, "# Uploaded files: served only by index.php after an access check.\nRequire all denied\n");
    return $dir;
}

/* Everyone who can be messaged: active accounts, with a display name and role. */
function message_contacts(int $exceptUserId = 0): array
{
    ensure_account_columns();
    $rows = q("SELECT u.id, u.account_role, u.display_name, u.role_title, e.first_name, e.last_name, e.title, e.email, e.status
               FROM users u LEFT JOIN employees e ON e.id = u.employee_id
               WHERE u.id <> ? AND (u.account_role = 'admin' OR (e.id IS NOT NULL AND e.status = 'Active'))
               ORDER BY u.account_role = 'admin' DESC, COALESCE(e.last_name, u.display_name), e.first_name", [$exceptUserId])->fetchAll();
    $contacts = [];
    foreach ($rows as $r) {
        $isAdmin = $r['account_role'] === 'admin';
        $contacts[(int) $r['id']] = [
            'id' => (int) $r['id'],
            'name' => $isAdmin ? $r['display_name'] : $r['first_name'] . ' ' . $r['last_name'],
            'role' => $isAdmin ? ($r['role_title'] ?: 'HR administrator') : ($r['title'] ?: 'Employee'),
            'isAdmin' => $isAdmin,
            'email' => $isAdmin ? '' : (string) $r['email'],
        ];
    }
    return $contacts;
}

/* Name and role of any account, including ones no longer active (for old messages). */
function message_person(int $userId): array
{
    static $cache = [];
    if (isset($cache[$userId])) return $cache[$userId];
    $r = q('SELECT u.account_role, u.display_name, u.role_title, e.first_name, e.last_name, e.title FROM users u LEFT JOIN employees e ON e.id = u.employee_id WHERE u.id = ?', [$userId])->fetch();
    if (!$r) return $cache[$userId] = ['name' => 'Former user', 'role' => ''];
    $isAdmin = $r['account_role'] === 'admin';
    return $cache[$userId] = [
        'name' => $isAdmin || !$r['first_name'] ? $r['display_name'] : $r['first_name'] . ' ' . $r['last_name'],
        'role' => $isAdmin ? ($r['role_title'] ?: 'HR administrator') : ($r['title'] ?: 'Employee'),
    ];
}

/* Validates an attachment by its contents: PDF, JPG, PNG, Word or Excel, up to 10 MB. */
function message_attachment_upload(array $file): ?array
{
    $code = $file['error'] ?? UPLOAD_ERR_NO_FILE;
    if ($code === UPLOAD_ERR_NO_FILE) return null;
    $max = MESSAGE_ATTACHMENT_MAX_MB;
    if ($code === UPLOAD_ERR_INI_SIZE || $code === UPLOAD_ERR_FORM_SIZE || ($file['size'] ?? 0) > $max * 1024 * 1024) fail("That file is too large. Attach a file up to $max MB.", 422, 'attachment');
    if ($code !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'] ?? '')) fail('The file could not be uploaded. Try again.', 422, 'attachment');
    $head = (string) file_get_contents($file['tmp_name'], false, null, 0, 8);
    $name = preg_replace('/[^A-Za-z0-9._ ()-]/', '_', basename((string) ($file['name'] ?? 'attachment')));
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    $types = [
        'pdf' => ['%PDF', 'application/pdf'],
        'jpg' => ["\xFF\xD8\xFF", 'image/jpeg'], 'jpeg' => ["\xFF\xD8\xFF", 'image/jpeg'],
        'png' => ["\x89PNG\r\n\x1A\n", 'image/png'],
        'docx' => ["PK\x03\x04", 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
        'xlsx' => ["PK\x03\x04", 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
        'doc' => ["\xD0\xCF\x11\xE0", 'application/msword'],
        'xls' => ["\xD0\xCF\x11\xE0", 'application/vnd.ms-excel'],
    ];
    if (!isset($types[$ext]) || strncmp($head, $types[$ext][0], strlen($types[$ext][0])) !== 0) {
        fail('Attach a PDF, JPG, PNG, Word (.docx/.doc) or Excel (.xlsx/.xls) file.', 422, 'attachment');
    }
    return ['tmp' => $file['tmp_name'], 'type' => $types[$ext][1], 'name' => mb_substr($name !== '' ? $name : 'attachment', 0, 160), 'size' => (int) $file['size'], 'ext' => $ext];
}

/* Send a new message, or reply in a conversation (threadId). The sender is always the signed-in account. */
function act_message_send(array $in, array $user, ?array $file): array
{
    ensure_messages();
    $threadId = int_in($in, 'threadId', false);
    $subject = '';
    if ($threadId) {
        // A reply goes to the other person in the conversation; the user must be part of it.
        $root = q('SELECT id, sender_id, recipient_id, subject FROM messages WHERE id = ? AND thread_id IS NULL', [$threadId])->fetch();
        if (!$root || !in_array((int) $user['id'], [(int) $root['sender_id'], (int) $root['recipient_id']], true)) fail('That conversation no longer exists.', 404);
        $recipientId = (int) $root['sender_id'] === (int) $user['id'] ? (int) $root['recipient_id'] : (int) $root['sender_id'];
        $subject = $root['subject'];
    } else {
        $recipientId = int_in($in, 'to', false) ?? 0;
        $subject = str_in($in, 'subject', 160, true, 'Subject');
    }
    $contacts = message_contacts((int) $user['id']);
    if (!isset($contacts[$recipientId])) fail($recipientId === (int) $user['id'] ? 'You can’t send a message to yourself.' : 'Choose who to send the message to.', 422, 'to');
    $body = str_in($in, 'body', 5000, $file === null, 'Message');
    $stored = null;
    if ($file) {
        $stored = bin2hex(random_bytes(16)) . '.' . $file['ext'];
        if (!move_uploaded_file($file['tmp'], message_storage_dir() . '/' . $stored)) fail('The attachment could not be saved. Try again.', 500, 'attachment');
    }
    q('INSERT INTO messages (thread_id, sender_id, recipient_id, subject, body, attachment_path, attachment_name, attachment_type, attachment_size) VALUES (?,?,?,?,?,?,?,?,?)',
        [$threadId, $user['id'], $recipientId, $subject, $body, $stored, $file['name'] ?? null, $file['type'] ?? null, $file['size'] ?? null]);
    $id = (int) db()->lastInsertId();
    $alert = message_email_alert($contacts[$recipientId], $user, $subject, $id);
    return ['id' => $id, 'thread' => $threadId ?: $id, 'emailed' => $alert === null, 'emailNote' => $alert];
}

/* "You have a new message" to the recipient's email on file. The message itself stays in the system. */
function message_email_alert(array $recipient, array $sender, string $subject, int $messageId): ?string
{
    if ($recipient['email'] === '') return 'no email on file';
    $text = 'Hello ' . $recipient['name'] . ",\n\nYou have a new message in PSA HRMS from " . $sender['name'] . ":\n\n    " . $subject
        . "\n\nSign in to PSA HRMS and open Messages to read it" . (defined('EMPLOYEE_SIGN_IN_URL') && EMPLOYEE_SIGN_IN_URL !== '' ? ': ' . EMPLOYEE_SIGN_IN_URL : '.')
        . "\n\nThis is an automatic notice; replies to this email are not read.";
    $error = special_order_mail($recipient['email'], 'New message in PSA HRMS: ' . $subject, $text, null);
    if ($error !== null) q('UPDATE messages SET email_error = ? WHERE id = ?', [mb_substr($error, 0, 255), $messageId]);
    return $error;
}

/* The conversations an account is part of, newest first: one row per thread for Inbox or Sent. */
function message_threads(int $userId, string $box): array
{
    ensure_messages();
    $rows = q('SELECT m.*, COALESCE(m.thread_id, m.id) AS root FROM messages m WHERE m.sender_id = ? OR m.recipient_id = ? ORDER BY m.created_at DESC, m.id DESC', [$userId, $userId])->fetchAll();
    $threads = [];
    foreach ($rows as $m) {
        $root = (int) $m['root'];
        if (!isset($threads[$root])) $threads[$root] = ['id' => $root, 'last' => $m, 'unread' => 0, 'received' => false, 'sent' => false, 'attachments' => 0, 'count' => 0];
        $t = &$threads[$root];
        $t['count']++;
        if ($m['attachment_path']) $t['attachments']++;
        if ((int) $m['recipient_id'] === $userId) { $t['received'] = true; if (!$m['read_at']) $t['unread']++; }
        if ((int) $m['sender_id'] === $userId) $t['sent'] = true;
        if ($m['thread_id'] === null) { $t['subject'] = $m['subject']; $t['other'] = (int) $m['sender_id'] === $userId ? (int) $m['recipient_id'] : (int) $m['sender_id']; }
        unset($t);
    }
    return array_values(array_filter($threads, function ($t) use ($box) { return $box === 'sent' ? $t['sent'] : $t['received']; }));
}

/* One conversation, if the account is part of it; opening it marks its messages to them as read. */
function message_thread(int $userId, int $threadId): ?array
{
    ensure_messages();
    $messages = q('SELECT * FROM messages WHERE id = ? OR thread_id = ? ORDER BY created_at, id', [$threadId, $threadId])->fetchAll();
    if (!$messages || $messages[0]['thread_id'] !== null) return null;
    $root = $messages[0];
    if (!in_array($userId, [(int) $root['sender_id'], (int) $root['recipient_id']], true)) return null;
    q('UPDATE messages SET read_at = NOW() WHERE (id = ? OR thread_id = ?) AND recipient_id = ? AND read_at IS NULL', [$threadId, $threadId, $userId]);
    return ['root' => $root, 'messages' => $messages, 'other' => (int) $root['sender_id'] === $userId ? (int) $root['recipient_id'] : (int) $root['sender_id']];
}

function message_unread_count(int $userId): int
{
    ensure_messages();
    return (int) q('SELECT COUNT(*) FROM messages WHERE recipient_id = ? AND read_at IS NULL', [$userId])->fetchColumn();
}

/* An attachment, only for the sender or recipient of its message. */
function message_attachment_for(array $user, int $messageId): ?array
{
    ensure_messages();
    $m = q('SELECT sender_id, recipient_id, attachment_path, attachment_name, attachment_type FROM messages WHERE id = ? AND attachment_path IS NOT NULL', [$messageId])->fetch();
    if (!$m || !in_array((int) $user['id'], [(int) $m['sender_id'], (int) $m['recipient_id']], true)) return null;
    $path = message_storage_dir() . '/' . basename($m['attachment_path']);
    if (!is_file($path)) return null;
    return ['bytes' => (string) file_get_contents($path), 'name' => $m['attachment_name'], 'type' => $m['attachment_type']];
}

function message_file_size(?int $bytes): string
{
    if (!$bytes) return '';
    return $bytes >= 1048576 ? round($bytes / 1048576, 1) . ' MB' : max(1, (int) round($bytes / 1024)) . ' KB';
}
