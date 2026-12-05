<?php // app/Views/layouts/supplier_layout.php
$__unreadNotifications = (new \App\Models\NotificationModel())->unreadCount('Supplier', session()->get('user_id'));
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <link rel="icon" href="/favicon.ico?v=4" sizes="32x32">
    <link rel="icon" href="/favicon.svg?v=4" type="image/svg+xml">
    <link rel="apple-touch-icon" href="/assets/img/favicon/apple-touch-icon.png?v=4">
    <meta name="apple-mobile-web-app-title" content="RfourL MS" />
    <link rel="manifest" href="/assets/img/favicon/site.webmanifest?v=4">
    <meta charset="UTF-8">
    <title><?= isset($title) ? esc($title) . ' | RfourL' : 'RfourL Military Supply' ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" integrity="sha384-QWTKZyjpPEjISv5WaRU9OFeRpok6YctnYmDr5pNlyT2bRjXh0JMhjY6hW+ALEwIH" crossorigin="anonymous" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" integrity="sha384-tViUnnbYAV00FLIhhi3v/dWt3Jxw4gZQcNoSCxCIFNJVCx7/D55/wXsrNIRANwdD" crossorigin="anonymous" rel="stylesheet">
    <?php // Poppins for the whole app: one shared import (400 regular, 500 medium, 600 semibold, 700 bold). ?>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link href="/assets/css/admin-theme.css" rel="stylesheet">
    <link href="/assets/css/pw-toggle.css" rel="stylesheet">
<?= view('partials/demo_head') ?>
    <?php // Background requests go through App.fetch (signed out: the login page, never its HTML in the page). ?>
    <script>window.APP_SESSION = <?= json_encode(\App\Libraries\SignedOut::pageConfig('Supplier'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES) ?>;</script>
    <script src="/assets/js/session-guard.js"></script>
</head>
<body>
<?= view('partials/demo_banner') ?>
<div class="d-flex app-shell">
    <!-- SIDEBAR -->
    <div class="sidebar" id="adminSidebar">
        <script>
            try {
                if (localStorage.getItem('sidebarCollapsed') === 'true') {
                    document.getElementById('adminSidebar').classList.add('collapsed');
                }
            } catch (e) {}
        </script>
        <div>
            <div class="brand d-flex align-items-center justify-content-between">
                <div class="d-flex align-items-center gap-2">
                    <img src="/assets/img/RfourL_Logo.jpg" alt="" class="brand-logo" style="width:36px; height:36px; border-radius:6px;">
                    <div class="brand-text">
                        <div style="font-weight:700; line-height:1;">RfourL</div>
                        <small style="font-weight:400; font-size:0.65rem; letter-spacing:0.05em;">MILITARY SUPPLY</small>
                    </div>
                </div>
                <button id="sidebarToggle" class="btn btn-sm text-white border-0" style="background:none;" data-tooltip="Hide sidebar">
                    <i class="bi bi-layout-sidebar fs-5"></i>
                </button>
            </div>

            <?php // Scrolls on its own when the window is too short, so the user footer never covers it. ?>
            <div class="sidebar-scroll">
            <div class="nav-section-label">MAIN</div>
            <nav class="sidebar-nav">
                <a href="<?= site_url('supplier/dashboard') ?>" class="nav-link <?= ($active ?? '') === 'dashboard' ? 'active' : '' ?>" data-tooltip="Dashboard">
                    <span class="nav-icon">
                        <i class="bi bi-grid icon-outline"></i>
                        <i class="bi bi-grid-fill icon-fill"></i>
                    </span>
                    <span class="nav-label">Dashboard</span>
                </a>
                <a href="<?= site_url('supplier/new-orders') ?>" class="nav-link <?= ($active ?? '') === 'new_orders' ? 'active' : '' ?>" data-tooltip="New Orders">
                    <span class="nav-icon">
                        <i class="bi bi-inbox icon-outline"></i>
                        <i class="bi bi-inbox-fill icon-fill"></i>
                    </span>
                    <span class="nav-label">New Orders</span>
                </a>
                <a href="<?= site_url('supplier/deliveries') ?>" class="nav-link <?= ($active ?? '') === 'deliveries' ? 'active' : '' ?>" data-tooltip="Deliveries">
                    <span class="nav-icon">
                        <?= view('partials/icons/_truck_fast', ['filled' => false, 'class' => 'icon-outline'], ['saveData' => false]) ?>
                        <?= view('partials/icons/_truck_fast', ['filled' => true, 'class' => 'icon-fill'], ['saveData' => false]) ?>
                    </span>
                    <span class="nav-label">Deliveries</span>
                </a>
                <a href="<?= site_url('supplier/completed') ?>" class="nav-link <?= ($active ?? '') === 'completed' ? 'active' : '' ?>" data-tooltip="Completed">
                    <span class="nav-icon">
                        <i class="bi bi-check-circle icon-outline"></i>
                        <i class="bi bi-check-circle-fill icon-fill"></i>
                    </span>
                    <span class="nav-label">Completed</span>
                </a>
            </nav>

            <div class="nav-section-label">UPDATES</div>
            <a href="<?= site_url('supplier/notifications') ?>" class="nav-link <?= ($active ?? '') === 'notifications' ? 'active' : '' ?>" data-tooltip="Notifications">
                <span class="nav-icon">
                    <i class="bi bi-bell icon-outline"></i>
                    <i class="bi bi-bell-fill icon-fill"></i>
                </span>
                <span class="nav-label">Notifications</span>
            </a>

            <div class="nav-section-label">ACCOUNT</div>
            <a href="<?= site_url('supplier/profile') ?>" class="nav-link <?= ($active ?? '') === 'profile' ? 'active' : '' ?>" data-tooltip="My Profile">
                <span class="nav-icon">
                    <i class="bi bi-person icon-outline"></i>
                    <i class="bi bi-person-fill icon-fill"></i>
                </span>
                <span class="nav-label">My Profile</span>
            </a>
            <a href="<?= site_url('supplier/help') ?>" class="nav-link nav-help <?= ($active ?? '') === 'help' ? 'active' : '' ?>" data-tooltip="Help">
                <span class="nav-icon">
                    <i class="bi bi-question-circle icon-outline"></i>
                    <i class="bi bi-question-circle-fill icon-fill"></i>
                </span>
                <span class="nav-label">Help</span>
            </a>
            </div>
        </div>

        <div class="user-footer">
            <a href="<?= site_url('supplier/profile') ?>" class="user-footer-link <?= ($active ?? '') === 'profile' ? 'active' : '' ?>" title="My account">
                <?php
                // The company, as on My Profile: suppliers.company_name, else the login's full_name
                // without a trailing " (Portal Account)"; its company initials (person icon if empty).
                $supplierId  = (string) session()->get('supplier_id');
                $footerName  = $supplierId !== '' ? trim((string) (model(\App\Models\SupplierModel::class)->find($supplierId)['company_name'] ?? '')) : '';
                if ($footerName === '') {
                    $footerName = trim((string) preg_replace('/\s*\(Portal Account\)\s*$/i', '', (string) session()->get('full_name')));
                }
                $footerInitials = company_initials($footerName);
                ?>
                <?php if ($footerInitials !== ''): ?>
                    <span class="user-avatar" aria-hidden="true"><?= esc($footerInitials) ?></span>
                <?php else: ?>
                    <i class="bi bi-person-circle fs-4"></i>
                <?php endif; ?>
                <div class="user-text">
                    <div class="user-name" title="<?= esc($footerName, 'attr') ?>"><?= esc($footerName) ?></div>
                    <small><?= esc(session()->get('role')) ?></small>
                </div>
            </a>
            <form method="post" action="<?= site_url('logout') ?>" class="m-0 d-inline" data-logout><?= csrf_field() ?><button type="submit" class="logout-link" title="Log out" aria-label="Log out"><i class="bi bi-box-arrow-right"></i></button></form>
            <?= view('partials/_account_menu', [
                'profileUrl' => site_url('supplier/profile'),
                'name'       => $footerName,
                'role'       => (string) (session()->get('role')),
                'avatarInitials' => $footerInitials, // the company initials, as on My Profile
            ], ['saveData' => false]) ?>
        </div>
    </div>

    <!-- MAIN CONTENT -->
    <div class="flex-grow-1 main-panel">
        <div class="topbar d-flex justify-content-between align-items-center">
            <div>
                <h1><?= esc($title ?? 'Dashboard') ?></h1>
                <?php if (!empty($subtitle)): ?><div class="text-white-50 small mt-1"><?= esc($subtitle) ?></div><?php endif; ?>
            </div>

            <div class="d-flex align-items-center gap-3">
                <?= $this->renderSection('header_actions') ?>

                <a href="<?= site_url('supplier/notifications') ?>" class="notification-button position-relative" style="text-decoration:none;">
                    <i class="bi bi-bell"></i>
                    <?php if ($__unreadNotifications > 0): ?>
                        <span class="notif-badge"><?= esc($__unreadNotifications) ?></span>
                    <?php endif; ?>
                </a>
            </div>
        </div>
        <div class="main-scroll">
            <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-YvpcrYf0tY3lHB60NNkmXc5s9fDVZLESaAA55NDzOxhy9GkcIdslK1eN7N6jIeHz" crossorigin="anonymous"></script>
            <script src="https://cdn.jsdelivr.net/npm/chart.js@4.5.1/dist/chart.umd.min.js" integrity="sha384-jb8JQMbMoBUzgWatfe6COACi2ljcDdZQ2OxczGA3bGNeWe+6DChMTBJemed7ZnvJ" crossorigin="anonymous"></script>
            <?= $this->renderSection('content') ?>
        </div>
    </div>
</div>

<script>
    const sidebar = document.getElementById('adminSidebar');
    const toggleBtn = document.getElementById('sidebarToggle');

    toggleBtn.setAttribute('data-tooltip', sidebar.classList.contains('collapsed') ? 'Show sidebar' : 'Hide sidebar');

    toggleBtn.addEventListener('click', () => {
        sidebar.classList.toggle('collapsed');
        const isCollapsed = sidebar.classList.contains('collapsed');
        toggleBtn.setAttribute('data-tooltip', isCollapsed ? 'Show sidebar' : 'Hide sidebar');
        localStorage.setItem('sidebarCollapsed', isCollapsed);
    });
</script>
<?php // Shared toast: specific title, bold item name, Undo, × / Esc. Set with App\Libraries\Toast. ?>
    <?= view('partials/_toast', ['toast' => session()->getFlashdata('toast')]) ?>
    <?= view('partials/_idle_test_mode') ?>
    <script src="/assets/js/toast-timer.js"></script>
    <script src="/assets/js/sticky-offset.js"></script>
    <script src="/assets/js/account-menu.js"></script>
    <script src="/assets/js/sidebar-tips.js"></script>
    <script src="/assets/js/help-tip.js"></script>
    <script src="/assets/js/custom-select.js"></script>
    <?= view('partials/_confirm_modal') ?>
    <script src="/assets/js/confirm-modal.js"></script>
    <script src="/assets/js/pw-toggle.js"></script>
    <script src="/assets/js/submit-once.js"></script>
</body>
</html>
