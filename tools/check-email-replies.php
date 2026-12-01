<?php
declare(strict_types=1);

/* Brings email replies to system messages into PSA HRMS (see api/lib/messages.php).
   Pages already do this every 2 minutes whenever someone visits the site; run this on a schedule so
   replies also arrive when nobody visits, e.g. every 5 minutes:
     - Windows (XAMPP): Task Scheduler › Create Basic Task › Start a program:
         C:\xampp\php\php.exe  with argument  C:\xampp\htdocs\PSA-PEPS\tools\check-email-replies.php
     - Linux hosting with cron:  php /path/to/PSA-PEPS/tools/check-email-replies.php
   Command line only: the tools folder is closed to the web (tools/.htaccess). */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}
require __DIR__ . '/../api/lib/bootstrap.php';
require __DIR__ . '/../api/lib/actions.php';
require __DIR__ . '/../api/lib/special-orders.php';
require __DIR__ . '/../api/lib/messages.php';

try {
    $summary = message_fetch_email_replies();
    echo date('Y-m-d H:i:s') . ' checked ' . $summary['checked'] . ', added ' . $summary['added']
        . ($summary['skipped'] ? ', skipped: ' . implode('; ', $summary['skipped']) : '')
        . (isset($summary['note']) ? ' (' . $summary['note'] . ')' : '') . PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR, date('Y-m-d H:i:s') . ' failed: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
