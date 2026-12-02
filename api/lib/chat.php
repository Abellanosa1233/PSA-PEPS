<?php
declare(strict_types=1);

/* Chat: the instant messenger, separate from Mail (api/lib/messages.php).
   - One-to-one chats between any two accounts (HR or employee), and named group chats.
   - Pictures and files (same types and limits as Mail), stored in storage/chat and only handed
     out to members of the conversation (chat_attachment_for()).
   - Online / last seen, "typing…", read state ("Seen") and unread counts.
   - No emails: Chat lives only inside the system. Formal messages go through Mail.
   The page is views/pages/messenger.php; it talks to index.php's "messenger-api" (chat_api() below) and
   updates live with assets/js/messenger.js. Its web addresses say "messenger", not "chat": the free
   host (InfinityFree) blocks any address containing "chat". */

const CHAT_ONLINE_SECONDS = 60;   // seen within this long = Online
const CHAT_TYPING_SECONDS = 6;    // "typing…" lasts this long after the last keystroke
const CHAT_GROUP_MAX = 100;
const CHAT_REACTIONS = ['❤️', '😆', '😮', '😢', '😡', '👍'];

function ensure_chat(): void
{
    static $checked = false;
    if ($checked) return;
    // Check first: CREATE TABLE would silently commit an open transaction.
    $have = array_flip(q("SELECT table_name FROM information_schema.tables WHERE table_schema = ? AND table_name LIKE 'chat\\_%'", [DB_NAME])->fetchAll(PDO::FETCH_COLUMN));
    if (!isset($have['chat_conversations'])) db()->exec("CREATE TABLE chat_conversations (
        id INT AUTO_INCREMENT PRIMARY KEY,
        is_group TINYINT(1) NOT NULL DEFAULT 0,
        name VARCHAR(80) NULL,                    -- groups only
        direct_key VARCHAR(32) NULL,              -- one-to-one: 'smallerId-largerId', so each pair has one chat
        created_by INT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        last_message_at DATETIME NULL,
        UNIQUE KEY uq_chat_direct (direct_key)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    if (!isset($have['chat_members'])) db()->exec("CREATE TABLE chat_members (
        conversation_id INT NOT NULL, user_id INT NOT NULL,
        joined_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        last_read_id INT NOT NULL DEFAULT 0,      -- the newest message this member has seen
        PRIMARY KEY (conversation_id, user_id), INDEX idx_chat_member_user (user_id),
        CONSTRAINT fk_chat_member_conversation FOREIGN KEY (conversation_id) REFERENCES chat_conversations(id) ON DELETE CASCADE,
        CONSTRAINT fk_chat_member_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    if (!isset($have['chat_messages'])) db()->exec("CREATE TABLE chat_messages (
        id INT AUTO_INCREMENT PRIMARY KEY,
        conversation_id INT NOT NULL,
        sender_id INT NULL,                       -- NULL: a notice such as 'Ana added Ben'
        body TEXT NOT NULL,
        attachment_path VARCHAR(80) NULL, attachment_name VARCHAR(160) NULL,
        attachment_type VARCHAR(100) NULL, attachment_size INT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_chat_message_conversation (conversation_id, id),
        CONSTRAINT fk_chat_message_conversation FOREIGN KEY (conversation_id) REFERENCES chat_conversations(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    // A GIF picked from GIPHY is kept as its link (only GIPHY's own media addresses are accepted).
    $hasGif = q("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = ? AND table_name = 'chat_messages' AND column_name = 'gif_url'", [DB_NAME])->fetchColumn();
    if (!$hasGif) q('ALTER TABLE chat_messages ADD COLUMN gif_url VARCHAR(300) NULL AFTER body');
    // The sender can edit a message's text or delete the message (it stays as "deleted a message").
    $hasEdit = q("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = ? AND table_name = 'chat_messages' AND column_name = 'edited_at'", [DB_NAME])->fetchColumn();
    if (!$hasEdit) q('ALTER TABLE chat_messages ADD COLUMN edited_at DATETIME NULL AFTER created_at, ADD COLUMN deleted_at DATETIME NULL AFTER edited_at');
    // A reply quotes an earlier message in the same conversation.
    $hasReply = q("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = ? AND table_name = 'chat_messages' AND column_name = 'reply_to_id'", [DB_NAME])->fetchColumn();
    if (!$hasReply) q('ALTER TABLE chat_messages ADD COLUMN reply_to_id INT NULL AFTER sender_id');
    if (!isset($have['chat_reactions'])) db()->exec("CREATE TABLE chat_reactions (
        message_id INT NOT NULL, user_id INT NOT NULL,
        emoji VARCHAR(16) NOT NULL,               -- one reaction per person per message, as in Messenger
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (message_id, user_id),
        CONSTRAINT fk_chat_reaction_message FOREIGN KEY (message_id) REFERENCES chat_messages(id) ON DELETE CASCADE,
        CONSTRAINT fk_chat_reaction_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    if (!isset($have['chat_presence'])) db()->exec("CREATE TABLE chat_presence (
        user_id INT NOT NULL PRIMARY KEY,
        last_seen_at DATETIME NOT NULL,
        typing_in INT NULL, typing_at DATETIME NULL,
        CONSTRAINT fk_chat_presence_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $checked = true;
}

function chat_storage_dir(): string
{
    message_storage_dir(); // creates storage/ and its "Require all denied" guard
    $dir = __DIR__ . '/../../storage/chat';
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) fail('Files can’t be saved on this server: the storage folder isn’t writable.', 500);
    return $dir;
}

/* ---- Presence and typing ---- */

/* The account is active (called by every live check, on any page): marks it online. */
function chat_touch(int $userId): void
{
    ensure_chat();
    q('INSERT INTO chat_presence (user_id, last_seen_at) VALUES (?, NOW()) ON DUPLICATE KEY UPDATE last_seen_at = NOW()', [$userId]);
}

function chat_set_typing(int $userId, int $conversationId, bool $typing): void
{
    ensure_chat();
    q('INSERT INTO chat_presence (user_id, last_seen_at, typing_in, typing_at) VALUES (?, NOW(), ?, ?)
       ON DUPLICATE KEY UPDATE last_seen_at = NOW(), typing_in = VALUES(typing_in), typing_at = VALUES(typing_at)',
        [$userId, $typing ? $conversationId : null, $typing ? date('Y-m-d H:i:s') : null]);
}

/* userId => ['online' => bool, 'lastSeen' => ISO time or null] */
function chat_presence(array $userIds): array
{
    if (!$userIds) return [];
    ensure_chat();
    $out = array_fill_keys($userIds, ['online' => false, 'lastSeen' => null]);
    $rows = q('SELECT user_id, last_seen_at, last_seen_at >= NOW() - INTERVAL ' . CHAT_ONLINE_SECONDS . ' SECOND AS online
               FROM chat_presence WHERE user_id IN (' . implode(',', array_map('intval', $userIds)) . ')')->fetchAll();
    foreach ($rows as $r) $out[(int) $r['user_id']] = ['online' => (bool) $r['online'], 'lastSeen' => (new DateTimeImmutable($r['last_seen_at']))->format('c')];
    return $out;
}

/* Names of the other members typing in this conversation right now. */
function chat_typing(int $conversationId, int $exceptUserId): array
{
    $ids = q('SELECT user_id FROM chat_presence WHERE typing_in = ? AND user_id <> ? AND typing_at >= NOW() - INTERVAL ' . CHAT_TYPING_SECONDS . ' SECOND',
        [$conversationId, $exceptUserId])->fetchAll(PDO::FETCH_COLUMN);
    return array_map(function ($id) { return message_person((int) $id)['name']; }, $ids);
}

/* ---- Conversations ---- */

/* The conversation, if this account is in it. */
function chat_conversation_for(int $userId, int $conversationId): ?array
{
    ensure_chat();
    $c = q('SELECT c.*, m.last_read_id FROM chat_conversations c JOIN chat_members m ON m.conversation_id = c.id AND m.user_id = ? WHERE c.id = ?',
        [$userId, $conversationId])->fetch();
    return $c ?: null;
}

function chat_member_ids(int $conversationId): array
{
    return array_map('intval', q('SELECT user_id FROM chat_members WHERE conversation_id = ? ORDER BY joined_at, user_id', [$conversationId])->fetchAll(PDO::FETCH_COLUMN));
}

/* Can chat with: everyone who can use the system (active accounts). */
function chat_contact_ids(int $exceptUserId): array
{
    return array_keys(message_contacts($exceptUserId));
}

/* The chat between two people, created the first time. */
function chat_start_direct(int $me, int $other): int
{
    ensure_chat();
    if ($other === $me) fail('Choose someone else to chat with.');
    if (!in_array($other, chat_contact_ids($me), true)) fail('That person can’t receive chats (their account is inactive).', 422);
    $key = min($me, $other) . '-' . max($me, $other);
    $id = q('SELECT id FROM chat_conversations WHERE direct_key = ?', [$key])->fetchColumn();
    if ($id) return (int) $id;
    q('INSERT IGNORE INTO chat_conversations (is_group, direct_key, created_by) VALUES (0, ?, ?)', [$key, $me]);
    $id = (int) q('SELECT id FROM chat_conversations WHERE direct_key = ?', [$key])->fetchColumn();
    q('INSERT IGNORE INTO chat_members (conversation_id, user_id) VALUES (?, ?), (?, ?)', [$id, $me, $id, $other]);
    return $id;
}

function chat_group_name(array $in): string
{
    $name = trim(preg_replace('/\s+/u', ' ', (string) ($in['name'] ?? '')));
    if ($name === '') fail('Give the group a name.', 422, 'name');
    return mb_substr($name, 0, 80);
}

/* Valid people to add: active accounts, not me, not already in. */
function chat_pick_people(int $me, $ids, array $already = []): array
{
    $contacts = chat_contact_ids($me);
    $picked = array_values(array_unique(array_filter(array_map('intval', (array) $ids), function ($id) use ($contacts, $already) {
        return in_array($id, $contacts, true) && !in_array($id, $already, true);
    })));
    return $picked;
}

function chat_create_group(int $me, array $in): int
{
    ensure_chat();
    $name = chat_group_name($in);
    $people = chat_pick_people($me, $in['members'] ?? []);
    if (!$people) fail('Add at least one person to the group.', 422, 'members');
    if (count($people) + 1 > CHAT_GROUP_MAX) fail('A group can have up to ' . CHAT_GROUP_MAX . ' people.');
    q('INSERT INTO chat_conversations (is_group, name, created_by) VALUES (1, ?, ?)', [$name, $me]);
    $id = (int) db()->lastInsertId();
    foreach (array_merge([$me], $people) as $userId) q('INSERT INTO chat_members (conversation_id, user_id) VALUES (?, ?)', [$id, $userId]);
    chat_notice($id, message_person($me)['name'] . ' created the group “' . $name . '”.');
    return $id;
}

function chat_add_members(int $me, int $conversationId, $ids): int
{
    $c = chat_conversation_for($me, $conversationId);
    if (!$c || !$c['is_group']) fail('People can only be added to a group chat.', 404);
    $members = chat_member_ids($conversationId);
    $people = chat_pick_people($me, $ids, $members);
    if (!$people) fail('Choose someone who isn’t in the group yet.', 422, 'members');
    if (count($members) + count($people) > CHAT_GROUP_MAX) fail('A group can have up to ' . CHAT_GROUP_MAX . ' people.');
    // New members start from the newest message (they can still scroll back through the group's history).
    $latest = (int) q('SELECT COALESCE(MAX(id), 0) FROM chat_messages WHERE conversation_id = ?', [$conversationId])->fetchColumn();
    foreach ($people as $userId) q('INSERT IGNORE INTO chat_members (conversation_id, user_id, last_read_id) VALUES (?, ?, ?)', [$conversationId, $userId, $latest]);
    chat_notice($conversationId, message_person($me)['name'] . ' added ' . implode(', ', array_map(function ($id) { return message_person($id)['name']; }, $people)) . '.');
    return count($people);
}

function chat_rename(int $me, int $conversationId, array $in): void
{
    $c = chat_conversation_for($me, $conversationId);
    if (!$c || !$c['is_group']) fail('Only group chats have a name.', 404);
    $name = chat_group_name($in);
    if ($name === $c['name']) return;
    q('UPDATE chat_conversations SET name = ? WHERE id = ?', [$name, $conversationId]);
    chat_notice($conversationId, message_person($me)['name'] . ' renamed the group to “' . $name . '”.');
}

function chat_leave(int $me, int $conversationId): void
{
    $c = chat_conversation_for($me, $conversationId);
    if (!$c || !$c['is_group']) fail('You can only leave a group chat.', 404);
    q('DELETE FROM chat_members WHERE conversation_id = ? AND user_id = ?', [$conversationId, $me]);
    chat_notice($conversationId, message_person($me)['name'] . ' left the group.');
}

/* A line such as "Ana added Ben." in the conversation. */
function chat_notice(int $conversationId, string $text): void
{
    q('INSERT INTO chat_messages (conversation_id, sender_id, body) VALUES (?, NULL, ?)', [$conversationId, $text]);
    q('UPDATE chat_conversations SET last_message_at = NOW() WHERE id = ?', [$conversationId]);
}

/* ---- Messages ---- */

/* A photo or file for Chat: Mail's types (PDF, JPG, PNG, Word, Excel) plus animated GIFs. */
function chat_upload(array $file): ?array
{
    $name = strtolower((string) ($file['name'] ?? ''));
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK && pathinfo($name, PATHINFO_EXTENSION) === 'gif') {
        if (($file['size'] ?? 0) > MESSAGE_ATTACHMENT_MAX_MB * 1024 * 1024) fail('That GIF is too large. Send one up to ' . MESSAGE_ATTACHMENT_MAX_MB . ' MB.', 422, 'attachment');
        if (!is_uploaded_file($file['tmp_name'] ?? '')) fail('The file could not be uploaded. Try again.', 422, 'attachment');
        $head = (string) file_get_contents($file['tmp_name'], false, null, 0, 6);
        if ($head !== 'GIF87a' && $head !== 'GIF89a') fail('That file is not a GIF.', 422, 'attachment');
        $clean = preg_replace('/[^A-Za-z0-9._ ()-]/', '_', basename((string) $file['name']));
        return ['tmp' => $file['tmp_name'], 'type' => 'image/gif', 'name' => mb_substr($clean ?: 'animation.gif', 0, 160), 'size' => (int) $file['size'], 'ext' => 'gif'];
    }
    return message_attachment_upload($file);
}

/* Only GIPHY's own media links can be sent as a GIF (no other outside addresses in chats). */
function chat_gif_url(string $url): ?string
{
    $url = trim($url);
    if ($url === '') return null;
    if (strlen($url) > 300 || !preg_match('#^https://(media\d*|i)\.giphy\.com/[A-Za-z0-9_./?=&%-]+$#', $url)) fail('That GIF can’t be sent.', 422, 'gif');
    return $url;
}

/* GIF search for the GIF button, through GIPHY. Needs a free GIPHY API key in api/config.php
   (const GIPHY_API_KEY = '…';) on each server; without one, search is off and people can still send
   their own .gif files. The search words go to GIPHY; the key stays on the server. */
function chat_gif_search(string $query): array
{
    $key = defined('GIPHY_API_KEY') ? (string) constant('GIPHY_API_KEY') : '';
    if ($key === '') return ['enabled' => false, 'gifs' => []];
    if (!function_exists('curl_init')) return ['enabled' => false, 'gifs' => [], 'error' => 'GIF search needs PHP’s curl extension on this server.'];
    $query = mb_substr(trim($query), 0, 50);
    $url = 'https://api.giphy.com/v1/gifs/' . ($query === '' ? 'trending?' : 'search?q=' . rawurlencode($query) . '&')
        . 'api_key=' . rawurlencode($key) . '&limit=24&rating=g&bundle=messaging_non_clips';
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8, CURLOPT_CONNECTTIMEOUT => 5]);
    $raw = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $json = is_string($raw) ? json_decode($raw, true) : null;
    if ($status !== 200 || !is_array($json)) return ['enabled' => true, 'gifs' => [], 'error' => 'GIFs couldn’t be loaded right now. Try again.'];
    $gifs = [];
    foreach ($json['data'] ?? [] as $g) {
        $send = $g['images']['fixed_height']['url'] ?? ($g['images']['downsized']['url'] ?? '');
        $preview = $g['images']['fixed_width_small']['url'] ?? ($g['images']['fixed_height_small']['url'] ?? $send);
        // Keep the link without GIPHY's tracking parameters; only GIPHY media links are kept.
        $send = preg_replace('/\?.*$/', '', (string) $send);
        $preview = preg_replace('/\?.*$/', '', (string) $preview);
        if (!preg_match('#^https://(media\d*|i)\.giphy\.com/#', $send)) continue;
        $gifs[] = ['id' => (string) ($g['id'] ?? ''), 'title' => (string) ($g['title'] ?? 'GIF'), 'preview' => $preview, 'url' => $send];
    }
    return ['enabled' => true, 'gifs' => $gifs];
}

function chat_send(int $me, int $conversationId, string $body, ?array $file, string $gif = '', int $replyTo = 0): array
{
    if (!chat_conversation_for($me, $conversationId)) fail('This chat was not found, or you are no longer in it.', 404);
    $body = trim(str_replace("\r\n", "\n", $body));
    if (mb_strlen($body) > 5000) fail('Messages can be up to 5,000 characters.', 422, 'body');
    $gifUrl = chat_gif_url($gif);
    if ($body === '' && !$file && !$gifUrl) fail('Write a message or attach a file.', 422, 'body');
    if ($replyTo) {
        // Only a person's message in this same chat can be replied to (not a notice or a deleted message).
        $target = q('SELECT sender_id, deleted_at FROM chat_messages WHERE id = ? AND conversation_id = ?', [$replyTo, $conversationId])->fetch();
        if (!$target || $target['sender_id'] === null) fail('The message you’re replying to was not found.', 422);
        if ($target['deleted_at'] !== null) fail('That message was deleted, so it can’t be replied to.', 422);
    }
    $stored = null;
    if ($file) {
        $stored = bin2hex(random_bytes(16)) . '.' . $file['ext'];
        if (!move_uploaded_file($file['tmp'], chat_storage_dir() . '/' . $stored)) fail('The file could not be saved. Try again.', 500, 'attachment');
    }
    q('INSERT INTO chat_messages (conversation_id, sender_id, reply_to_id, body, gif_url, attachment_path, attachment_name, attachment_type, attachment_size) VALUES (?,?,?,?,?,?,?,?,?)',
        [$conversationId, $me, $replyTo ?: null, $body, $gifUrl, $stored, $file['name'] ?? null, $file['type'] ?? null, $file['size'] ?? null]);
    $id = (int) db()->lastInsertId();
    q('UPDATE chat_conversations SET last_message_at = NOW() WHERE id = ?', [$conversationId]);
    q('UPDATE chat_members SET last_read_id = GREATEST(last_read_id, ?) WHERE conversation_id = ? AND user_id = ?', [$id, $conversationId, $me]);
    chat_set_typing($me, $conversationId, false);
    return ['id' => $id];
}

/* One of my own messages, still in a chat I'm in and not deleted. */
function chat_own_message(int $me, int $messageId): array
{
    $m = q('SELECT * FROM chat_messages WHERE id = ?', [$messageId])->fetch();
    if (!$m || !chat_conversation_for($me, (int) $m['conversation_id'])) fail('This message was not found.', 404);
    if ($m['sender_id'] === null || (int) $m['sender_id'] !== $me) fail('You can only change your own messages.', 403);
    if ($m['deleted_at'] !== null) fail('This message was already deleted.', 422);
    return $m;
}

/* Change the text of my message. A photo, file or GIF stays; the text can be emptied only if one is there. */
function chat_edit(int $me, int $messageId, string $body): array
{
    $m = chat_own_message($me, $messageId);
    $body = trim(str_replace("\r\n", "\n", $body));
    if (mb_strlen($body) > 5000) fail('Messages can be up to 5,000 characters.', 422, 'body');
    if ($body === '' && !$m['attachment_path'] && !$m['gif_url']) fail('A message can’t be empty. Delete it instead.', 422, 'body');
    if ($body !== $m['body']) q('UPDATE chat_messages SET body = ?, edited_at = NOW() WHERE id = ?', [$body, $messageId]);
    return ['ok' => true];
}

/* Delete my message for everyone: its text, file and reactions go; a "deleted a message" line stays. */
function chat_delete(int $me, int $messageId): array
{
    $m = chat_own_message($me, $messageId);
    q('UPDATE chat_messages SET body = "", gif_url = NULL, attachment_path = NULL, attachment_name = NULL, attachment_type = NULL, attachment_size = NULL, deleted_at = NOW() WHERE id = ?', [$messageId]);
    q('DELETE FROM chat_reactions WHERE message_id = ?', [$messageId]);
    if ($m['attachment_path']) @unlink(chat_storage_dir() . '/' . basename($m['attachment_path']));
    return ['ok' => true];
}

/* Messages from $fromId on that were edited or deleted, as the page draws them, so changes appear live. */
function chat_changed_messages(int $me, int $conversationId, int $fromId): array
{
    // Also replies whose quoted message was edited or deleted, so their quote stays current.
    $rows = q('SELECT m.* FROM chat_messages m LEFT JOIN chat_messages t ON t.id = m.reply_to_id
               WHERE m.conversation_id = ? AND m.id >= ?
                 AND (m.edited_at IS NOT NULL OR m.deleted_at IS NOT NULL OR t.edited_at IS NOT NULL OR t.deleted_at IS NOT NULL)', [$conversationId, $fromId])->fetchAll();
    $out = [];
    foreach ($rows as $m) $out[(int) $m['id']] = chat_message_view($m, $me);
    return $out;
}

/* React to a message (one reaction per person). Choosing the same reaction again takes it back. */
function chat_react(int $me, int $messageId, string $emoji): array
{
    if (!in_array($emoji, CHAT_REACTIONS, true)) fail('Choose one of the reactions.', 422);
    $m = q('SELECT conversation_id, sender_id, deleted_at FROM chat_messages WHERE id = ?', [$messageId])->fetch();
    if (!$m || !chat_conversation_for($me, (int) $m['conversation_id'])) fail('This message was not found.', 404);
    if ($m['sender_id'] === null) fail('Notices can’t be reacted to.', 422);
    if ($m['deleted_at'] !== null) fail('This message was deleted.', 422);
    $current = q('SELECT emoji FROM chat_reactions WHERE message_id = ? AND user_id = ?', [$messageId, $me])->fetchColumn();
    if ($current === $emoji) {
        q('DELETE FROM chat_reactions WHERE message_id = ? AND user_id = ?', [$messageId, $me]);
        return ['emoji' => null];
    }
    q('INSERT INTO chat_reactions (message_id, user_id, emoji) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE emoji = VALUES(emoji), created_at = NOW()', [$messageId, $me, $emoji]);
    return ['emoji' => $emoji];
}

/* Reactions on a conversation's messages from $fromId on: messageId => [{emoji, count, mine, names}]. */
function chat_reactions(int $me, int $conversationId, int $fromId): array
{
    $rows = q('SELECT r.message_id, r.user_id, r.emoji FROM chat_reactions r JOIN chat_messages m ON m.id = r.message_id
               WHERE m.conversation_id = ? AND m.id >= ? ORDER BY r.created_at, r.user_id', [$conversationId, $fromId])->fetchAll();
    $out = [];
    foreach ($rows as $r) {
        $id = (int) $r['message_id'];
        $e = $r['emoji'];
        if (!isset($out[$id][$e])) $out[$id][$e] = ['emoji' => $e, 'count' => 0, 'mine' => false, 'names' => []];
        $out[$id][$e]['count']++;
        if ((int) $r['user_id'] === $me) $out[$id][$e]['mine'] = true;
        $out[$id][$e]['names'][] = (int) $r['user_id'] === $me ? 'You' : message_person((int) $r['user_id'])['name'];
    }
    return array_map('array_values', $out);
}

function chat_mark_read(int $me, int $conversationId, int $upToId): void
{
    q('UPDATE chat_members SET last_read_id = GREATEST(last_read_id, ?) WHERE conversation_id = ? AND user_id = ?', [$upToId, $conversationId, $me]);
}

/* Messages after $afterId (or the latest $limit when $afterId is 0), as the page draws them. */
function chat_messages(int $me, int $conversationId, int $afterId = 0, int $beforeId = 0, int $limit = 80): array
{
    if ($afterId > 0) {
        $rows = q('SELECT * FROM chat_messages WHERE conversation_id = ? AND id > ? ORDER BY id LIMIT 500', [$conversationId, $afterId])->fetchAll();
    } else {
        $rows = array_reverse(q('SELECT * FROM chat_messages WHERE conversation_id = ?' . ($beforeId ? ' AND id < ' . (int) $beforeId : '') . ' ORDER BY id DESC LIMIT ' . (int) $limit,
            [$conversationId])->fetchAll());
    }
    return array_map(function ($m) use ($me) { return chat_message_view($m, $me); }, $rows);
}

function chat_message_view(array $m, int $me): array
{
    $at = new DateTimeImmutable($m['created_at']);
    $sender = $m['sender_id'] === null ? null : (int) $m['sender_id'];
    $view = [
        'id' => (int) $m['id'], 'senderId' => $sender, 'system' => $sender === null, 'mine' => $sender === $me,
        'senderName' => $sender === null ? '' : message_person($sender)['name'],
        'senderPhoto' => $sender === null ? null : message_person($sender)['photo'],
        'body' => (string) $m['body'], 'at' => $at->format('c'), 'date' => $at->format('Y-m-d'), 'time' => $at->format('g:i A'),
        'gif' => $m['gif_url'] ?? null,
        'file' => null,
        'edited' => !empty($m['edited_at']), 'deleted' => !empty($m['deleted_at']),
        'reply' => empty($m['deleted_at']) && !empty($m['reply_to_id']) ? chat_reply_quote((int) $m['reply_to_id'], $me) : null,
    ];
    if ($m['attachment_path']) {
        $view['file'] = [
            'url' => page_url('messenger-file', ['id' => $m['id']]), 'name' => (string) $m['attachment_name'],
            'kind' => message_file_kind((string) $m['attachment_type'], (string) $m['attachment_name']),
            'size' => message_file_size((int) $m['attachment_size']),
        ];
    }
    return $view;
}

/* The quoted message shown above a reply: who wrote it and a short preview of it. */
function chat_reply_quote(int $id, int $me): ?array
{
    $m = q('SELECT sender_id, body, gif_url, attachment_name, attachment_type, deleted_at FROM chat_messages WHERE id = ?', [$id])->fetch();
    if (!$m || $m['sender_id'] === null) return null;
    $text = trim(preg_replace('/\s+/u', ' ', (string) $m['body']));
    if ($text === '' && !empty($m['gif_url'])) $text = 'GIF';
    if ($text === '' && $m['attachment_name']) $text = message_file_kind((string) $m['attachment_type'], (string) $m['attachment_name']) === 'image' ? '📷 Photo' : '📎 ' . $m['attachment_name'];
    $sender = (int) $m['sender_id'];
    return [
        'id' => $id, 'mine' => $sender === $me, 'senderName' => message_person($sender)['name'],
        'text' => $m['deleted_at'] !== null ? 'Message deleted' : mb_strimwidth($text, 0, 120, '…'), 'deleted' => $m['deleted_at'] !== null,
    ];
}

/* The list on the left: every chat this account is in, newest activity first. */
function chat_list(int $me): array
{
    ensure_chat();
    $convs = q('SELECT c.id, c.is_group, c.name, c.created_at, c.last_message_at, m.last_read_id
                FROM chat_conversations c JOIN chat_members m ON m.conversation_id = c.id AND m.user_id = ?
                ORDER BY COALESCE(c.last_message_at, c.created_at) DESC, c.id DESC', [$me])->fetchAll();
    if (!$convs) return [];
    $ids = implode(',', array_map(function ($c) { return (int) $c['id']; }, $convs));
    $members = [];
    foreach (q("SELECT conversation_id, user_id FROM chat_members WHERE conversation_id IN ($ids) ORDER BY joined_at, user_id")->fetchAll() as $r) {
        $members[(int) $r['conversation_id']][] = (int) $r['user_id'];
    }
    $last = [];
    foreach (q("SELECT m.* FROM chat_messages m JOIN (SELECT MAX(id) AS id FROM chat_messages WHERE conversation_id IN ($ids) GROUP BY conversation_id) x ON x.id = m.id")->fetchAll() as $r) {
        $last[(int) $r['conversation_id']] = $r;
    }
    $unread = [];
    foreach (q("SELECT msg.conversation_id, COUNT(*) AS n FROM chat_messages msg
                JOIN chat_members m ON m.conversation_id = msg.conversation_id AND m.user_id = ?
                WHERE msg.conversation_id IN ($ids) AND msg.id > m.last_read_id AND msg.sender_id IS NOT NULL AND msg.sender_id <> ? AND msg.deleted_at IS NULL
                GROUP BY msg.conversation_id", [$me, $me])->fetchAll() as $r) {
        $unread[(int) $r['conversation_id']] = (int) $r['n'];
    }
    $list = [];
    foreach ($convs as $c) {
        $id = (int) $c['id'];
        $people = array_values(array_filter($members[$id] ?? [], function ($u) use ($me) { return $u !== $me; }));
        $isGroup = (bool) $c['is_group'];
        $other = !$isGroup && $people ? $people[0] : null;
        $person = $other ? message_person($other) : null;
        $l = $last[$id] ?? null;
        $preview = '';
        if ($l) {
            $text = trim(preg_replace('/\s+/u', ' ', (string) $l['body']));
            if ($text === '' && !empty($l['gif_url'])) $text = 'GIF';
            if ($text === '' && $l['attachment_name']) $text = (message_file_kind((string) $l['attachment_type'], (string) $l['attachment_name']) === 'image' ? '📷 Photo' : '📎 ' . $l['attachment_name']);
            $who = $l['sender_id'] === null ? '' : ((int) $l['sender_id'] === $me ? 'You: ' : ($isGroup ? explode(' ', message_person((int) $l['sender_id'])['name'])[0] . ': ' : ''));
            $preview = $who . mb_strimwidth($text, 0, 90, '…');
            if (!empty($l['deleted_at'])) $preview = ((int) $l['sender_id'] === $me ? 'You' : explode(' ', message_person((int) $l['sender_id'])['name'])[0]) . ' deleted a message';
        }
        $list[] = [
            'id' => $id, 'isGroup' => $isGroup,
            'title' => $isGroup ? (string) $c['name'] : ($person['name'] ?? 'Former user'),
            'subtitle' => $isGroup ? (count($people) + 1) . ' members' : ($person['role'] ?? ''),
            'otherId' => $other, 'memberIds' => $members[$id] ?? [], 'photo' => $person['photo'] ?? null,
            'preview' => $preview,
            'at' => $l ? (new DateTimeImmutable($l['created_at']))->format('c') : (new DateTimeImmutable($c['created_at']))->format('c'),
            'when' => $l ? message_when($l['created_at']) : '',
            'unread' => $unread[$id] ?? 0,
        ];
    }
    return $list;
}

function chat_unread_total(int $me): int
{
    ensure_chat();
    return (int) q('SELECT COUNT(*) FROM chat_messages msg JOIN chat_members m ON m.conversation_id = msg.conversation_id AND m.user_id = ?
                    WHERE msg.id > m.last_read_id AND msg.sender_id IS NOT NULL AND msg.sender_id <> ? AND msg.deleted_at IS NULL', [$me, $me])->fetchColumn();
}

/* The open conversation: members (with online status and how far they've read), typing, and messages. */
function chat_detail(int $me, int $conversationId, int $afterId, int $reactionsFrom = 0): ?array
{
    $c = chat_conversation_for($me, $conversationId);
    if (!$c) return null;
    $members = q('SELECT user_id, last_read_id FROM chat_members WHERE conversation_id = ? ORDER BY joined_at, user_id', [$conversationId])->fetchAll();
    $presence = chat_presence(array_map(function ($m) { return (int) $m['user_id']; }, $members));
    $people = [];
    foreach ($members as $m) {
        $id = (int) $m['user_id'];
        $p = message_person($id);
        $people[] = ['id' => $id, 'name' => $p['name'], 'role' => $p['role'], 'photo' => $p['photo'], 'me' => $id === $me, 'lastRead' => (int) $m['last_read_id']] + $presence[$id];
    }
    return [
        'id' => (int) $c['id'], 'isGroup' => (bool) $c['is_group'], 'name' => (string) $c['name'],
        'members' => $people, 'typing' => chat_typing($conversationId, $me),
        'messages' => chat_messages($me, $conversationId, $afterId),
        // Reactions on the messages on screen (from the oldest one shown), so changes appear live.
        'reactions' => (object) chat_reactions($me, $conversationId, $reactionsFrom),
        // Edited or deleted messages among those on screen, so other people see the change live.
        'changed' => (object) chat_changed_messages($me, $conversationId, $reactionsFrom),
    ];
}

/* A chat file, only for members of its conversation. */
function chat_attachment_for(array $user, int $messageId): ?array
{
    ensure_chat();
    $m = q('SELECT conversation_id, attachment_path, attachment_name, attachment_type FROM chat_messages WHERE id = ? AND attachment_path IS NOT NULL', [$messageId])->fetch();
    if (!$m || !chat_conversation_for((int) $user['id'], (int) $m['conversation_id'])) return null;
    $path = chat_storage_dir() . '/' . basename($m['attachment_path']);
    if (!is_file($path)) return null;
    return ['bytes' => (string) file_get_contents($path), 'name' => $m['attachment_name'], 'type' => $m['attachment_type']];
}

/* ---- index.php's "messenger-api": JSON for assets/js/messenger.js ---- */

/* GET  ?op=poll&c=ID&after=LASTID[&seen=1]  → list, unread total, and the open chat's news
   GET  ?op=older&c=ID&before=ID            → earlier messages
   POST op=send (c, body, attachment, gif, replyTo) | edit (id, body) | delete (id) | react (id, emoji) | typing (c, on) | start (with) | group (name, members[]) |
        add (c, members[]) | rename (c, name) | leave (c)                (header X-CSRF-Token) */
function chat_api(array $user, string $op, array $in, bool $isPost): array
{
    $me = (int) $user['id'];
    ensure_chat();
    if (!$isPost) {
        if ($op === 'gifs') return chat_gif_search((string) ($in['q'] ?? ''));
        if ($op === 'older') {
            $c = int_in($in, 'c');
            if (!chat_conversation_for($me, $c)) fail('This chat was not found.', 404);
            return ['messages' => chat_messages($me, $c, 0, int_in($in, 'before'))];
        }
        // poll
        chat_touch($me);
        $active = null;
        $c = (int) ($in['c'] ?? 0);
        if ($c) {
            $active = chat_detail($me, $c, max(0, (int) ($in['after'] ?? 0)), max(0, (int) ($in['from'] ?? 0)));
            // The chat is on screen: everything in it is now read.
            if ($active && !empty($in['seen'])) {
                chat_mark_read($me, $c, (int) q('SELECT COALESCE(MAX(id), 0) FROM chat_messages WHERE conversation_id = ?', [$c])->fetchColumn());
            }
        }
        $list = chat_list($me);
        $others = array_values(array_unique(array_filter(array_column($list, 'otherId'))));
        return ['conversations' => $list, 'presence' => (object) chat_presence($others), 'unread' => chat_unread_total($me), 'active' => $active];
    }
    switch ($op) {
        case 'send':
            return chat_send($me, int_in($in, 'c'), (string) ($in['body'] ?? ''), chat_upload($_FILES['attachment'] ?? []), (string) ($in['gif'] ?? ''), max(0, (int) ($in['replyTo'] ?? 0)));
        case 'react':
            return chat_react($me, int_in($in, 'id'), (string) ($in['emoji'] ?? ''));
        case 'edit':
            return chat_edit($me, int_in($in, 'id'), (string) ($in['body'] ?? ''));
        case 'delete':
            return chat_delete($me, int_in($in, 'id'));
        case 'typing':
            if (chat_conversation_for($me, int_in($in, 'c'))) chat_set_typing($me, int_in($in, 'c'), !empty($in['on']));
            return ['ok' => true];
        case 'start':
            return ['id' => chat_start_direct($me, int_in($in, 'with'))];
        case 'group':
            return ['id' => chat_create_group($me, $in)];
        case 'add':
            return ['added' => chat_add_members($me, int_in($in, 'c'), $in['members'] ?? [])];
        case 'rename':
            chat_rename($me, int_in($in, 'c'), $in);
            return ['ok' => true];
        case 'leave':
            chat_leave($me, int_in($in, 'c'));
            return ['ok' => true];
    }
    fail('Unknown chat request.', 400);
    return [];
}
