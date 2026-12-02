<?php // app/Views/layouts/admin_layout.php
$__unreadNotifications = (new \App\Models\NotificationModel())->unreadCount('Admin');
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
    <?php // The one stock status rule (ProductModel::getStatus), shared with the browser. ?>
    <script>window.STOCK_RULE = <?= json_encode(\App\Models\ProductModel::statusRule()) ?>;</script>
    <script src="/assets/js/stock-status.js"></script>
<?= view('partials/demo_head') ?>
    <?php // Background requests go through App.fetch (signed out: the login page, never its HTML in the page). ?>
    <script>window.APP_SESSION = <?= json_encode(\App\Libraries\SignedOut::pageConfig('Admin'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES) ?>;</script>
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
                <a href="<?= site_url('admin/dashboard') ?>" class="nav-link <?= ($active ?? '') === 'dashboard' ? 'active' : '' ?>" data-tooltip="Dashboard">
                    <span class="nav-icon">
                        <i class="bi bi-grid icon-outline"></i>
                        <i class="bi bi-grid-fill icon-fill"></i>
                    </span>
                    <span class="nav-label">Dashboard</span>
                </a>

                <a href="<?= site_url('admin/inventory') ?>" class="nav-link <?= ($active ?? '') === 'inventory' ? 'active' : '' ?>" data-tooltip="Inventory">
                    <span class="nav-icon">
                        <i class="bi bi-box-seam icon-outline"></i>
                        <i class="bi bi-box-seam-fill icon-fill"></i>
                    </span>
                    <span class="nav-label">Inventory</span>
                </a>

                <a href="<?= site_url('admin/reorder-alerts') ?>" class="nav-link <?= ($active ?? '') === 'reorder_alerts' ? 'active' : '' ?>" data-tooltip="Reorder Alerts">
                    <span class="nav-icon">
                        <svg class="icon-outline" viewBox="0 0 640 640" xmlns="http://www.w3.org/2000/svg">
                            <g fill="currentColor">
                                <path d="M124 245.5V427l-30 51.1-30 51.2 13.6 23.3L91.2 576h241.6l12.4-21.2c6.9-11.7 13-22.3 13.7-23.5.9-1.9.6-3.1-2.4-8.2-1.9-3.2-3.5-6.2-3.5-6.5s50.2-.6 111.5-.6H576V64H124zm161-90.6v60.9l13.2 9.8c7.2 5.3 13.7 9.7 14.2 9.8.6.1 5.4-2.1 10.6-4.8l9.5-4.9 8.1 4.6c4.5 2.6 8.7 4.7 9.4 4.7s4.8-2 9.1-4.5 8.2-4.5 8.7-4.5 5.1 2.3 10.1 5c5.1 2.8 9.8 4.7 10.4 4.3.7-.3 6.9-4.9 14-10.1l12.7-9.4V94h131v392H440.3l-105.8-.1-47.5-81.2-47.5-81.2h-54.9L170.3 348c-7.9 13.5-14.8 25.2-15.3 26-.6.9-1-54-1-139.3V94h131zm100-7.9c0 29.1-.3 53-.7 53-.3 0-4.3-2-8.7-4.4l-8.1-4.3-8.8 4.9-8.7 4.9-8.6-4.9-8.7-5-8.1 4.4c-4.4 2.4-8.4 4.4-8.8 4.4-.5 0-.8-23.9-.8-53V94h70zM272.7 439.5c27.8 47.3 50.9 86.9 51.5 88.1.8 1.7.1 3.6-3.7 10.3l-4.8 8.1H108.4l-4.5-7.7c-2.4-4.3-4.5-8.1-4.7-8.5-.3-.5 20.8-36.8 102.5-176.1.3-.4 5-.6 10.5-.5l10.1.3z"/>
                                <path d="M371 405v50h145V355H371zm115 0v20h-85v-40h85zm-289 33v35h30v-70h-30zm10 56.1c-3.2 1.3-6.8 4.7-8.6 8.1-4.5 8.6 3.6 20.8 13.7 20.8 4.7 0 10.8-3.8 13-8 6.3-11.7-6-25.7-18.1-20.9"/>
                            </g>
                        </svg>
                        <svg class="icon-fill" viewBox="0 0 640 640" xmlns="http://www.w3.org/2000/svg">
                            <g fill="currentColor" stroke="currentColor" stroke-width="14" stroke-linejoin="round">
                                <path d="M124 245.5V427l-30 51.1-30 51.2 13.6 23.3L91.2 576h241.6l12.4-21.2c6.9-11.7 13-22.3 13.7-23.5.9-1.9.6-3.1-2.4-8.2-1.9-3.2-3.5-6.2-3.5-6.5s50.2-.6 111.5-.6H576V64H124zm161-90.6v60.9l13.2 9.8c7.2 5.3 13.7 9.7 14.2 9.8.6.1 5.4-2.1 10.6-4.8l9.5-4.9 8.1 4.6c4.5 2.6 8.7 4.7 9.4 4.7s4.8-2 9.1-4.5 8.2-4.5 8.7-4.5 5.1 2.3 10.1 5c5.1 2.8 9.8 4.7 10.4 4.3.7-.3 6.9-4.9 14-10.1l12.7-9.4V94h131v392H440.3l-105.8-.1-47.5-81.2-47.5-81.2h-54.9L170.3 348c-7.9 13.5-14.8 25.2-15.3 26-.6.9-1-54-1-139.3V94h131zm100-7.9c0 29.1-.3 53-.7 53-.3 0-4.3-2-8.7-4.4l-8.1-4.3-8.8 4.9-8.7 4.9-8.6-4.9-8.7-5-8.1 4.4c-4.4 2.4-8.4 4.4-8.8 4.4-.5 0-.8-23.9-.8-53V94h70zM272.7 439.5c27.8 47.3 50.9 86.9 51.5 88.1.8 1.7.1 3.6-3.7 10.3l-4.8 8.1H108.4l-4.5-7.7c-2.4-4.3-4.5-8.1-4.7-8.5-.3-.5 20.8-36.8 102.5-176.1.3-.4 5-.6 10.5-.5l10.1.3z"/>
                                <path d="M371 405v50h145V355H371zm115 0v20h-85v-40h85zm-289 33v35h30v-70h-30zm10 56.1c-3.2 1.3-6.8 4.7-8.6 8.1-4.5 8.6 3.6 20.8 13.7 20.8 4.7 0 10.8-3.8 13-8 6.3-11.7-6-25.7-18.1-20.9"/>
                            </g>
                        </svg>
                    </span>
                    <span class="nav-label">Reorder Alerts</span>
                </a>

                <a href="<?= site_url('admin/trend-analysis') ?>" class="nav-link <?= ($active ?? '') === 'trend_analysis' ? 'active' : '' ?>" data-tooltip="Sales &amp; Demand Trends">
                    <span class="nav-icon">
                        <i class="bi bi-bar-chart-line icon-outline"></i>
                        <i class="bi bi-bar-chart-line-fill icon-fill"></i>
                    </span>
                    <span class="nav-label">Sales &amp; Demand Trends</span>
                </a>
            </nav>

            <div class="nav-section-label">SALES</div>
            <a href="<?= site_url('admin/sales') ?>" class="nav-link <?= ($active ?? '') === 'sales' ? 'active' : '' ?>" data-tooltip="Point of Sale">
                <span class="nav-icon">
                    <i class="bi bi-cart icon-outline"></i>
                    <i class="bi bi-cart-fill icon-fill"></i>
                </span>
                <span class="nav-label">Point of Sale</span>
            </a>
            <a href="<?= site_url('admin/reports') ?>" class="nav-link <?= ($active ?? '') === 'reports' ? 'active' : '' ?>" data-tooltip="Reports">
                <span class="nav-icon">
                    <i class="bi bi-file-earmark-text icon-outline"></i>
                    <i class="bi bi-file-earmark-text-fill icon-fill"></i>
                </span>
                <span class="nav-label">Reports</span>
            </a>
            <a href="<?= site_url('admin/auditing') ?>" class="nav-link <?= ($active ?? '') === 'auditing' ? 'active' : '' ?>" data-tooltip="Auditing"><span class="nav-icon"><i class="bi bi-clipboard-check icon-outline"></i><i class="bi bi-clipboard-check-fill icon-fill"></i></span><span class="nav-label">Auditing</span></a>

            <div class="nav-section-label">ORDERING</div>
            <a href="<?= site_url('admin/orders') ?>" class="nav-link <?= ($active ?? '') === 'orders' ? 'active' : '' ?>" data-tooltip="Orders">
                <span class="nav-icon">
                    <i class="bi bi-clipboard-data icon-outline"></i>
                    <i class="bi bi-clipboard-data-fill icon-fill"></i>
                </span>
                <span class="nav-label">Orders</span>
            </a>
            <a href="<?= site_url('admin/suppliers') ?>" class="nav-link <?= ($active ?? '') === 'suppliers' ? 'active' : '' ?>" data-tooltip="Suppliers">
                <span class="nav-icon">
                    <i class="bi bi-truck-front icon-outline"></i>
                    <i class="bi bi-truck-front-fill icon-fill"></i>
                </span>
                <span class="nav-label">Suppliers</span>
            </a>
            <a href="<?= site_url('admin/procurement-report') ?>" class="nav-link <?= ($active ?? '') === 'procurement_report' ? 'active' : '' ?>" data-tooltip="Procurement Report">
                <span class="nav-icon">
                    <i class="bi bi-graph-down-arrow icon-outline"></i>
                    <i class="bi bi-graph-down-arrow icon-fill"></i>
                </span>
                <span class="nav-label">Procurement Report</span>
            </a>

            <div class="nav-section-label">SYSTEM</div>
            <a href="<?= site_url('admin/settings') ?>" class="nav-link <?= ($active ?? '') === 'settings' ? 'active' : '' ?>" data-tooltip="Settings">
                <span class="nav-icon">
                    <i class="bi bi-gear icon-outline"></i>
                    <i class="bi bi-gear-fill icon-fill"></i>
                </span>
                <span class="nav-label">Settings</span>
            </a>
            <a href="<?= site_url('admin/notifications') ?>" class="nav-link <?= ($active ?? '') === 'notifications' ? 'active' : '' ?>" data-tooltip="Notifications">
                <span class="nav-icon">
                    <i class="bi bi-bell icon-outline"></i>
                    <i class="bi bi-bell-fill icon-fill"></i>
                </span>
                <span class="nav-label">Notifications</span>
            </a>
            <a href="<?= site_url('admin/help') ?>" class="nav-link nav-help <?= ($active ?? '') === 'help' ? 'active' : '' ?>" data-tooltip="Help">
                <span class="nav-icon">
                    <i class="bi bi-question-circle icon-outline"></i>
                    <i class="bi bi-question-circle-fill icon-fill"></i>
                </span>
                <span class="nav-label">Help</span>
            </a>
            </div>
        </div>

        <div class="user-footer">
            <a href="<?= site_url('admin/settings?tab=profile') ?>" class="user-footer-link <?= (($active ?? '') === 'settings' && ($tab ?? 'profile') === 'profile') ? 'active' : '' ?>" title="My account">
                <?php $footerName = (string) session()->get('full_name'); $footerInitials = initials($footerName); ?>
                <?php if ($footerInitials !== ''): ?>
                    <span class="user-avatar" aria-hidden="true"><?= esc($footerInitials) ?></span>
                <?php else: ?>
                    <i class="bi bi-person-circle fs-4"></i>
                <?php endif; ?>
                <div class="user-text">
                    <div class="user-name" title="<?= esc($footerName, 'attr') ?>"><?= esc($footerName) ?></div>
                    <small><?= esc(session()->get('role') === 'Admin' ? 'Owner' : session()->get('role')) ?></small>
                </div>
            </a>
            <form method="post" action="<?= site_url('logout') ?>" class="m-0 d-inline" data-logout><?= csrf_field() ?><button type="submit" class="logout-link" title="Log out" aria-label="Log out"><i class="bi bi-box-arrow-right"></i></button></form>
            <?= view('partials/_account_menu', [
                'profileUrl' => site_url('admin/settings?tab=profile'),
                'name'       => (string) session()->get('full_name'),
                'role'       => (string) (session()->get('role') === 'Admin' ? 'Owner' : session()->get('role')),
                'avatarInitials' => $footerInitials, // the Owner's initials avatar (Staff and Supplier keep the icon)
            ], ['saveData' => false]) ?>
        </div>
    </div>

    <!-- MAIN CONTENT -->
    <div class="flex-grow-1 main-panel">
        <div class="topbar d-flex justify-content-between align-items-center">
            <h1><?= esc($title ?? 'Dashboard') ?></h1>

            <div class="d-flex align-items-center gap-3">
                <?= $this->renderSection('header_actions') ?>

                <a href="<?= site_url('admin/notifications') ?>" class="notification-button position-relative" style="text-decoration:none;">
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
<?php // DSS recalculation in the background (weekly or "Recalculate now"): toast on whatever page the admin is on when it finishes. ?>
    <?php $dssStatus = (new \App\Libraries\DssRunner())->status(false); ?>
    <script>window.DSS_WATCH = <?= json_encode(['running' => $dssStatus['running'], 'lastFinished' => $dssStatus['last']['finished_at'] ?? '', 'statusUrl' => site_url('admin/dss/status')]) ?>;</script>
    <script src="/assets/js/dss-watch.js"></script>
</body>
</html>