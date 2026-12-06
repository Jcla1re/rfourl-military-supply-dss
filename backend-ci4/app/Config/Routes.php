<?php

// One sign-in page for everyone: the account decides the portal (Owner, Staff or Supplier).
$routes->get('/', 'AuthController::showLogin');
$routes->get('login', 'AuthController::showLogin');
$routes->post('login', 'AuthController::attemptLogin');

// Forgot password, one flow for everyone: 1 username or email, 2 check your email (code), 3 new password, done.
$routes->get('login/forgot', 'AuthController::showForgot');
$routes->post('login/forgot', 'AuthController::requestReset');
$routes->get('login/forgot/check', 'AuthController::showCheckEmail');
$routes->post('login/forgot/check', 'AuthController::verifyCode');
$routes->post('login/forgot/resend', 'AuthController::resend');
$routes->get('login/forgot/new-password', 'AuthController::showNewPassword');
$routes->post('login/forgot/new-password', 'AuthController::saveNewPassword');
$routes->get('login/forgot/done', 'AuthController::showDone');

// The old per-role pages (bookmarks, old emails, a page left open): 302 to the new ones, keeping ?reason= and ?return=.
$routes->match(['GET', 'POST'], 'login/(admin|staff|supplier)', 'AuthController::oldLogin');
$routes->match(['GET', 'POST'], 'login/(admin|staff|supplier)/(forgot|otp|otp/resend|reset-password)', 'AuthController::oldForgot');

$routes->post('logout', 'AuthController::logout');

// For the page's own scripts; outside the role areas so they never count as activity (SessionController).
$routes->get('session/status', 'SessionController::status');
$routes->get('session/csrf', 'SessionController::csrf');

// One-click Approve/Decline links from the staff-access-request email —
// deliberately outside the roleauth-filtered admin group; gated by the
// notification's own random action_token instead of a login session.
$routes->get('notification-action/(:num)/(:segment)/(:segment)', 'NotificationActionController::confirm/$1/$2/$3');
$routes->post('notification-action/(:num)/(:segment)/(:segment)', 'NotificationActionController::submit/$1/$2/$3');

$routes->group('admin', ['namespace' => 'App\Controllers\Admin', 'filter' => 'roleauth:Admin'], static function ($routes) {
    $routes->get('dashboard', 'DashboardController::index');
    $routes->get('dss/status', 'DashboardController::dssStatus');

    $routes->get('inventory', 'InventoryController::index');
    $routes->post('inventory/store', 'InventoryController::store');
    $routes->post('inventory/update/(:segment)', 'InventoryController::update/$1');
    $routes->post('inventory/delete/(:segment)', 'InventoryController::delete/$1');
    $routes->post('inventory/restore/(:segment)', 'InventoryController::restore/$1');

    $routes->get('suppliers', 'SupplierController::index');
    $routes->get('suppliers/create', 'SupplierController::create');
    $routes->get('suppliers/edit/(:segment)', 'SupplierController::editForm/$1');
    $routes->post('suppliers/store', 'SupplierController::store');
    $routes->post('suppliers/update/(:segment)', 'SupplierController::update/$1');
    $routes->post('suppliers/delete/(:segment)', 'SupplierController::delete/$1');
    $routes->post('suppliers/restore/(:segment)', 'SupplierController::restore/$1');

    $routes->get('orders', 'StockOrderController::index');
    $routes->get('orders/(:segment)', 'StockOrderController::show/$1');
    $routes->get('orders/(:segment)/document/(:segment)', 'StockOrderController::document/$1/$2');
    $routes->post('orders/store', 'StockOrderController::store');
    $routes->post('orders/update-status/(:segment)', 'StockOrderController::updateStatus/$1');
    $routes->post('orders/flag-delayed/(:segment)', 'StockOrderController::flagDelayed/$1');
    $routes->post('orders/cancel/(:segment)', 'StockOrderController::cancel/$1');

    $routes->get('reorder-alerts', 'ReorderAlertController::index');
    $routes->get('procurement-report', 'ReorderAlertController::report');
    $routes->get('procurement-report/pdf', 'ReorderAlertController::reportPdf');
    $routes->get('procurement-report/csv', 'ReorderAlertController::reportCsv');
    $routes->post('procurement-report/validation/run', 'ReorderAlertController::runValidation'); // owner only (the group's roleauth:Admin)
    $routes->get('procurement-report/po/(:segment)', 'SupplierPoController::review/$1');   // Create PO for low items: review
    $routes->post('procurement-report/po/(:segment)', 'SupplierPoController::store/$1');   // ...and the one order
    $routes->post('reorder-alerts/order', 'ReorderAlertController::createOrder');
    $routes->post('reorder-alerts/dismiss/(:segment)', 'ReorderAlertController::dismiss/$1');
    $routes->post('reorder-alerts/restore/(:segment)', 'ReorderAlertController::restore/$1');

    $routes->get('trend-analysis', 'TrendAnalysisController::index');
    $routes->get('trend-analysis/pdf', 'TrendAnalysisController::pdf');
    $routes->get('trend-analysis/projection/csv', 'TrendAnalysisController::projectionCsv'); // Projection tab: order suggestions (B5)
    $routes->get('trend-analysis/projection/validation/csv', 'TrendAnalysisController::validationCsv'); // Projection tab: backtest + Monte Carlo table
    $routes->get('trend-analysis/suppliers/pdf', 'SupplierTrendController::pdf');
    $routes->get('trend-analysis/suppliers/csv', 'SupplierTrendController::csv');

    $routes->get('archive', 'ArchiveController::index');
    $routes->get('archive/pdf', 'ArchiveController::pdf');
    $routes->get('archive/print', 'ArchiveController::print');
    $routes->post('archive/purge', 'ArchiveController::purge');

    $routes->get('sales', 'SalesController::index');
    $routes->post('sales/checkout', 'SalesController::checkout');
    $routes->get('sales/check-or', 'SalesController::checkOr');
    $routes->get('sales/export-pdf', 'SalesController::exportPdf');
    $routes->get('sales/export-csv', 'SalesController::exportCsv');
    $routes->post('sales/lock', 'SalesController::lock');       // Lock POS (PosPinActions)
    $routes->post('sales/unlock', 'SalesController::unlock');   // unlock with own checkout PIN

    $routes->get('reports', 'ReportsController::index');
    $routes->get('reports/pdf', 'ReportsController::pdf');
    $routes->get('reports/csv', 'ReportsController::csv');

    // Auditing (B3): Stock Card, Stock Count, Cash Count
    $routes->get('auditing', 'AuditingController::index');
    $routes->get('auditing/card/pdf', 'AuditingController::cardPdf');
    $routes->get('auditing/card/csv', 'AuditingController::cardCsv');
    $routes->post('auditing/count/start', 'AuditingController::startCount');
    $routes->get('auditing/count/(:num)', 'AuditingController::showCount/$1');
    $routes->get('auditing/count/(:num)/review', 'AuditingController::reviewCount/$1');
    $routes->post('auditing/count/(:num)/save', 'AuditingController::saveCount/$1');
    $routes->post('auditing/count/(:num)/reasons', 'AuditingController::sendReasons/$1');
    $routes->post('auditing/count/(:num)/reason', 'AuditingController::saveReason/$1');   // auto-save of one reason (JSON)
    $routes->post('auditing/count/(:num)/cancel', 'AuditingController::cancelCount/$1');
    $routes->post('auditing/count/(:num)/approve', 'AuditingController::approveCount/$1');
    $routes->post('auditing/count/(:num)/reject', 'AuditingController::rejectCount/$1');
    $routes->post('auditing/cash', 'AuditingController::saveCash');
    $routes->post('auditing/settings', 'AuditingController::saveSettings');

    $routes->get('settings', 'SettingsController::index');
    $routes->post('settings/dss-parameters', 'SettingsController::updateDssParameters');
    $routes->post('settings/run-engine', 'SettingsController::runEngine');
    $routes->post('settings/retention', 'SettingsController::updateRetention');
    $routes->post('settings/notification-preference', 'SettingsController::updateNotificationPreference');
    $routes->post('settings/account', 'SettingsController::updateAccount');   // My Profile: name + contact number
    $routes->post('settings/sign-in', 'SettingsController::updateSignIn');    // My Profile: username, email, password (one form)
    $routes->post('settings/staff-accounts', 'SettingsController::addStaffAccount');
    $routes->post('settings/staff-accounts/password/(:segment)', 'SettingsController::resetStaffPassword/$1');
    $routes->post('settings/staff-accounts/username/(:segment)', 'SettingsController::updateStaffUsername/$1');
    $routes->post('settings/staff-accounts/resend/(:segment)', 'SettingsController::resendStaffInvite/$1');
    $routes->post('settings/staff-accounts/toggle/(:segment)', 'SettingsController::deactivateStaff/$1');
    $routes->post('settings/staff-accounts/delete/(:segment)', 'SettingsController::deleteStaff/$1');
    $routes->post('settings/staff-accounts/reset-pin/(:segment)', 'SettingsController::resetStaffPin/$1');

    $routes->get('notifications', 'NotificationController::index');
    $routes->post('notifications/mark-read/(:segment)', 'NotificationController::markRead/$1');
    $routes->post('notifications/mark-all-read', 'NotificationController::markAllRead');
    $routes->post('notifications/clear-all', 'NotificationController::clearAll');
    $routes->post('notifications/open/(:segment)', 'NotificationController::open/$1');
    $routes->post('notifications/accept/(:segment)', 'NotificationController::accept/$1');
    $routes->post('notifications/lock/(:segment)', 'NotificationController::lock/$1');

    $routes->get('help', 'HelpController::index');
});

$routes->group('staff', ['namespace' => 'App\Controllers\Staff', 'filter' => 'roleauth:Staff'], static function ($routes) {
    $routes->get('dashboard', 'DashboardController::index');
    $routes->post('dashboard/notify', 'DashboardController::notifyAdmin');

    $routes->get('inventory', 'InventoryController::index');
    $routes->post('inventory/notify/(:segment)', 'InventoryController::notifyAdmin/$1');

    $routes->get('reorder-alerts', 'ReorderAlertController::index');
    $routes->post('reorder-alerts/notify/(:segment)', 'ReorderAlertController::notifyAdmin/$1');

    $routes->get('log-transaction', 'LogTransactionController::index');
    $routes->get('log-transaction/(:segment)', 'LogTransactionController::form/$1');
    $routes->post('log-transaction/store', 'LogTransactionController::store');
    $routes->post('log-transaction/restock-confirm/(:segment)', 'LogTransactionController::confirmRestock/$1');

    // Auditing (B3), opened from the Log Transaction options; no approve / reject for staff
    $routes->get('auditing/stock-card', 'AuditingController::stockCard');
    $routes->get('auditing/card/pdf', 'AuditingController::cardPdf');
    $routes->get('auditing/card/csv', 'AuditingController::cardCsv');
    $routes->get('auditing/stock-count', 'AuditingController::stockCount');
    $routes->post('auditing/count/start', 'AuditingController::startCount');
    $routes->get('auditing/count/(:num)', 'AuditingController::showCount/$1');
    $routes->get('auditing/count/(:num)/review', 'AuditingController::reviewCount/$1');
    $routes->post('auditing/count/(:num)/save', 'AuditingController::saveCount/$1');
    $routes->post('auditing/count/(:num)/reasons', 'AuditingController::sendReasons/$1');
    $routes->post('auditing/count/(:num)/reason', 'AuditingController::saveReason/$1');   // auto-save of one reason (JSON)
    $routes->post('auditing/count/(:num)/cancel', 'AuditingController::cancelCount/$1');
    $routes->get('auditing/cash-count', 'AuditingController::cashCount');
    $routes->post('auditing/cash', 'AuditingController::saveCash');
    $routes->get('orders/(:segment)/document/(:segment)', 'OrderDocumentsController::show/$1/$2');

    $routes->get('sales', 'SalesController::index');
    $routes->post('sales/checkout', 'SalesController::checkout');
    $routes->get('sales/check-or', 'SalesController::checkOr');
    $routes->get('sales/export-pdf', 'SalesController::exportPdf');
    $routes->get('sales/export-csv', 'SalesController::exportCsv');
    $routes->post('sales/pin', 'AccountController::setPinFromPos');   // first checkout PIN, from the POS page
    $routes->post('sales/lock', 'SalesController::lock');            // Lock POS (PosPinActions)
    $routes->post('sales/unlock', 'SalesController::unlock');        // unlock with own checkout PIN

    $routes->get('notifications', 'NotificationController::index');
    $routes->post('notifications/mark-read/(:segment)', 'NotificationController::markRead/$1');
    $routes->post('notifications/mark-all-read', 'NotificationController::markAllRead');
    $routes->post('notifications/clear-all', 'NotificationController::clearAll');
    $routes->post('notifications/open/(:segment)', 'NotificationController::open/$1');

    $routes->get('account', 'AccountController::index');
    $routes->post('account/password', 'AccountController::changePassword');
    $routes->post('account/profile', 'AccountController::updateProfile');
    $routes->post('account/email/confirm', 'AccountController::confirmEmail');
    $routes->post('account/email/cancel', 'AccountController::cancelEmail');
    $routes->post('account/pin', 'AccountController::setPin');      // checkout PIN, confirmed with the password

    // Only page open to a staff member who signed in with a temporary password.
    $routes->get('set-password', 'SetPasswordController::index');
    $routes->post('set-password', 'SetPasswordController::save');

    $routes->get('help', 'HelpController::index');
});

$routes->group('supplier', ['namespace' => 'App\Controllers\Supplier', 'filter' => 'roleauth:Supplier'], static function ($routes) {
    $routes->get('dashboard', 'DashboardController::index');

    $routes->get('new-orders', 'NewOrdersController::index');
    $routes->post('new-orders/accept/(:segment)', 'NewOrdersController::accept/$1');
    $routes->post('new-orders/decline/(:segment)', 'NewOrdersController::decline/$1');

    $routes->get('deliveries', 'DeliveriesController::index');
    $routes->post('deliveries/ship/(:segment)', 'DeliveriesController::ship/$1');

    $routes->get('completed', 'CompletedController::index');
    $routes->get('orders/(:segment)/document/(:segment)', 'OrderDocumentsController::show/$1/$2');

    $routes->get('notifications', 'NotificationController::index');
    $routes->post('notifications/mark-read/(:segment)', 'NotificationController::markRead/$1');
    $routes->post('notifications/mark-all-read', 'NotificationController::markAllRead');
    $routes->post('notifications/clear-all', 'NotificationController::clearAll');
    $routes->post('notifications/open/(:segment)', 'NotificationController::open/$1');

    $routes->get('help', 'HelpController::index');

    $routes->get('profile', 'ProfileController::index');
    $routes->post('profile/update', 'ProfileController::update');
    $routes->post('profile/login-email', 'ProfileController::updateLoginEmail');
    $routes->post('profile/username', 'ProfileController::updateUsername');
    $routes->post('profile/password', 'ProfileController::changePassword');
});