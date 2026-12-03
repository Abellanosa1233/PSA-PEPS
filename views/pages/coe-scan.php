<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Attach signed COE</title>
    <link rel="stylesheet" href="<?= h(versioned_asset('assets/css/app.css')) ?>">
    <link rel="stylesheet" href="<?= h(versioned_asset('assets/css/php.css')) ?>">
</head>
<body>
<main class="auth web-auth">
    <section class="auth-card">
        <h1>Attach signed COE</h1>
        <?php web_message($error, $success ? 'Attached. Review and send the PDF from the desktop.' : ''); ?>
        <?php if ($pair && $verified): ?>
            <p>Request for <strong><?= h($pair['employee_name']) ?></strong>.</p>
            <form method="post" enctype="multipart/form-data" class="web-fields" data-coe-phone-upload
                  data-max-megabytes="<?= COE_PDF_MAX_MB ?>">
                <?php hidden_inputs(['_token' => $csrf]); ?>
                <label class="field"><span>Take a photo of one signed page</span>
                    <input class="input" type="file" name="cameraPhoto" accept="image/jpeg" capture="environment">
                </label>
                <p class="hint">JPG up to <?= COE_PDF_MAX_MB ?> MB.</p>
                <button class="btn primary" type="submit">Attach to request</button>
                <p role="status" data-coe-upload-status></p>
            </form>
            <script src="<?= h(versioned_asset('assets/js/coe-phone-upload.js')) ?>" defer></script>
        <?php elseif ($pair): ?>
            <p>Sign in with the same staff account you’re using on the desktop.</p>
            <form method="post" class="web-fields">
                <?php hidden_inputs(['_token' => $csrf]); ?>
                <?php field('username', 'Username', '', 'text', true, '', ['autocomplete' => 'username']); ?>
                <?php field('password', 'Password', '', 'password', true, '', ['autocomplete' => 'current-password']); ?>
                <button class="btn primary" type="submit">Sign in to attach</button>
            </form>
        <?php endif; ?>
    </section>
</main>
</body>
</html>
