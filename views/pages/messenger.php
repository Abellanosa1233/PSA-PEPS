<?php
/* Chat: the instant messenger (separate from Mail). Chats on the left, the open chat on the right.
   Everything inside is drawn and kept live by assets/js/messenger.js, which talks to index.php's
   "messenger-api" (api/lib/chat.php). messenger?c=ID opens a chat; messenger?with=USERID opens (or starts) the
   one-to-one chat with that person. */
$meId = (int) $user['id'];
$contacts = array_values(array_map(function ($c) {
    return ['id' => $c['id'], 'name' => $c['name'], 'role' => $c['role'], 'isAdmin' => $c['isAdmin']]; // no emails
}, message_contacts($meId)));
$data = [
    'me' => $meId, 'meName' => $user['name'],
    'contacts' => $contacts,
    'active' => (int) ($_GET['c'] ?? 0),
    'with' => (int) ($_GET['with'] ?? 0),
    'maxMb' => MESSAGE_ATTACHMENT_MAX_MB,
    'reactions' => CHAT_REACTIONS,
];
?>
<div class="chat-app" id="chat-app" data-api="<?= h(page_url('messenger-api')) ?>" data-token="<?= h($_SESSION['web_csrf'] ?? '') ?>">
    <aside class="chat-side" aria-label="Chats">
        <div class="chat-side-head">
            <h1>Chat</h1>
            <div class="chat-side-actions">
                <button type="button" class="chat-icon-btn" data-open="chat-new-dialog" title="New chat" aria-label="New chat"><?= icon('edit', 18) ?></button>
                <button type="button" class="chat-icon-btn" data-open="chat-group-dialog" title="New group" aria-label="New group"><?= icon('users2', 18) ?></button>
            </div>
        </div>
        <label class="chat-search"><?= icon('search', 16) ?><input type="search" id="chat-filter" placeholder="Search chats" aria-label="Search chats"></label>
        <ul class="chat-list" id="chat-list" aria-live="polite"></ul>
    </aside>

    <section class="chat-main" id="chat-main" aria-label="Conversation">
        <div class="chat-empty" id="chat-empty">
            <span class="chat-empty-icon"><?= icon('chat', 34) ?></span>
            <strong>Chat with HR and your colleagues</strong>
            <p>Pick a chat on the left, or start one. Messages arrive instantly, and you can share photos and files.</p>
            <div class="chat-empty-actions">
                <button type="button" class="btn primary" data-open="chat-new-dialog"><?= icon('edit', 15) ?> New chat</button>
                <button type="button" class="btn" data-open="chat-group-dialog"><?= icon('users2', 15) ?> New group</button>
            </div>
        </div>

        <div class="chat-room" id="chat-room" hidden>
            <header class="chat-room-head">
                <button type="button" class="chat-icon-btn chat-back" id="chat-back" title="All chats" aria-label="All chats"><?= icon('arrowLeft', 18) ?></button>
                <span class="chat-room-avatar" id="chat-room-avatar"></span>
                <div class="chat-room-title">
                    <strong id="chat-room-name"></strong>
                    <span id="chat-room-status"></span>
                </div>
                <button type="button" class="chat-icon-btn" id="chat-members-btn" data-open="chat-members-dialog" title="Group members" aria-label="Group members" hidden><?= icon('users2', 18) ?></button>
            </header>
            <div class="chat-scroll" id="chat-scroll">
                <button type="button" class="chat-older" id="chat-older" hidden>Show earlier messages</button>
                <div class="chat-messages" id="chat-messages"></div>
            </div>
            <div class="chat-typing" id="chat-typing" aria-live="polite"></div>
            <form class="chat-composer" id="chat-composer" autocomplete="off">
                <div class="chat-reply-bar" id="chat-reply-bar" hidden>
                    <span class="chat-reply-bar-text"><strong id="chat-reply-name"></strong><span id="chat-reply-text"></span></span>
                    <button type="button" id="chat-reply-cancel" aria-label="Cancel reply" title="Cancel reply (Esc)"><?= icon('x', 14) ?></button>
                </div>
                <div class="chat-file-chip chat-edit-chip" id="chat-edit-chip" hidden>
                    <span class="chat-file-chip-icon"><?= icon('edit', 14) ?></span>
                    <span>Editing message</span>
                    <button type="button" id="chat-edit-cancel" aria-label="Cancel editing" title="Cancel editing (Esc)"><?= icon('x', 14) ?></button>
                </div>
                <div class="chat-file-chip" id="chat-file-chip" hidden>
                    <span class="chat-file-chip-icon"><?= icon('paperclip', 15) ?></span>
                    <span id="chat-file-name"></span>
                    <button type="button" id="chat-file-clear" aria-label="Remove file"><?= icon('x', 14) ?></button>
                </div>
                <div class="chat-panel chat-emoji-panel" id="chat-emoji-panel" hidden role="dialog" aria-label="Emoji">
                    <div class="chat-emoji-tabs" id="chat-emoji-tabs" role="tablist"></div>
                    <div class="chat-emoji-grid" id="chat-emoji-grid"></div>
                </div>
                <div class="chat-panel chat-gif-panel" id="chat-gif-panel" hidden role="dialog" aria-label="GIFs">
                    <label class="chat-search"><?= icon('search', 16) ?><input type="search" id="chat-gif-search" placeholder="Search GIFs" aria-label="Search GIFs"></label>
                    <div class="chat-gif-grid" id="chat-gif-grid"></div>
                    <div class="chat-gif-foot">
                        <label class="chat-gif-upload"><?= icon('paperclip', 14) ?> Send a GIF from your computer<input type="file" id="chat-gif-file" accept=".gif,image/gif"></label>
                        <span class="chat-giphy">Powered by GIPHY</span>
                    </div>
                </div>
                <div class="chat-composer-row">
                    <label class="chat-icon-btn chat-attach" title="Send a photo or file (PDF, JPG, PNG, GIF, Word or Excel, up to <?= MESSAGE_ATTACHMENT_MAX_MB ?> MB)">
                        <?= icon('paperclip', 19) ?>
                        <input type="file" id="chat-file" accept=".pdf,.jpg,.jpeg,.png,.gif,.docx,.doc,.xlsx,.xls" aria-label="Attach a photo or file">
                    </label>
                    <button type="button" class="chat-icon-btn chat-gif-btn" id="chat-gif-btn" title="GIFs" aria-label="GIFs" aria-expanded="false">GIF</button>
                    <textarea id="chat-input" rows="1" maxlength="5000" placeholder="Type a message" aria-label="Message"></textarea>
                    <button type="button" class="chat-icon-btn chat-emoji-btn" id="chat-emoji-btn" title="Emoji" aria-label="Emoji" aria-expanded="false">😊</button>
                    <button type="submit" class="chat-send" id="chat-send" title="Send (Enter)" aria-label="Send"><?= icon('send', 18) ?></button>
                </div>
            </form>
            <p class="chat-error" id="chat-error" role="alert" hidden></p>
        </div>
    </section>
</div>

<!-- Photos, GIFs and PDFs sent in the chat open here instead of in a new tab. -->
<dialog class="chat-viewer" id="chat-viewer" aria-labelledby="chat-viewer-name">
    <div class="chat-viewer-bar">
        <div class="chat-viewer-title"><strong id="chat-viewer-name"></strong><small id="chat-viewer-meta"></small></div>
        <div class="chat-viewer-actions">
            <a class="chat-viewer-btn" id="chat-viewer-download" href="#" download title="Download" aria-label="Download"><?= icon('download', 18) ?></a>
            <button type="button" class="chat-viewer-btn" id="chat-viewer-close" title="Close (Esc)" aria-label="Close"><?= icon('x', 20) ?></button>
        </div>
    </div>
    <div class="chat-viewer-stage" id="chat-viewer-stage"></div>
    <button type="button" class="chat-viewer-nav prev" id="chat-viewer-prev" title="Previous (←)" aria-label="Previous"><?= icon('chevLeft', 24) ?></button>
    <button type="button" class="chat-viewer-nav next" id="chat-viewer-next" title="Next (→)" aria-label="Next"><?= icon('chevRight', 24) ?></button>
</dialog>

<dialog class="modal sign-out-dialog chat-dialog" id="chat-new-dialog" aria-labelledby="chat-new-title">
    <div class="modal-head"><h2 id="chat-new-title">New chat</h2></div>
    <div class="modal-body">
        <label class="chat-search"><?= icon('search', 16) ?><input type="search" data-people-filter placeholder="Search people" aria-label="Search people"></label>
        <ul class="chat-people" data-people="start"></ul>
    </div>
    <div class="modal-foot"><form method="dialog"><button class="btn">Close</button></form></div>
</dialog>

<dialog class="modal sign-out-dialog chat-dialog" id="chat-group-dialog" aria-labelledby="chat-group-title">
    <form id="chat-group-form">
        <div class="modal-head"><h2 id="chat-group-title">New group</h2></div>
        <div class="modal-body">
            <label class="field"><span>Group name</span><input class="input" name="name" maxlength="80" required placeholder="e.g. CBMS field team"></label>
            <label class="chat-search"><?= icon('search', 16) ?><input type="search" data-people-filter placeholder="Search people" aria-label="Search people"></label>
            <ul class="chat-people" data-people="pick"></ul>
            <p class="chat-error" data-dialog-error hidden></p>
        </div>
        <div class="modal-foot">
            <button type="button" class="btn" data-close>Cancel</button>
            <button type="submit" class="btn primary">Create group</button>
        </div>
    </form>
</dialog>

<dialog class="modal sign-out-dialog chat-dialog" id="chat-members-dialog" aria-labelledby="chat-members-title">
    <div class="modal-head"><h2 id="chat-members-title">Group</h2></div>
    <div class="modal-body">
        <form id="chat-rename-form" class="chat-rename">
            <label class="field"><span>Group name</span><input class="input" name="name" maxlength="80" required></label>
            <button type="submit" class="btn">Rename</button>
        </form>
        <h3 class="chat-dialog-sub">Members</h3>
        <ul class="chat-people" id="chat-member-list"></ul>
        <details class="chat-add">
            <summary class="btn"><?= icon('plus', 15) ?> Add people</summary>
            <form id="chat-add-form">
                <label class="chat-search"><?= icon('search', 16) ?><input type="search" data-people-filter placeholder="Search people" aria-label="Search people"></label>
                <ul class="chat-people" data-people="add"></ul>
                <button type="submit" class="btn primary">Add to group</button>
            </form>
        </details>
        <p class="chat-error" data-dialog-error hidden></p>
    </div>
    <div class="modal-foot">
        <button type="button" class="btn danger" id="chat-leave">Leave group</button>
        <form method="dialog"><button class="btn">Close</button></form>
    </div>
</dialog>

<script type="application/json" id="chat-data"><?= json_encode($data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?></script>
<script src="<?= h(versioned_asset('assets/js/messenger.js')) ?>" defer></script>
