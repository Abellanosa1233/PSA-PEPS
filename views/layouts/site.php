<!doctype html>
<html lang="en" data-theme="<?= h($theme) ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= h($user ? $pages[$page] : $screen) ?> · HRMS</title>
    <link rel="icon" type="image/svg+xml" href="<?= h(versioned_asset('assets/psa-logo.svg')) ?>">
    <link rel="stylesheet" href="<?= h(versioned_asset('assets/css/app.css')) ?>">
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&amp;display=swap">
    <link rel="stylesheet" href="<?= h(versioned_asset('assets/css/php.css')) ?>">
    <script>
        try {
            if (localStorage.getItem('hrms-sidebar-collapsed') === '1') {
                document.documentElement.classList.add('sidebar-collapsed');
            }
        } catch (_) {}
    </script>
</head>
<body<?= $page === 'special-order-edit' ? ' class="so-editor-page"' : '' ?>>
<div class="page-loader" id="page-loader" role="status" aria-label="Loading page" hidden>
    <div class="page-loader-seal">
        <img src="assets/psa-logo.svg" width="64" height="64" alt="">
    </div>
</div>
<script>
    var navigationEntries = performance.getEntriesByType && performance.getEntriesByType('navigation');
    if (navigationEntries && navigationEntries[0] && navigationEntries[0].type === 'reload') {
        var pageLoader = document.getElementById('page-loader');
        pageLoader.hidden = false;
        window.addEventListener('pageshow', function () { pageLoader.hidden = true; }, { once: true });
    }
</script>
<?php if (!empty($sessionReplaced)): ?>
    <noscript><p role="alert">This account was signed in on another device. <a href="<?= h(page_url('overview')) ?>">Return to sign-in</a></p></noscript>
<?php elseif (!$user): ?>
    <main class="auth web-auth<?= $screen === 'Sign in' ? ' web-auth-signin' : '' ?>">
        <button class="btn desktop-full-screen desktop-full-screen-auth" type="button" hidden>Full screen</button>
        <section class="auth-card<?= $screen === 'Sign in' ? ' auth-card-signin' : '' ?>">
            <a class="brand" href="<?= h(page_url('overview')) ?>"><img class="brand-logo" src="assets/psa-logo.svg" alt="Philippine Statistics Authority seal"><span class="brand-copy"><strong>HRMS</strong><small>Human Resource Management System</small></span></a>
            <h1><?= h($screen) ?></h1>
            <?php web_message($errorField ? '' : $error, ''); ?>
            <?php if ($screen === 'Install HRMS'): ?>
                <p>Create the database tables before setting up your administrator account.</p>
                <?php post_form('install'); ?>
                <?php if (setup_key_required()) field('setupKey', 'Setup key', '', 'password'); ?>
                <?php end_form('Install'); ?>
            <?php else: ?>
                <?php post_form($screen === 'Sign in' ? 'login' : 'setup'); ?>
                <?php if ($screen !== 'Sign in') field('name', 'Full name'); ?>
                <?php if ($screen !== 'Sign in' && setup_key_required()) field('setupKey', 'Setup key', '', 'password'); ?>
                <?php if ($screen === 'Sign in'): ?>
                    <?php
                        field('username', 'Username', $formError['values']['username'] ?? '', 'text', true, $errorField === 'username' ? $error : '');
                        field('password', 'Password', '', 'password', true, $errorField === 'password' ? $error : '', ['passwordToggle' => true]);
                    ?>
                <?php else: ?>
                    <?php field('username', 'Username'); field('password', 'Password', '', 'password'); ?>
                <?php endif; ?>
                <?php end_form($screen); ?>
            <?php endif; ?>
            <?php if ($screen === 'Sign in' && ($lanOrigin = lan_origin()) !== ''): // only on the computer that runs the system
                $lanUrl = $lanOrigin . rtrim(dirname($_SERVER['SCRIPT_NAME']), '/\\') . '/'; ?>
                <details class="auth-phone">
                    <summary>Open on a phone</summary>
                    <p>Connect the phone to the same Wi-Fi as this computer, then scan the code or type the address.</p>
                    <img src="<?= h(coe_scan_qr($lanUrl)) ?>" width="180" height="180" alt="QR code for <?= h($lanUrl) ?>">
                    <strong><?= h($lanUrl) ?></strong>
                </details>
            <?php endif; ?>
        </section>
    </main>
    <?php if ($screen === 'Sign in'): ?>
        <script>
            (function () {
                var form = document.querySelector('.web-auth-signin form');
                var username = form && form.elements.namedItem('username');
                var password = form && form.elements.namedItem('password');
                var button = form && form.querySelector('[data-password-toggle]');
                if (!form || !username || !password) return;
                form.noValidate = true;

                function validate(input) {
                    var value = input === username ? input.value.trim() : input.value;
                    var message = '';
                    if (input === username) {
                        if (!value) message = 'Please enter your username.';
                        else if (!/^[a-z0-9._-]{3,60}$/i.test(value)) {
                            message = 'Username must be 3–60 characters and may contain only letters, numbers, periods, hyphens, and underscores.';
                        }
                    } else if (!value) {
                        message = 'Please enter your password.';
                    }

                    var field = input.closest('.field');
                    var error = field.querySelector('.field-error');
                    if (message && !error) {
                        error = document.createElement('span');
                        error.className = 'field-error';
                        error.id = 'field-error-' + input.name;
                        field.appendChild(error);
                    }
                    if (error) {
                        error.textContent = message;
                        error.hidden = !message;
                    }
                    if (message) {
                        input.setAttribute('aria-invalid', 'true');
                        input.setAttribute('aria-describedby', error.id);
                    } else {
                        input.removeAttribute('aria-invalid');
                        input.removeAttribute('aria-describedby');
                    }
                    return !message;
                }

                form.addEventListener('submit', function (event) {
                    var usernameValid = validate(username);
                    var passwordValid = validate(password);
                    if (!usernameValid || !passwordValid) {
                        event.preventDefault();
                        (usernameValid ? password : username).focus();
                    }
                });
                form.addEventListener('input', function (event) {
                    if ((event.target === username || event.target === password)
                            && event.target.hasAttribute('aria-invalid')) {
                        validate(event.target);
                    }
                });
                if (button) button.addEventListener('click', function () {
                    var visible = password.type === 'password';
                    password.type = visible ? 'text' : 'password';
                    button.setAttribute('aria-pressed', String(visible));
                    button.setAttribute('aria-label', visible ? 'Hide password' : 'Show password');
                    button.title = visible ? 'Hide password' : 'Show password';
                });
            }());
        </script>
    <?php endif; ?>
<?php else:
    $navIcons = [
        'overview' => 'grid', 'pds' => 'userCheck', 'attendance' => 'clock', 'time-off' => 'calendar',
        'coe-requests' => 'file', 'special-orders' => 'file', 'recruitment' => 'briefcase', 'reports' => 'chart',
    ];
    $isAdmin = is_admin($user);
    $documentRole = $isAdmin && is_document_role($user); // Secretary / Temporary access: COE and SO pages only
    if ($documentRole) $navIcons = array_intersect_key($navIcons, array_flip(DOCUMENT_ROLE_PAGES));
    // The bell's list and the sidebar's request counts (views/partials/notification-bell.php).
    $bell = notification_data($state, $user);
    extract($bell);
    $homePage = 'overview';
    $settings = $state['settings'] ?? [];
    $signOutReturn = page_url($page, $query);
    $showSignOut = ($_GET['confirmSignOut'] ?? '') === '1';
?>
    <div class="app web-app<?= !$isAdmin && in_array($page, ['overview', 'my-time-off', 'my-profile', 'coe-requests'], true) ? ' employee-dashboard-shell' : '' ?>">
        <aside class="sidebar" id="web-sidebar" aria-label="Main navigation">
            <button class="sidebar-toggle" id="web-sidebar-toggle" type="button" aria-controls="web-sidebar" aria-expanded="true" aria-label="Collapse sidebar" title="Collapse sidebar"><?= icon('chevLeft', 16) ?></button>
            <a class="brand sidebar-brand" href="<?= h(page_url($homePage)) ?>" title="Human Resource Management System">
                <img src="assets/psa-logo.svg" width="40" height="40" alt="Philippine Statistics Authority">
                <span class="brand-copy"><strong>HRMS</strong><small>Human Resource Management System</small></span>
            </a>
            <div>
                <div class="side-label">Workspace</div>
                <a class="ws-switch" href="<?= h(page_url($isAdmin ? 'preferences' : 'my-profile')) ?>">
                    <div><strong><?= h($settings['company'] ?? 'HRMS') ?></strong><?php if ($isAdmin): ?><span><?= h($settings['workspace'] ?? 'Workspace') ?></span><?php endif; ?></div>
                    <?= icon('chevDown', 14) ?>
                </a>
                <?php if (!empty($user['staffRole'])): // someone with a role: their own records, or the HR screens for their role ?>
                <div class="workspace-toggle" role="group" aria-label="Workspace">
                    <?php foreach (['hr' => ['HR', 'users'], 'self' => ['Personal', 'user']] as $to => [$label, $toggleIcon]): $current = $user['workspace'] === $to; ?>
                    <form method="post"><?php hidden_inputs(['_action' => 'workspace.switch', '_token' => $_SESSION['web_csrf'] ?? '', 'to' => $to]); ?>
                        <button type="submit" class="<?= $current ? 'active' : '' ?>"<?= $current ? ' aria-pressed="true" disabled' : ' aria-pressed="false"' ?> title="<?= h($to === 'hr' ? 'HR screens for your role: ' . STAFF_ROLE_LABELS[$user['staffRole']] : 'Your own attendance, time off, COE and Special Orders') ?>"><?= icon($toggleIcon, 14) ?><span><?= h($label) ?></span></button>
                    </form>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
            </div>
            <?php if (!$isAdmin) $navIcons = ['overview' => 'grid', 'my-time-off' => 'calendar', 'my-coe' => 'file', 'special-orders' => 'file', 'my-attendance' => 'clock', 'my-profile' => 'user']; // their PDS is on My profile ?>
            <?php $navIcons['work-calendar'] = 'calendar'; ?>
            <?php $unreadMessages = message_unread_count((int) $user['id']); $unreadChats = chat_unread_total((int) $user['id']); ?>
            <div>
                <div class="side-label"><?= $isAdmin ? 'Manage' : 'My workspace' ?></div>
                <nav class="nav">
                    <?php foreach ($navIcons as $key => $navIcon): ?>
                        <a href="<?= h(page_url($key)) ?>" title="<?= h($pages[$key]) ?>"<?= $key === $page || ($key === 'my-time-off' && $page === 'request-leave') || ($key === 'special-orders' && in_array($page, ['special-order-edit', 'special-order-request'], true)) || ($key === 'coe-requests' && $page === 'coe-certificate') || ($key === 'my-coe' && in_array($page, ['coe-requests', 'coe-certificate'], true)) || ($key === 'messages' && $page === 'message') || ($key === 'my-profile' && in_array($page, ['pds', 'record-change'], true)) || ($key === 'pds' && $page === 'record-change') || (in_array($key, ['attendance', 'my-attendance'], true) && $page === 'attendance-calendar') ? ' class="active" aria-current="page"' : '' ?>>
                            <?= icon($navIcon) ?><span><?= h($pages[$key]) ?></span>
                            <?php $navCount = $key === $reviewPage ? $pendingCount - count($pendingCorrections) : ($key === 'attendance' ? count($pendingCorrections) : ($key === 'special-orders' ? $openSpecialOrders : ($key === 'coe-requests' ? $openCoeRequests : ($key === 'messages' ? $unreadMessages : ($key === 'messenger' ? $unreadChats : ($key === 'hr-requests' ? $hrWaiting : 0)))))); if ($navCount): ?><span class="count" data-nav-count="<?= h($key) ?>"><?= $navCount ?></span><?php endif; ?>
                        </a>
                    <?php endforeach; ?>
                </nav>
            </div>
            <div class="side-spacer"></div>
            <?php if (!$isAdmin): // Employees can reach HR from the sidebar. ?>
            <div class="help-card">
                <strong>Need a hand?</strong>
                <p>Your HR team is here to help.</p>
                <?php $hrReplies = count(array_filter($myUpdates, function ($u) { return ($u['icon'] ?? '') === 'inbox'; })); ?>
                <a href="<?= h(page_url('contact-hr')) ?>"<?= $page === 'contact-hr' ? ' aria-current="page"' : '' ?>>Contact HR<?php if ($hrReplies): ?><span class="count" title="New replies from HR"><?= $hrReplies ?></span><?php endif; ?> <?= icon('arrowRight', 15) ?></a>
            </div>
            <?php endif; ?>
        </aside>
        <div class="scrim" id="web-nav-scrim"></div>
        <div class="main">
            <header class="topbar">
                <button class="icon-btn menu-btn" id="web-menu-btn" type="button" aria-label="Open navigation"><?= icon('menu', 18) ?></button>
                <nav class="crumbs" aria-label="Breadcrumb"><?php $crumbs = web_breadcrumbs($page, $pages, $state, $isAdmin); foreach ($crumbs as $i => [$crumbLabel, $crumbUrl]): ?><?php if ($i): ?><?= icon('chevRight', 13) ?><?php endif; ?><?php if ($i === count($crumbs) - 1): ?><strong aria-current="page"><?= h($crumbLabel) ?></strong><?php elseif ($crumbUrl !== null): ?><a href="<?= h($crumbUrl) ?>"><?= h($crumbLabel) ?></a><?php else: ?><span><?= h($crumbLabel) ?></span><?php endif; ?><?php endforeach; ?></nav>
                <div class="top-actions">
                    <button class="btn desktop-full-screen" type="button" hidden>Full screen</button>
                    <?php page_guide_button($page, $user); ?>
                    <details class="popover-wrap web-tools-wrap">
                        <?php $toolsCount = $unreadMessages + $unreadChats + ($isAdmin ? $hrWaiting : $hrReplied); ?>
                        <summary class="icon-btn web-tools" aria-label="Mail, chat and administration tools<?= $toolsCount ? ', ' . $toolsCount . ' new' : '' ?>" aria-haspopup="true" data-tools-label="Mail, chat and administration tools">
                            <?= icon('grid') ?>
                            <span class="icon-count" data-tools-count aria-hidden="true"<?= $toolsCount ? '' : ' hidden' ?>><?= $toolsCount > 99 ? '99+' : $toolsCount ?></span>
                        </summary>
                        <div class="popover menu utility-menu">
                            <div class="utility-menu-label">Communication</div>
                            <a class="<?= $page === 'messages' || $page === 'message' ? 'active' : '' ?>" href="<?= h(page_url('messages')) ?>">
                                <?= icon('mail') ?><span>Mail</span><?php if ($unreadMessages): ?><span class="count"><?= $unreadMessages ?></span><?php endif; ?>
                            </a>
                            <a class="<?= $page === 'messenger' ? 'active' : '' ?>" href="<?= h(page_url('messenger')) ?>">
                                <?= icon('chat') ?><span>Chat</span><?php if ($unreadChats): ?><span class="count"><?= $unreadChats ?></span><?php endif; ?>
                            </a>
                            <?php if (!$isAdmin): ?>
                            <a class="<?= $page === 'contact-hr' ? 'active' : '' ?>" href="<?= h(page_url('contact-hr')) ?>">
                                <?= icon('inbox') ?><span>Contact HR</span><?php if ($hrReplied): ?><span class="count" title="HR replied"><?= $hrReplied ?></span><?php endif; ?>
                            </a>
                            <?php endif; ?>
                            <?php if ($isAdmin && (has_full_hr_access($user) || can_view_system_log($user))): ?>
                                <hr>
                                <div class="utility-menu-label">Administration</div>
                                <?php if ($isAdmin && has_full_hr_access($user)): ?>
                                <a class="<?= $page === 'hr-requests' ? 'active' : '' ?>" href="<?= h(page_url('hr-requests')) ?>">
                                    <?= icon('inbox') ?><span>HR requests</span><?php if ($hrWaiting): ?><span class="count"><?= $hrWaiting ?></span><?php endif; ?>
                                </a>
                                <?php endif; ?>
                                <?php if (can_view_system_log($user)): ?>
                                <a class="<?= $page === 'system-log' ? 'active' : '' ?>" href="<?= h(page_url('system-log')) ?>">
                                    <?= icon('history') ?><span>System log</span>
                                </a>
                                <?php endif; ?>
                            <?php endif; ?>
                        </div>
                    </details>
                    <form method="post" id="web-theme-form">
                        <?php hidden_inputs(['_action' => 'theme', '_token' => $_SESSION['web_csrf']]); ?>
                        <?php /* Two plain buttons; CSS shows the right one, including for "System" theme on a dark device. */ ?>
                        <button type="submit" name="theme" value="light" class="icon-btn theme-to-light" aria-label="Switch to light mode" title="Switch to light mode"><?= icon('sun', 17) ?></button>
                        <button type="submit" name="theme" value="dark" class="icon-btn theme-to-dark" aria-label="Switch to dark mode" title="Switch to dark mode"><?= icon('moon', 17) ?></button>
                    </form>
                    <details class="popover-wrap web-notifications-wrap">
                        <?php notification_bell($bell); ?>
                    </details>
                    <details class="popover-wrap web-user">
                        <summary class="user-btn"><?= person_avatar($user['name'], '', $user['avatarUrl'] ?? null) ?><span class="who-text"><strong><?= h($user['name']) ?></strong><span><?= h($isAdmin ? ($staffLevel === 'admin' && empty($user['staffRole']) ? 'Administrator' : STAFF_ROLE_LABELS[$staffLevel]) . ' · ' . $user['role'] : $user['role'] . ' · ' . (!empty($user['staffRole']) ? STAFF_ROLE_LABELS[$user['staffRole']] . ' (personal view)' : 'Employee')) ?></span></span><?= icon('chevDown', 14) ?></summary>
                        <div class="popover menu">
                            <?php if ($isAdmin): ?><a href="<?= h(page_url('preferences')) ?>"><?= icon('settings') ?> Settings</a><?php endif; ?>
                            <?php // My profile for everyone with an employee record (an HR role opening it switches to My workspace); a bare admin account has none. ?>
                            <?php if (!$isAdmin || !empty($user['staffRole'])): ?><a href="<?= h(page_url('my-profile')) ?>"><?= icon('user') ?> My profile</a><?php endif; ?><hr>
                            <a id="open-sign-out" href="<?= h(page_url($page, ['confirmSignOut' => 1] + $query)) ?>" aria-haspopup="dialog"><?= icon('logOut') ?> Sign out</a>
                        </div>
                    </details>
                </div>
            </header>
            <main class="content">
                <?php if (!in_array($page, ['overview', 'attendance', 'time-off', 'reports', 'work-calendar', 'special-orders', 'special-order-edit', 'special-order-request', 'my-coe', 'messages', 'message', 'messenger', 'my-time-off', 'request-leave', 'my-attendance', 'my-profile', 'coe-requests', 'system-log', 'contact-hr', 'hr-requests', 'pds', 'attendance-calendar', 'record-change', 'preferences'], true) || !$state): ?>
                    <div class="page-head"><h1><?= h($pages[$page]) ?></h1></div>
                <?php endif; ?>
                <?php
                $hasEmployeeModal = $state && $page === 'pds' && $isAdmin
                    && ((int) ($_GET['id'] ?? 0) === 0 || !empty($_GET['edit']) || !empty($formError['employeeModal']));
                web_message($hasEmployeeModal && !empty($formError['employeeModal']) ? '' : $error, '');
                ?>
                <?php $passwordOnSettings = $isAdmin && empty($user['staffRole']); // only the built-in admin account changes its password in Settings ?>
                <?php if (!empty($user['mustChangePassword']) && $page !== ($passwordOnSettings ? 'preferences' : 'my-profile')): ?>
                    <div class="temp-password-banner" role="status" id="password-reminder">
                        <?= icon('settings', 16) ?>
                        <span><?= $passwordOnSettings ? 'Security reminder: replace the default administrator password.' : 'Security reminder: update your temporary password.' ?></span>
                        <a class="btn sm primary" href="<?= h($passwordOnSettings ? page_url('preferences') : page_url('my-profile', ['changePassword' => 1])) ?>">Update password</a>
                        <button class="temp-password-dismiss" type="button" data-dismiss-password-reminder aria-label="Dismiss password reminder"><?= icon('x', 15) ?></button>
                    </div>
                <?php endif; ?>
                <?php if ($state) require __DIR__ . '/../pages/' . ($page === 'preferences' ? 'settings' : ($page === 'overview' && !$isAdmin ? 'my-overview' : $page)) . '.php'; ?>
                <?php if ($hasEmployeeModal) add_employee_modal($state, $page, $formError); ?>
            </main>
        </div>
    </div>
    <dialog id="sign-out-dialog" class="modal sign-out-dialog" aria-labelledby="sign-out-title" aria-describedby="sign-out-description"<?= $showSignOut ? ' open' : '' ?>>
        <form method="post" action="<?= h($signOutReturn) ?>">
            <?php hidden_inputs(['_action' => 'logout', '_token' => $_SESSION['web_csrf']]); ?>
            <div class="modal-head"><h2 id="sign-out-title">Sign out?</h2></div>
            <div class="modal-body"><p id="sign-out-description">Are you sure you want to sign out?</p></div>
            <div class="modal-foot">
                <a class="btn" id="cancel-sign-out" href="<?= h($signOutReturn) ?>" autofocus>Cancel</a>
                <button class="btn primary" type="submit"><?= icon('logOut') ?> Sign out</button>
            </div>
        </form>
    </dialog>
    <?php if (!empty($formError['shared'])): ?>
        <div id="shared-form-feedback" hidden data-feedback="<?= html_json($formError['shared']) ?>"></div>
    <?php endif; ?>
    <script>
        (function () {
            var wrap = document.querySelector('.web-notifications-wrap');
            var bell = function () { return document.getElementById('notification-bell'); }; // replaced by the live check
            var passwordReminder = document.getElementById('password-reminder');
            var dismissPasswordReminder = document.querySelector('[data-dismiss-password-reminder]');
            if (passwordReminder && dismissPasswordReminder) {
                try { if (localStorage.getItem('passwordReminderDismissed') === '1') passwordReminder.hidden = true; } catch (error) {}
                dismissPasswordReminder.addEventListener('click', function () {
                    passwordReminder.hidden = true;
                    try { localStorage.setItem('passwordReminderDismissed', '1'); } catch (error) {}
                });
            }
            if (!wrap || !bell()) return;
            wrap.addEventListener('toggle', function () { bell().setAttribute('aria-expanded', wrap.open ? 'true' : 'false'); });
            document.addEventListener('click', function (event) { if (wrap.open && !wrap.contains(event.target)) wrap.open = false; });
            document.addEventListener('keydown', function (event) {
                if (event.key === 'Escape' && wrap.open) { wrap.open = false; bell().focus(); }
            });
        }());
    </script>
    <script src="<?= h(versioned_asset('assets/js/form-dialog.js')) ?>" defer></script>
    <script src="<?= h(versioned_asset('assets/js/import-panels.js')) ?>" defer></script>
    <script src="<?= h(versioned_asset('assets/js/page-guide.js')) ?>" defer></script>
    <?php if (in_array($page, ['my-profile', 'preferences'], true)): ?><script src="<?= h(versioned_asset('assets/js/photo-crop.js')) ?>" defer></script><?php endif; ?>
    <script src="<?= h(versioned_asset('assets/js/messages-live.js')) ?>" defer></script>
    <script src="<?= h(versioned_asset('assets/js/live-search.js')) ?>" defer></script>
    <?php if (in_array($page, ['recruitment', 'pds', 'preferences'], true)): ?>
        <script src="<?= h(versioned_asset('assets/js/employee-position.js')) ?>" defer></script>
        <script src="<?= h(versioned_asset('assets/js/system-access.js')) ?>" defer></script>
    <?php endif; ?>
<?php endif; ?>
<?php if ($user || !empty($sessionReplaced)): ?>
    <dialog id="session-replaced-dialog" class="modal sign-out-dialog"
        aria-labelledby="session-replaced-title" aria-describedby="session-replaced-description"
        data-sign-in="<?= h(page_url('overview', ['sessionEnded' => 1])) ?>"<?= !empty($sessionReplaced) ? ' data-replaced' : '' ?>>
        <div class="modal-head"><h2 id="session-replaced-title">Signed in on another device</h2></div>
        <div class="modal-body"><p id="session-replaced-description">This account was signed in on another device. This device will return to sign-in in 3 seconds.</p></div>
    </dialog>
    <script src="<?= h(versioned_asset('assets/js/session-status.js')) ?>" defer></script>
<?php endif; ?>
<?php if ($error !== '' || $notice !== '') require __DIR__ . '/../partials/notifications.php'; ?>
<?php if ($user): ?>
<script>
    (function () {
        var app = document.querySelector('.web-app');
        var toggle = document.getElementById('web-sidebar-toggle');
        var menu = document.getElementById('web-menu-btn');
        var scrim = document.getElementById('web-nav-scrim');
        var signOutDialog = document.getElementById('sign-out-dialog');
        var openSignOut = document.getElementById('open-sign-out');
        var cancelSignOut = document.getElementById('cancel-sign-out');
        if (openSignOut && signOutDialog && typeof signOutDialog.showModal === 'function' && !signOutDialog.open) {
            openSignOut.addEventListener('click', function (event) {
                if (event.altKey || event.ctrlKey || event.metaKey || event.shiftKey) return;
                event.preventDefault();
                signOutDialog.showModal();
            });
            cancelSignOut.addEventListener('click', function (event) {
                if (event.altKey || event.ctrlKey || event.metaKey || event.shiftKey) return;
                event.preventDefault();
                signOutDialog.close();
            });
        }
        function updateToggle() {
            if (!toggle) return;
            var collapsed = document.documentElement.classList.contains('sidebar-collapsed');
            toggle.setAttribute('aria-expanded', String(!collapsed));
            toggle.setAttribute('aria-label', collapsed ? 'Expand sidebar' : 'Collapse sidebar');
            toggle.setAttribute('title', collapsed ? 'Expand sidebar' : 'Collapse sidebar');
            toggle.innerHTML = collapsed ? <?= json_encode(icon('chevRight', 16)) ?> : <?= json_encode(icon('chevLeft', 16)) ?>;
        }
        if (toggle) toggle.addEventListener('click', function () {
            document.documentElement.classList.toggle('sidebar-collapsed');
            try { localStorage.setItem('hrms-sidebar-collapsed', document.documentElement.classList.contains('sidebar-collapsed') ? '1' : '0'); } catch (_) {}
            updateToggle();
        });
        if (menu && app) menu.addEventListener('click', function () { app.classList.add('nav-open'); });
        if (scrim && app) scrim.addEventListener('click', function () { app.classList.remove('nav-open'); });
        if (app) app.querySelectorAll('.sidebar a').forEach(function (link) {
            link.addEventListener('click', function () { app.classList.remove('nav-open'); });
        });
        updateToggle();

        // A sidebar taller than the window scrolls up with the page only until its last link shows, then stays put.
        var sidebar = app && app.querySelector('.sidebar');
        function fitSidebar() {
            if (!sidebar) return;
            sidebar.style.setProperty('--sidebar-top', Math.min(0, window.innerHeight - sidebar.offsetHeight) + 'px');
        }
        fitSidebar();
        window.addEventListener('resize', fitSidebar);
        if (toggle) toggle.addEventListener('click', function () { window.requestAnimationFrame(fitSidebar); });
    }());
</script>
<?php endif; ?>
<script src="<?= h(versioned_asset('assets/js/desktop-window.js')) ?>" defer></script>
<script src="<?= h(versioned_asset('assets/js/page-loader.js')) ?>" defer></script>
<script src="<?= h(versioned_asset('assets/js/attendance-clock.js')) ?>" defer></script>
</body>
</html>
