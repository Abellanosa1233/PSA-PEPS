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
    // Replies that came back by email: the email's Message-ID, so the same email is never added twice.
    $hasInbound = q("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = ? AND table_name = 'messages' AND column_name = 'inbound_message_id'", [DB_NAME])->fetchColumn();
    if (!$hasInbound) q('ALTER TABLE messages ADD COLUMN inbound_message_id VARCHAR(255) NULL, ADD UNIQUE KEY uq_message_inbound (inbound_message_id)');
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
    ensure_profile_image_columns();
    $r = q('SELECT u.account_role, u.display_name, u.role_title, u.profile_image_updated_at, e.first_name, e.last_name, e.title FROM users u LEFT JOIN employees e ON e.id = u.employee_id WHERE u.id = ?', [$userId])->fetch();
    if (!$r) return $cache[$userId] = ['name' => 'Former user', 'role' => '', 'photo' => null];
    $isAdmin = $r['account_role'] === 'admin';
    return $cache[$userId] = [
        'name' => $isAdmin || !$r['first_name'] ? $r['display_name'] : $r['first_name'] . ' ' . $r['last_name'],
        'role' => $isAdmin ? ($r['role_title'] ?: 'HR administrator') : ($r['title'] ?: 'Employee'),
        // Profile picture (Chat shows it to people who share a chat with this person); null = initials.
        'photo' => $r['profile_image_updated_at'] ? 'api/index.php?action=profile.image&user=' . $userId . '&v=' . strtotime((string) $r['profile_image_updated_at']) : null,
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
    $alert = message_email_alert($contacts[$recipientId], $user['name'], $subject, $body, $file['name'] ?? null, $id, $threadId ?: $id, $recipientId);
    return ['id' => $id, 'thread' => $threadId ?: $id, 'emailed' => $alert === null, 'emailNote' => $alert];
}

/* Emails the message to the recipient's address on file. With the Gmail sender, replying to that
   email from Gmail (or any mail app) brings the reply back into this conversation: the Reply-To is
   the sender's own Gmail with a "+hrms-…" code for this conversation and recipient (see
   message_fetch_email_replies). Attachments stay in the system; the email says one is waiting. */
function message_email_alert(array $recipient, string $senderName, string $subject, string $body, ?string $attachment, int $messageId, int $threadId, int $recipientUserId): ?string
{
    if ($recipient['email'] === '') return 'no email on file';
    $signIn = defined('EMPLOYEE_SIGN_IN_URL') && EMPLOYEE_SIGN_IN_URL !== '' ? EMPLOYEE_SIGN_IN_URL : '';
    $replyTo = message_reply_address($threadId, $recipientUserId);
    $text = 'Hello ' . $recipient['name'] . ",\n\n" . $senderName . ' sent you a message in PSA HRMS:' . "\n\n"
        . 'Subject: ' . $subject . "\n\n" . ($body !== '' ? $body . "\n\n" : '')
        . ($attachment ? '[Attachment: ' . $attachment . ' — open it in PSA HRMS › Messages' . ($signIn ? ' (' . $signIn . ')' : '') . "]\n\n" : '')
        . '— ' . "\n"
        . ($replyTo ? "Reply to this email to answer. Your reply (and any PDF, image, Word or Excel file you attach) is added to this conversation in PSA HRMS, even if you don't sign in.\n" : '')
        . 'You can also read and reply in PSA HRMS › Messages' . ($signIn ? ': ' . $signIn : '.');
    $error = message_mail($recipient['email'], $subject . ' — PSA HRMS message', $text, $replyTo, '<hrms-' . $messageId . '-' . bin2hex(random_bytes(4)) . '@psa-hrms>');
    if ($error !== null) q('UPDATE messages SET email_error = ? WHERE id = ?', [mb_substr($error, 0, 255), $messageId]);
    return $error;
}

/* A plain email with a Reply-To and Message-ID (Gmail sender), or through Resend when that's the sender. */
function message_mail(string $to, string $subject, string $text, ?string $replyTo, string $messageId): ?string
{
    if (!(defined('GMAIL_SMTP_USER') && GMAIL_SMTP_USER !== '')) return special_order_mail($to, $subject, $text, null);
    if (!function_exists('curl_init')) return 'Email needs the PHP cURL extension.';
    $sender = GMAIL_SMTP_USER;
    $payload = implode("\r\n", array_merge([
        'Date: ' . date(DATE_RFC2822), "From: PSA HRMS <$sender>", "To: <$to>",
        'Subject: =?UTF-8?B?' . base64_encode($subject) . '?=', 'Message-ID: ' . $messageId,
    ], $replyTo ? ["Reply-To: PSA HRMS <$replyTo>"] : [], [
        'MIME-Version: 1.0', 'Content-Type: text/plain; charset=UTF-8', 'Content-Transfer-Encoding: base64', '', chunk_split(base64_encode($text)),
    ]));
    $offset = 0;
    $request = curl_init('smtp://smtp.gmail.com:587');
    curl_setopt_array($request, [
        CURLOPT_USE_SSL => CURLUSESSL_ALL, CURLOPT_USERNAME => $sender,
        CURLOPT_PASSWORD => str_replace(' ', '', (string) (defined('GMAIL_SMTP_APP_PASSWORD') ? GMAIL_SMTP_APP_PASSWORD : '')),
        CURLOPT_MAIL_FROM => "<$sender>", CURLOPT_MAIL_RCPT => ["<$to>"], CURLOPT_UPLOAD => true, CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 30,
        CURLOPT_READFUNCTION => function ($handle, $stream, int $length) use ($payload, &$offset): string {
            $chunk = substr($payload, $offset, $length);
            $offset += strlen($chunk);
            return $chunk;
        },
    ]);
    $sent = curl_exec($request);
    $status = (int) curl_getinfo($request, CURLINFO_RESPONSE_CODE);
    $errno = curl_errno($request);
    curl_close($request);
    if (in_array($errno, [5, 6, 7, 28], true)) return 'This server couldn’t reach Gmail. Check its internet connection, or whether the host allows sending email.';
    if ($errno === 67) return 'Gmail refused the sign-in. Check the Gmail address and app password in api/config.php.';
    return $sent === false || $status < 200 || $status >= 300 ? 'Gmail did not accept the email. Check the sender settings.' : null;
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

/* ---- Small display helpers for the Messages pages ---- */

/* Initials in a circle, coloured from the name so each person keeps the same colour everywhere. */
function message_avatar(string $name, string $class = ''): string
{
    $hue = avatar_hue($name); // same colour as on Chat and the rest of the system
    return '<span class="msg-avatar' . ($class !== '' ? ' ' . h($class) : '') . '" style="--av-h:' . $hue . '" aria-hidden="true">' . h(initials($name) ?: '?') . '</span>';
}

/* "pdf", "image", "word", "excel" or "file", for the attachment badge colour and label. */
function message_file_kind(string $type, string $name = ''): string
{
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    if ($type === 'application/pdf' || $ext === 'pdf') return 'pdf';
    if (strpos($type, 'image/') === 0 || in_array($ext, ['jpg', 'jpeg', 'png'], true)) return 'image';
    if (in_array($ext, ['doc', 'docx'], true) || strpos($type, 'word') !== false) return 'word';
    if (in_array($ext, ['xls', 'xlsx'], true) || strpos($type, 'sheet') !== false || strpos($type, 'excel') !== false) return 'excel';
    return 'file';
}

/* Inbox time: "2:15 PM" today, "Yesterday", "Mon" this week, then "Nov 3" or "Nov 3, 2025". */
function message_when(string $datetime): string
{
    $at = new DateTimeImmutable($datetime);
    $today = new DateTimeImmutable('today');
    $days = (int) $today->diff($at->setTime(0, 0))->format('%r%a');
    if ($days === 0) return $at->format('g:i A');
    if ($days === -1) return 'Yesterday';
    if ($days > -7 && $days < 0) return $at->format('D');
    return $at->format($at->format('Y') === $today->format('Y') ? 'M j' : 'M j, Y');
}

/* Day separator in a conversation: "Today", "Yesterday" or "Monday, Nov 3, 2026". */
function message_day_label(string $datetime): string
{
    $at = new DateTimeImmutable($datetime);
    $days = (int) (new DateTimeImmutable('today'))->diff($at->setTime(0, 0))->format('%r%a');
    return $days === 0 ? 'Today' : ($days === -1 ? 'Yesterday' : $at->format('l, M j, Y'));
}

/* What the Messages pages check every few seconds (page "message-live", see assets/js/messages-live.js):
   the unread count and a short fingerprint that changes whenever a message to or from this person
   arrives, is sent, or is read. When the fingerprint changes, the open page reloads its message parts. */
function message_live_state(int $userId): array
{
    ensure_messages();
    $row = q('SELECT COALESCE(MAX(id), 0) AS last_id, COUNT(*) AS total, COUNT(read_at) AS read_count,
                     SUM(recipient_id = ? AND read_at IS NULL) AS unread
              FROM messages WHERE sender_id = ? OR recipient_id = ?', [$userId, $userId, $userId])->fetch();
    return [
        'unread' => (int) $row['unread'],
        'sig' => $row['last_id'] . '-' . $row['total'] . '-' . $row['read_count'],
    ];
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


/* ---------- Replies by email ----------
   Each emailed message carries a Reply-To of the sender Gmail plus a code for the conversation and
   the person it was sent to: name+hrms-t{thread}u{user}-{signature}@gmail.com. Gmail delivers those
   to the same inbox. message_fetch_email_replies() reads only unread emails sent to such addresses,
   checks the code's signature and that the email came from that person's address on file, and adds
   the reply (and its attachments) to the conversation. Other emails in the inbox are never touched. */

function message_reply_secret(): string
{
    $secret = q("SELECT v FROM settings WHERE k = 'msgReplySecret'")->fetchColumn();
    if ($secret) return (string) json_decode((string) $secret, true);
    q("INSERT IGNORE INTO settings (k, v) VALUES ('msgReplySecret', ?)", [json_encode(bin2hex(random_bytes(24)))]);
    return (string) json_decode((string) q("SELECT v FROM settings WHERE k = 'msgReplySecret'")->fetchColumn(), true);
}

function message_reply_signature(int $threadId, int $userId): string
{
    return substr(hash_hmac('sha256', $threadId . '|' . $userId, message_reply_secret()), 0, 12);
}

/* The Reply-To for one person in one conversation, or null when the sender isn't a Gmail inbox we can read. */
function message_reply_address(int $threadId, int $userId): ?string
{
    if (!(defined('GMAIL_SMTP_USER') && GMAIL_SMTP_USER !== '') || strpos(GMAIL_SMTP_USER, '@') === false) return null;
    [$local, $domain] = explode('@', strtolower(GMAIL_SMTP_USER), 2);
    $local = explode('+', $local, 2)[0];
    return $local . '+hrms-t' . $threadId . 'u' . $userId . '-' . message_reply_signature($threadId, $userId) . '@' . $domain;
}

/* Checks the inbox at most every $minSeconds (shared by every visitor), so replies arrive even when
   nobody is signed in. Never breaks the page that triggered it. */
function message_poll_if_due(int $minSeconds = 120): void
{
    if (!(defined('GMAIL_SMTP_USER') && GMAIL_SMTP_USER !== '') || !function_exists('curl_init')) return;
    try {
        ensure_messages();
        $last = (int) json_decode((string) (q("SELECT v FROM settings WHERE k = 'msgLastPoll'")->fetchColumn() ?: '0'), true);
        if ($last > time() - $minSeconds) return;
        // Claim this round first, so two visitors at once don't both check.
        q("INSERT INTO settings (k, v) VALUES ('msgLastPoll', ?) ON DUPLICATE KEY UPDATE v = VALUES(v)", [json_encode(time())]);
        message_fetch_email_replies(15, 8);
    } catch (Throwable $e) {
        error_log('[hrms messages] reply check failed: ' . $e->getMessage());
    }
}

function message_imap(string $path, ?string $command, int $timeout): string
{
    $request = curl_init('imaps://imap.gmail.com:993/' . $path);
    curl_setopt_array($request, [
        CURLOPT_USERNAME => GMAIL_SMTP_USER,
        CURLOPT_PASSWORD => str_replace(' ', '', (string) (defined('GMAIL_SMTP_APP_PASSWORD') ? GMAIL_SMTP_APP_PASSWORD : '')),
        CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => $timeout,
    ] + ($command !== null ? [CURLOPT_CUSTOMREQUEST => $command] : []));
    $out = curl_exec($request);
    $error = curl_error($request);
    curl_close($request);
    if ($out === false) throw new RuntimeException('Gmail inbox: ' . $error);
    return (string) $out;
}

/* Reads up to $limit unread replies from the Gmail inbox into their conversations. Returns a summary. */
function message_fetch_email_replies(int $limit = 25, int $timeout = 20): array
{
    ensure_messages();
    $summary = ['checked' => 0, 'added' => 0, 'skipped' => []];
    if (!(defined('GMAIL_SMTP_USER') && GMAIL_SMTP_USER !== '')) return $summary + ['note' => 'No Gmail sender is set up in api/config.php.'];
    $found = message_imap('INBOX', 'UID SEARCH UNSEEN TO "+hrms-t"', $timeout);
    preg_match('/\* SEARCH([\d ]*)/', $found, $m);
    $uids = array_slice(array_filter(array_map('intval', preg_split('/\s+/', trim($m[1] ?? '')))), 0, $limit);
    foreach ($uids as $uid) {
        $summary['checked']++;
        $raw = message_imap('INBOX;UID=' . $uid, null, $timeout); // fetching marks it read in Gmail
        $result = message_store_email_reply($raw);
        if ($result === true) $summary['added']++;
        else $summary['skipped'][] = $result;
    }
    return $summary;
}

/* Adds one raw email to its conversation. Returns true, or why it was not added. */
function message_store_email_reply(string $raw)
{
    $mail = mime_parse($raw);
    $h = $mail['headers'];
    $messageId = trim($h['message-id'] ?? '') ?: 'nohash-' . sha1($raw);
    if (q('SELECT COUNT(*) FROM messages WHERE inbound_message_id = ?', [$messageId])->fetchColumn()) return 'already added';
    // The conversation code, from whichever address header carries it.
    $addresses = implode(' ', array_map(function ($k) use ($h) { return $h[$k] ?? ''; }, ['to', 'delivered-to', 'x-original-to', 'cc']));
    if (!preg_match('/\+hrms-t(\d+)u(\d+)-([a-f0-9]{12})@/i', $addresses, $code)) return 'not a reply to a system message';
    $threadId = (int) $code[1];
    $userId = (int) $code[2];
    if (!hash_equals(message_reply_signature($threadId, $userId), strtolower($code[3]))) return 'invalid conversation code';
    $root = q('SELECT id, sender_id, recipient_id, subject FROM messages WHERE id = ? AND thread_id IS NULL', [$threadId])->fetch();
    if (!$root || !in_array($userId, [(int) $root['sender_id'], (int) $root['recipient_id']], true)) return 'conversation not found';
    // Only the person the email was sent to may reply through it.
    $expected = strtolower((string) q("SELECT e.email FROM users u JOIN employees e ON e.id = u.employee_id WHERE u.id = ? AND e.status = 'Active'", [$userId])->fetchColumn());
    preg_match('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+/i', $h['from'] ?? '', $from);
    if ($expected === '' || strtolower($from[0] ?? '') !== $expected) return 'sent from an address that is not on file (' . ($from[0] ?? 'unknown') . ')';
    $recipientId = (int) $root['sender_id'] === $userId ? (int) $root['recipient_id'] : (int) $root['sender_id'];
    $body = message_strip_quoted($mail['text']);
    $files = [];
    foreach ($mail['attachments'] as $a) {
        $file = message_email_attachment($a);
        if ($file) $files[] = $file;
    }
    if ($body === '' && !$files) return 'empty reply';
    $insert = function (string $text, ?array $file, ?string $inboundId) use ($threadId, $userId, $recipientId, $root) {
        q('INSERT INTO messages (thread_id, sender_id, recipient_id, subject, body, attachment_path, attachment_name, attachment_type, attachment_size, inbound_message_id) VALUES (?,?,?,?,?,?,?,?,?,?)',
            [$threadId, $userId, $recipientId, $root['subject'], $text, $file['path'] ?? null, $file['name'] ?? null, $file['type'] ?? null, $file['size'] ?? null, $inboundId]);
        return (int) db()->lastInsertId();
    };
    // The reply text with its first attachment; each further attachment as its own message.
    $id = $insert($body, $files[0] ?? null, $messageId);
    foreach (array_slice($files, 1) as $file) $insert('', $file, null);
    // Let the other person know, by email too if they have one (HR sees it in the system).
    $other = message_contacts($userId)[$recipientId] ?? null;
    if ($other) message_email_alert($other, message_person($userId)['name'], $root['subject'], $body, $files[0]['name'] ?? null, $id, $threadId, $recipientId);
    return true;
}

/* Saves an emailed attachment if it is one of the allowed types (checked by content), up to 10 MB. */
function message_email_attachment(array $a): ?array
{
    $name = preg_replace('/[^A-Za-z0-9._ ()-]/', '_', basename($a['filename'] !== '' ? $a['filename'] : 'attachment'));
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    $magic = ['pdf' => '%PDF', 'jpg' => "\xFF\xD8\xFF", 'jpeg' => "\xFF\xD8\xFF", 'png' => "\x89PNG\r\n\x1A\n", 'docx' => "PK\x03\x04", 'xlsx' => "PK\x03\x04", 'doc' => "\xD0\xCF\x11\xE0", 'xls' => "\xD0\xCF\x11\xE0"];
    $types = ['pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'doc' => 'application/msword', 'xls' => 'application/vnd.ms-excel'];
    if (!isset($magic[$ext]) || strncmp($a['content'], $magic[$ext], strlen($magic[$ext])) !== 0) return null;
    if (strlen($a['content']) > MESSAGE_ATTACHMENT_MAX_MB * 1024 * 1024) return null;
    $path = bin2hex(random_bytes(16)) . '.' . $ext;
    if (file_put_contents(message_storage_dir() . '/' . $path, $a['content']) === false) return null;
    return ['path' => $path, 'name' => mb_substr($name, 0, 160), 'type' => $types[$ext], 'size' => strlen($a['content'])];
}

/* The new text of a reply, without the quoted earlier email ("On ... wrote:", "> ...", Outlook headers). */
function message_strip_quoted(string $text): string
{
    $text = "\n" . str_replace(["\r\n", "\r"], "\n", $text);
    $cuts = [
        '/\nOn [^\n]{0,300}?(\n[^\n]{0,300}?)?wrote:\s*\n/su',   // Gmail, Apple Mail (may wrap over two lines)
        '/\n-{2,}\s*Original Message\s*-{2,}/iu',                // Outlook
        '/\n_{5,}\s*\n\s*From:/u',                               // Outlook web
        '/\nFrom:\s[^\n]+\n(Sent|Date):\s/u',                    // Outlook header block
        '/\n(>[^\n]*(\n|$)){2,}/u',                              // a quoted block
    ];
    foreach ($cuts as $pattern) {
        if (preg_match($pattern, $text, $m, PREG_OFFSET_CAPTURE)) $text = substr($text, 0, $m[0][1]);
    }
    return mb_substr(trim(preg_replace("/\n{3,}/", "\n\n", $text)), 0, 5000);
}

/* ---------- A small MIME reader (no PHP extension needed) ---------- */

function mime_parse(string $raw): array
{
    $out = ['headers' => [], 'text' => '', 'html' => '', 'attachments' => []];
    $walk = function (string $part, bool $top) use (&$walk, &$out) {
        $part = str_replace("\r\n", "\n", $part);
        $split = strpos($part, "\n\n");
        $head = $split === false ? $part : substr($part, 0, $split);
        $body = $split === false ? '' : substr($part, $split + 2);
        $headers = [];
        foreach (preg_split('/\n(?![ \t])/', $head) as $line) {
            if (strpos($line, ':') === false) continue;
            [$k, $v] = explode(':', $line, 2);
            $k = strtolower(trim($k));
            $v = trim(preg_replace('/\n[ \t]+/', ' ', $v));
            $headers[$k] = isset($headers[$k]) ? $headers[$k] . ', ' . $v : $v;
        }
        if ($top) $out['headers'] = array_map('mime_decode_header', $headers);
        $type = strtolower(trim(explode(';', $headers['content-type'] ?? 'text/plain')[0]));
        if (strpos($type, 'multipart/') === 0) {
            $boundary = mime_param($headers['content-type'] ?? '', 'boundary');
            if ($boundary === '') return;
            foreach (preg_split('/\n--' . preg_quote($boundary, '/') . '(--)?[ \t]*(\n|$)/', "\n" . $body) as $i => $sub) {
                if ($i > 0 && trim($sub) !== '') $walk($sub, false);
            }
            return;
        }
        $encoding = strtolower(trim($headers['content-transfer-encoding'] ?? ''));
        $content = $encoding === 'base64' ? (string) base64_decode(preg_replace('/\s+/', '', $body)) : ($encoding === 'quoted-printable' ? quoted_printable_decode($body) : $body);
        $filename = mime_param($headers['content-disposition'] ?? '', 'filename');
        if ($filename === '') $filename = mime_param($headers['content-type'] ?? '', 'name');
        $disposition = strtolower(trim(explode(';', $headers['content-disposition'] ?? '')[0]));
        if ($filename !== '' || $disposition === 'attachment') {
            $out['attachments'][] = ['filename' => mime_decode_header($filename), 'type' => $type, 'content' => $content];
            return;
        }
        $charset = mime_param($headers['content-type'] ?? '', 'charset');
        if ($charset !== '' && strtoupper($charset) !== 'UTF-8') $content = (string) @mb_convert_encoding($content, 'UTF-8', $charset);
        if ($type === 'text/plain' && $out['text'] === '') $out['text'] = $content;
        if ($type === 'text/html' && $out['html'] === '') $out['html'] = $content;
    };
    $walk($raw, true);
    if ($out['text'] === '' && $out['html'] !== '') {
        // HTML-only email: drop Gmail's quoted part, then keep the readable text.
        $html = preg_replace('/<div class="gmail_quote.*$/si', '', $out['html']);
        $html = preg_replace('/<blockquote.*$/si', '', $html);
        $out['text'] = trim(html_entity_decode(strip_tags(preg_replace('/<(br|\/p|\/div)[^>]*>/i', "\n", $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }
    return $out;
}

function mime_param(string $header, string $name): string
{
    // RFC 2231 form first (filename*=UTF-8''...), then the plain form.
    if (preg_match('/' . preg_quote($name, '/') . '\*=(?:([^\']*)\'[^\']*\')?("?)([^";]+)\2/i', $header, $m)) {
        $value = rawurldecode($m[3]);
        return $m[1] !== '' && strtoupper($m[1]) !== 'UTF-8' ? (string) @mb_convert_encoding($value, 'UTF-8', $m[1]) : $value;
    }
    if (preg_match('/(?:^|;)\s*' . preg_quote($name, '/') . '\s*=\s*("([^"]*)"|[^;]+)/i', $header, $m)) {
        return trim(isset($m[2]) && $m[2] !== '' ? $m[2] : $m[1], " \t\"");
    }
    return '';
}

function mime_decode_header(string $value): string
{
    $decoded = @iconv_mime_decode($value, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8');
    return $decoded !== false ? $decoded : $value;
}
