<?php
$notifications = [];
if ($notice !== '') $notifications[] = ['success', 'Success', 'check', $notice];
if ($error !== '') $notifications[] = [$errorLevel, $errorLevel === 'error' ? 'Error' : 'Action failed', 'x', $error];
?>
<div class="toasts web-notifications" id="action-notifications">
    <?php foreach ($notifications as [$level, $label, $glyph, $message]): ?>
        <div class="toast web-toast <?= h($level) ?>" role="<?= $level === 'success' ? 'status' : 'alert' ?>">
            <?= icon($glyph) ?>
            <div><strong><?= h($label) ?></strong><div><?= h($message) ?></div></div>
            <button type="button" class="web-toast-dismiss" aria-label="Close notification" title="Close"><?= icon('x', 14) ?></button>
        </div>
    <?php endforeach; ?>
</div>
<script>
    (() => {
        const notifications = document.getElementById('action-notifications');
        notifications.hidden = true;
        // The close button removes a notice at once; the rest close by themselves after 2 seconds.
        notifications.addEventListener('click', (event) => {
            const close = event.target.closest('.web-toast-dismiss');
            if (!close) return;
            close.closest('.web-toast').remove();
            if (!notifications.querySelector('.web-toast')) notifications.remove();
        });
        window.addEventListener('pageshow', () => {
            notifications.hidden = false;
            window.setTimeout(() => notifications.remove(), 2000);
        }, { once: true });
    })();
</script>
