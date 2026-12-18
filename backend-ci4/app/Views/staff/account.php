<?= $this->extend('layouts/staff_layout') ?>
<?= $this->section('content') ?>

<?php
// Staff "My Account": the same look as the Owner's Settings > My Profile (left card, then "Personal
// information" and "Sign-in & security" opening in place), on the staff routes and rules
// (Staff\AccountController). Styles: assets/css/staff-account.css. Only one section is open at a time.
use App\Libraries\PasswordPolicy;
use App\Libraries\PosPin;
use App\Libraries\StaffPhone;

$account       = $account ?? [];
$error         = $error ?? null;
$notice        = $notice ?? null;
$pendingEmail  = $pendingEmail ?? null;
$pinError      = $pinError ?? null;
$pinErrorField = $pinErrorField ?? null;
$accountForm   = $accountForm ?? null; // which form an error is about (AccountController::FORM_KEY)
$suggestion    = session()->getFlashdata('password_suggestion');

$fullName  = (string) ($account['full_name'] ?? '');
$username  = (string) ($account['username'] ?? '');
$email     = (string) ($account['email'] ?? '');
$phone     = (string) ($account['phone'] ?? '');
$hasPin    = ! empty($account['pos_pin_hash']);
$pinReset  = ! $hasPin && ! empty($account['pos_pin_reset_at']);
$isActive  = ! array_key_exists('is_active', $account) || ! empty($account['is_active']);
$lock      = demo_lock_attr($account ?: null); // the demo staff account: every save and open button disabled
$lastSignIn = ! empty($previousLogin) ? date('M j, Y g:i A', strtotime($previousLogin)) : 'This is your first sign-in';

// After a refused save the section it is about opens again, with the server's message at its top.
$open = null; // 'personal' | 'code' | 'password' | 'pin'
if ($pinError !== null) {
    $open = 'pin';
} elseif (! empty($error) && ($accountForm === 'password' || ! empty($suggestion))) { // only the password form suggests one
    $open = 'password';
} elseif (! empty($error) && $accountForm === 'profile' && ! $pendingEmail) {
    $open = 'personal';
} elseif (! empty($error) && $accountForm === 'email_code' && $pendingEmail) {
    $open = 'code';
}
// A Personal information error with no form to show it in (e.g. the code ran out): at the top of that card.
$personalAlert = ! empty($error) && $open === null && in_array($accountForm, ['profile', 'email_code'], true) ? $error : null;
$pageError     = ! empty($error) && $open === null && $personalAlert === null ? $error : null;
// "We sent a code…": the code box says it already.
$pageNotice    = ! empty($notice) && ! $pendingEmail ? $notice : null;

// Edit / Change: the demo lock, else disabled while an email change waits for its code.
$openAttr = static fn (): string => $lock !== '' ? $lock : ($pendingEmail ? ' disabled title="Confirm or cancel the email change first"' : '');
// Save buttons start disabled (the page script enables them); the demo lock keeps them disabled.
$saveAttr = static fn (): string => $lock !== '' ? $lock : ' disabled';

$alertIcon = '<svg class="sa-alert-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true" focusable="false"><circle cx="12" cy="12" r="9"/><path d="M12 7.5v5.5"/><path d="M12 16.5h.01"/></svg>';
$alert = static fn (string $message, string $id): string => '<div class="sa-alert" id="' . $id . '" role="alert">' . $alertIcon . '<span>' . esc($message) . '</span></div>';
?>

<link href="/assets/css/staff-account.css" rel="stylesheet">
<link href="/assets/css/pin-setup.css" rel="stylesheet">

<div class="page-wrap sa-page">
    <?php if ($pageError !== null): ?><div class="alert alert-danger"><?= esc($pageError) ?></div><?php endif; ?>
    <?php if ($pageNotice !== null): ?><div class="alert alert-info"><?= esc($pageNotice) ?></div><?php endif; ?>

    <div class="sa-layout" id="saLayout">
        <?php // Left: who you are. ?>
        <section class="sa-card sa-who" id="saWho" aria-label="Your account">
            <div class="sa-avatar" role="img" aria-label="<?= esc($fullName, 'attr') ?>"><span aria-hidden="true"><?= esc(initials($fullName)) ?></span></div>
            <div class="sa-who-name"><?= esc($fullName) ?></div>
            <span class="sa-role-pill">Staff</span>
            <hr class="sa-who-divider">
            <dl class="sa-facts">
                <div><dt>Account status</dt><dd><span class="sa-status <?= $isActive ? 'is-active' : 'is-inactive' ?>"><?= $isActive ? 'Active' : 'Inactive' ?></span></dd></div>
                <div><dt>Member since</dt><dd><?= ! empty($account['created_at']) ? esc(date('F j, Y', strtotime($account['created_at']))) : '—' ?></dd></div>
                <div><dt>Last sign-in</dt><dd id="saLastSignIn"><?= esc($lastSignIn) ?></dd></div>
            </dl>
        </section>

        <div class="sa-main">
            <?php // ------------------------------------------------ Personal information ?>
            <section class="sa-card" id="saPersonal" aria-labelledby="saPersonalTitle">
                <div class="sa-head">
                    <h2 class="sa-title" id="saPersonalTitle">Personal information</h2>
                    <button type="button" class="sa-btn-outline" id="saEditBtn" aria-expanded="<?= $open === 'personal' ? 'true' : 'false' ?>" aria-controls="saPersonalForm"<?= $open === 'personal' ? ' hidden' : '' ?><?= $openAttr() ?>><?= view('partials/_pen_icon', ['penIconSize' => 16], ['saveData' => false]) ?>Edit</button>
                </div>

                <?php if ($personalAlert !== null): ?><div data-sa-open><?= $alert($personalAlert, 'saPersonalAlert') ?></div><?php endif; ?>

                <dl class="sa-rows" id="saPersonalView" data-sa-view<?= $open === 'personal' ? ' hidden' : '' ?>>
                    <div class="sa-row"><dt class="sa-row-label">Full name</dt><dd class="sa-row-value"><?= $fullName !== '' ? esc($fullName) : '<span class="sa-empty">—</span>' ?></dd></div>
                    <div class="sa-row"><dt class="sa-row-label">Contact number</dt><dd class="sa-row-value"><?= $phone !== '' ? esc(StaffPhone::display($phone)) : '<span class="sa-empty">Not added yet</span>' ?></dd></div>
                    <div class="sa-row"><dt class="sa-row-label">Email</dt><dd class="sa-row-value"><?= $email !== '' ? esc($email) : '<span class="sa-empty">Not added yet</span>' ?><?php if ($pendingEmail): ?><span class="sa-pill-wait">Waiting for code</span><?php endif; ?></dd></div>
                </dl>

                <?php if ($pendingEmail): ?>
                <?php // The new email waits for the code sent to it (AccountController::confirmEmail). ?>
                <div class="sa-panel" id="saCodeBox" data-sa-open>
                    <h3 class="sa-panel-title">Confirm your new email</h3>
                    <p class="sa-panel-sub">We sent a 6-digit code to <strong><?= esc($pendingEmail) ?></strong>. It expires in 10 minutes. Your current email stays until you confirm.</p>
                    <?php if ($open === 'code'): ?><?= $alert($error, 'acctCodeAlert') ?><?php endif; ?>
                    <form method="post" action="<?= site_url('staff/account/email/confirm') ?>" class="sa-form" id="saCodeForm" data-submit-once data-busy-label="Confirming…">
                        <?= csrf_field() ?>
                        <div class="sa-field">
                            <label for="acctCode">Code</label>
                            <div class="sa-control">
                                <input id="acctCode" name="code" type="text" class="sa-short sa-code" inputmode="numeric" pattern="\d{6}" maxlength="6" required autocomplete="one-time-code" aria-describedby="acctCodeHint<?= $open === 'code' ? ' acctCodeAlert' : '' ?>"<?= $open === 'code' ? ' aria-invalid="true"' : '' ?>>
                                <div class="sa-hint" id="acctCodeHint" aria-live="polite"><span id="acctCodeCount">0</span> of 6 digits</div>
                            </div>
                        </div>
                        <div class="sa-foot">
                            <button type="submit" class="sa-cancel" form="cancelEmailForm" formnovalidate>Cancel change</button>
                            <button type="submit" class="btn btn-success sa-save" id="acctCodeSave"<?= $saveAttr() ?>>Confirm email</button>
                        </div>
                    </form>
                    <form id="cancelEmailForm" method="post" action="<?= site_url('staff/account/email/cancel') ?>"><?= csrf_field() ?></form>
                </div>
                <?php endif; ?>

                <?php // Name, contact number and email (AccountController::updateProfile). The current password is asked for only for a new email. ?>
                <form method="post" action="<?= site_url('staff/account/profile') ?>" class="sa-form" id="saPersonalForm" data-sa-open data-submit-once data-busy-label="Saving…"<?= $open === 'personal' ? '' : ' hidden' ?>>
                    <?= csrf_field() ?>
                    <?= view('partials/_username_hint', ['username' => $username], ['saveData' => false]) ?>
                    <?php if ($open === 'personal'): ?><?= $alert($error, 'saPersonalFormAlert') ?><?php endif; ?>
                    <div class="sa-field">
                        <div class="sa-label-row">
                            <label for="acctName">Full name</label>
                            <small class="sa-count" id="acctNameCount"><?= mb_strlen($fullName) ?> / 100</small>
                        </div>
                        <div class="sa-control">
                            <input id="acctName" name="full_name" value="<?= esc($fullName, 'attr') ?>" data-original="<?= esc($fullName, 'attr') ?>" autocomplete="name" required aria-describedby="acctNameCount acctNameErr">
                            <div class="sa-error" id="acctNameErr" role="alert"></div>
                        </div>
                    </div>
                    <div class="sa-field">
                        <label for="acctPhone">Contact number</label>
                        <div class="sa-control">
                            <input id="acctPhone" name="phone" value="<?= esc($phone, 'attr') ?>" data-original="<?= esc($phone, 'attr') ?>" maxlength="20" inputmode="tel" autocomplete="tel" aria-describedby="acctPhoneHint acctPhoneErr">
                            <div class="sa-hint" id="acctPhoneHint">Example: 0917 123 4567</div>
                            <div class="sa-error" id="acctPhoneErr" role="alert"></div>
                        </div>
                    </div>
                    <div class="sa-field">
                        <label for="acctEmail">Email</label>
                        <div class="sa-control">
                            <input id="acctEmail" name="email" type="email" value="<?= esc($email, 'attr') ?>" data-original="<?= esc($email, 'attr') ?>" maxlength="100" required autocomplete="email" aria-describedby="acctEmailHint">
                            <div class="sa-hint" id="acctEmailHint">A new address gets a 6-digit code to confirm it.</div>
                        </div>
                    </div>
                    <div class="sa-field" id="acctProfilePwField" hidden>
                        <label for="acctProfilePw">Current password</label>
                        <div class="sa-control">
                            <input id="acctProfilePw" name="current_password" type="password" autocomplete="current-password" aria-describedby="acctProfilePwHint">
                            <div class="sa-hint" id="acctProfilePwHint">Shown only when you change your email.</div>
                        </div>
                    </div>
                    <div class="sa-foot">
                        <button type="button" class="sa-cancel" id="saPersonalCancel">Cancel</button>
                        <button type="submit" class="btn btn-success sa-save" id="acctProfileSave"<?= $saveAttr() ?>>Save changes</button>
                    </div>
                </form>
            </section>

            <?php // ------------------------------------------------ Sign-in & security ?>
            <section class="sa-card" id="saSecurity" aria-labelledby="saSecurityTitle">
                <div class="sa-head"><h2 class="sa-title" id="saSecurityTitle">Sign-in &amp; security</h2></div>
                <p class="sa-sub">Changing your password or checkout PIN needs your current password. The owner is notified when you change your password.</p>

                <div class="sa-items">
                    <div class="sa-item">
                        <div class="sa-row"><div class="sa-row-label">Username</div><div class="sa-row-value"><?= $username !== '' ? esc($username) : '—' ?> <span class="sa-muted">· Set by the owner</span></div></div>
                    </div>

                    <?php // Password (AccountController::changePassword). ?>
                    <div class="sa-item">
                        <div class="sa-row has-action">
                            <div class="sa-row-label">Password</div>
                            <div class="sa-row-value"><span class="sa-dots" role="img" aria-label="Hidden">••••••••</span></div>
                            <div class="sa-row-action"><button type="button" class="sa-btn-outline sa-btn-sm" id="saPwBtn" aria-expanded="<?= $open === 'password' ? 'true' : 'false' ?>" aria-controls="saPwPanel" aria-label="Change password" data-label="Change"<?= $openAttr() ?>><?= $open === 'password' ? 'Close' : 'Change' ?></button></div>
                        </div>
                        <div class="sa-panel" id="saPwPanel" data-sa-open<?= $open === 'password' ? '' : ' hidden' ?>>
                            <form method="post" action="<?= site_url('staff/account/password') ?>" class="sa-form" id="saPwForm" data-submit-once data-busy-label="Saving…">
                                <?= csrf_field() ?>
                                <?= view('partials/_username_hint', ['username' => $username], ['saveData' => false]) ?>
                                <?php if ($open === 'password'): ?><?= $alert($error, 'saPwAlert') ?><?php endif; ?>
                                <div class="sa-field">
                                    <label for="acctNew">New password</label>
                                    <div class="sa-control">
                                        <input id="acctNew" name="new_password" type="password" placeholder="<?= esc(PasswordPolicy::HINT, 'attr') ?>" required autocomplete="new-password" aria-describedby="acctNewErr">
                                        <div class="sa-error" id="acctNewErr" role="alert"></div>
                                    </div>
                                </div>
                                <div class="sa-field">
                                    <label for="acctConfirm">Repeat new password</label>
                                    <div class="sa-control">
                                        <input id="acctConfirm" name="confirm_password" type="password" required autocomplete="new-password" aria-describedby="acctConfirmErr acctConfirmHint">
                                        <div class="sa-error" id="acctConfirmErr" role="alert"></div>
                                        <div class="sa-hint" id="acctConfirmHint">Can't be your current password or one of your last 3. The owner is notified.</div>
                                    </div>
                                </div>
                                <?php if (! empty($suggestion) && $open === 'password'): ?>
                                <div class="sa-suggest">
                                    <span>Try this one:</span> <code><?= esc($suggestion) ?></code>
                                    <button type="button" class="sa-btn-outline sa-btn-sm" id="useSuggestion" data-value="<?= esc($suggestion, 'attr') ?>">Use this</button>
                                </div>
                                <?php endif; ?>
                                <div class="sa-field">
                                    <label for="acctCurrent">Current password</label>
                                    <div class="sa-control">
                                        <input id="acctCurrent" name="current_password" type="password" required autocomplete="current-password">
                                    </div>
                                </div>
                                <div class="sa-foot">
                                    <button type="button" class="sa-cancel" id="saPwCancel">Cancel</button>
                                    <button type="submit" class="btn btn-success sa-save" id="acctPwSave"<?= $saveAttr() ?>>Save password</button>
                                </div>
                            </form>
                        </div>
                    </div>

                    <?php // Checkout PIN (App\Libraries\PosPin, AccountController::setPin): only its hash is kept, every box is empty when drawn. ?>
                    <div class="sa-item">
                        <div class="sa-row has-action">
                            <div class="sa-row-label">Checkout PIN</div>
                            <div class="sa-row-value">
                                <?php if ($hasPin): ?>
                                    <span class="sa-pill-set">Set</span><?php if (! empty($account['pos_pin_set_at'])): ?><span class="sa-pin-date"><?= esc(date('M j, Y', strtotime($account['pos_pin_set_at']))) ?></span><?php endif; ?>
                                <?php else: ?>
                                    <span class="sa-empty">Not set yet</span>
                                    <?php if ($pinReset): ?><span class="sa-reset-note">The owner reset your PIN. Set a new one before your next sale.</span><?php endif; ?>
                                <?php endif; ?>
                            </div>
                            <div class="sa-row-action"><button type="button" class="sa-btn-outline sa-btn-sm" id="saPinBtn" aria-expanded="<?= $open === 'pin' ? 'true' : 'false' ?>" aria-controls="saPinPanel" aria-label="<?= $hasPin ? 'Change checkout PIN' : 'Set up checkout PIN' ?>" data-label="<?= $hasPin ? 'Change' : 'Set up' ?>"<?= $openAttr() ?>><?= $open === 'pin' ? 'Close' : ($hasPin ? 'Change' : 'Set up') ?></button></div>
                        </div>
                        <div class="sa-panel" id="saPinPanel" data-sa-open<?= $open === 'pin' ? '' : ' hidden' ?>>
                            <form method="post" action="<?= site_url('staff/account/pin') ?>" class="sa-form" id="acctPinSetup" data-submit-once data-busy-label="Saving…">
                                <?= csrf_field() ?>
                                <?= view('partials/_username_hint', ['username' => $username, 'name' => 'pin_account'], ['saveData' => false]) ?>
                                <p class="sa-panel-sub" id="acctPinTitle"><?= $hasPin ? 'Change your checkout PIN.' : 'Set up your checkout PIN.' ?> You'll type it at every checkout. Only you should know it.</p>
                                <?php if ($open === 'pin'): ?><?= $alert($pinError, 'acctPinAlert') ?><?php endif; ?>
                                <?php $pinBad = static fn (string $field): string => $open === 'pin' && $pinErrorField === $field ? ' aria-invalid="true"' : ''; ?>
                                <div class="sa-field">
                                    <label for="acctPin">New PIN</label>
                                    <div class="sa-control">
                                        <input id="acctPin" name="<?= PosPin::NEW_FIELD ?>" type="password" class="sa-short sa-pin" inputmode="numeric" pattern="\d{4}" minlength="4" maxlength="4" placeholder="••••" required autocomplete="new-password" data-pin-input data-no-pw-toggle<?= $pinBad(PosPin::NEW_FIELD) ?>>
                                    </div>
                                </div>
                                <div class="sa-field">
                                    <label for="acctPin2">Repeat PIN</label>
                                    <div class="sa-control">
                                        <input id="acctPin2" name="<?= PosPin::REPEAT_FIELD ?>" type="password" class="sa-short sa-pin" inputmode="numeric" pattern="\d{4}" minlength="4" maxlength="4" placeholder="••••" required autocomplete="new-password" data-pin-input data-no-pw-toggle<?= $pinBad(PosPin::REPEAT_FIELD) ?>>
                                    </div>
                                </div>
                                <div class="sa-pin-checklist">
                                    <?= view('partials/_pin_checklist', ['pinId' => 'acctPin', 'repeatId' => 'acctPin2', 'passwordId' => 'acctPinPassword', 'saveId' => 'acctPinSave', 'phone' => $phone !== '' ? $phone : null], ['saveData' => false]) ?>
                                </div>
                                <div class="sa-field">
                                    <label for="acctPinPassword">Current password</label>
                                    <div class="sa-control">
                                        <input id="acctPinPassword" name="current_password" type="password" required autocomplete="current-password"<?= $pinBad('current_password') ?>>
                                    </div>
                                </div>
                                <div class="sa-foot">
                                    <button type="button" class="sa-cancel" id="saPinCancel">Cancel</button>
                                    <button type="submit" class="btn btn-success sa-save" id="acctPinSave"<?= $saveAttr() ?>>Save PIN</button>
                                </div>
                            </form>
                        </div>
                    </div>
                </div>
            </section>
        </div>
    </div>
</div>

<script src="/assets/js/pin-checklist.js" defer></script>
<script>
(function () {
    // One section open at a time: Personal information (Edit), a Sign-in & security row (Change), or
    // an email change waiting for its code. While one is open every other Edit / Change is disabled.
    // The server makes every check again; these only keep Save disabled until it can be used.
    var root = document.getElementById('saLayout'), who = document.getElementById('saWho');
    var oneColumn = window.matchMedia('(max-width: 1100px)');
    var pending = !!document.getElementById('saCodeBox');
    var sections = [];

    var anyOpen = function () {
        return [].some.call(root.querySelectorAll('[data-sa-open]'), function (el) { return !el.hidden; });
    };

    // The left card keeps its view-mode height while a section is open: measured with every section
    // closed (.is-measuring, one moment, never painted) and set as an inline height. One column: none.
    var syncWho = function () {
        who.style.height = '';
        who.classList.remove('is-locked');
        if (oneColumn.matches || !anyOpen()) { return; }
        root.classList.add('is-measuring');
        var h = who.getBoundingClientRect().height;
        root.classList.remove('is-measuring');
        who.style.height = h + 'px';
        who.classList.add('is-locked');
    };

    var lockOthers = function () {
        var open = null;
        sections.forEach(function (s) { if (s.isOpen()) { open = s; } });
        sections.forEach(function (s) {
            if (s.fixed) { return; } // demo lock, or an email change waiting for its code
            var locked = !!open && open !== s;
            s.toggle.disabled = locked;
            if (locked) { s.toggle.title = 'Save or cancel the open section first'; } else { s.toggle.removeAttribute('title'); }
        });
    };

    // A form back to how the page drew it: saved values, empty password / PIN boxes, no messages.
    var resetForm = function (form) {
        form.querySelectorAll('input[data-original]').forEach(function (i) { i.value = i.dataset.original; });
        form.querySelectorAll('input[type=password], input[data-pin-input]').forEach(function (i) {
            i.value = '';
            if (i.hasAttribute('data-pin-input')) { i.dispatchEvent(new Event('input', { bubbles: true })); }
        });
        form.querySelectorAll('[aria-invalid="true"]').forEach(function (i) { i.removeAttribute('aria-invalid'); });
        form.querySelectorAll('.is-invalid').forEach(function (i) { i.classList.remove('is-invalid'); });
        form.querySelectorAll('.sa-error').forEach(function (e) { e.textContent = ''; });
        form.querySelectorAll('.sa-alert, .sa-suggest').forEach(function (e) { e.remove(); });
    };

    // toggle: the Edit / Change button; part: what it opens; first: the field that gets focus.
    function section(toggle, part, first, isRow, onChange) {
        var form = part.tagName === 'FORM' ? part : part.querySelector('form');
        var view = isRow ? null : document.getElementById('saPersonalView');
        var s = { toggle: toggle, fixed: toggle.disabled, isOpen: function () { return !part.hidden; } };
        var show = function (opening) {
            part.hidden = !opening;
            toggle.setAttribute('aria-expanded', opening ? 'true' : 'false');
            if (isRow) { toggle.textContent = opening ? 'Close' : toggle.dataset.label; } else { toggle.hidden = opening; view.hidden = opening; }
            lockOthers();
            syncWho();
            if (opening) { document.getElementById(first).focus(); } else { toggle.focus(); }
        };
        s.close = function () { resetForm(form); if (onChange) { onChange(); } show(false); };
        toggle.addEventListener('click', function () { if (s.isOpen()) { s.close(); } else { show(true); } });
        form.querySelector('.sa-cancel').addEventListener('click', s.close);
        sections.push(s);
        return s;
    }

    // ---------------------------------------------------- Personal information
    var name = document.getElementById('acctName'), nameCount = document.getElementById('acctNameCount'), nameErr = document.getElementById('acctNameErr');
    var phone = document.getElementById('acctPhone'), email = document.getElementById('acctEmail');
    var pwField = document.getElementById('acctProfilePwField'), profilePw = document.getElementById('acctProfilePw');
    var profileSave = document.getElementById('acctProfileSave'), profileSaveFixed = profileSave.disabled && profileSave.dataset.demoLocked === '1';
    var NAME_MAX = 100;
    var phoneErr = document.getElementById('acctPhoneErr'), PHONE_MSG = <?= json_encode(StaffPhone::MESSAGE) ?>;
    // Empty, or 09XXXXXXXXX / +63 9XXXXXXXXX with spaces or hyphens (StaffPhone::normalise()).
    var phoneOk = function (v) {
        v = v.trim();
        if (v === '') { return true; }
        if (!/^[0-9 +\-]+$/.test(v)) { return false; }
        var d = v.replace(/[ \-]/g, '');
        if (d.indexOf('+63') === 0) { d = '0' + d.slice(3); }
        return /^09\d{9}$/.test(d);
    };
    var emailChanged = function () { return email.value.trim().toLowerCase() !== (email.dataset.original || '').trim().toLowerCase(); };
    var syncPersonal = function () {
        var len = [...name.value].length, over = len > NAME_MAX, empty = name.value.trim() === '';
        nameCount.textContent = len + ' / ' + NAME_MAX;
        nameCount.classList.toggle('is-near', len >= 90 && !over);
        nameCount.classList.toggle('is-over', over);
        var msg = over ? 'Your name can be up to 100 characters.' : (empty ? 'Enter your full name.' : '');
        if (nameErr.textContent !== msg) { nameErr.textContent = msg; }
        name.classList.toggle('is-invalid', msg !== '');
        // The current password: only for a new email (the server asks for it then too).
        var newEmail = emailChanged();
        pwField.hidden = !newEmail;
        profilePw.required = newEmail;
        if (!newEmail) { profilePw.value = ''; }
        // The contact number: the server's rule (App\Libraries\StaffPhone), checked only once it is changed.
        var phoneChanged = phone.value.trim() !== phone.dataset.original.trim();
        var phoneMsg = phoneChanged && !phoneOk(phone.value) ? PHONE_MSG : '';
        if (phoneErr.textContent !== phoneMsg) { phoneErr.textContent = phoneMsg; }
        phone.classList.toggle('is-invalid', phoneMsg !== '');
        var changed = name.value.trim() !== name.dataset.original.trim() || phoneChanged || newEmail;
        if (!profileSaveFixed && !document.getElementById('saPersonalForm').hasAttribute('aria-busy')) {
            profileSave.disabled = !changed || msg !== '' || phoneMsg !== '' || (newEmail && profilePw.value === '');
        }
    };
    document.getElementById('saPersonalForm').addEventListener('input', syncPersonal);
    section(document.getElementById('saEditBtn'), document.getElementById('saPersonalForm'), 'acctName', false, syncPersonal);

    // ---------------------------------------------------- the code for a new email
    var code = document.getElementById('acctCode');
    if (code) {
        var codeSave = document.getElementById('acctCodeSave'), codeSaveFixed = codeSave.dataset.demoLocked === '1';
        var syncCode = function () {
            var digits = code.value.replace(/\D/g, '').slice(0, 6); // typing and pasting: digits only
            if (code.value !== digits) { code.value = digits; }
            document.getElementById('acctCodeCount').textContent = digits.length;
            if (!codeSaveFixed && !document.getElementById('saCodeForm').hasAttribute('aria-busy')) { codeSave.disabled = digits.length !== 6; }
        };
        code.addEventListener('input', function () { code.removeAttribute('aria-invalid'); syncCode(); });
        syncCode();
    }

    // ---------------------------------------------------- Password
    var newPw = document.getElementById('acctNew'), repeatPw = document.getElementById('acctConfirm'), currentPw = document.getElementById('acctCurrent');
    var pwSave = document.getElementById('acctPwSave'), pwSaveFixed = pwSave.dataset.demoLocked === '1';
    var syncPassword = function () {
        var weak = newPw.value.length < 8 || !/[A-Za-z]/.test(newPw.value) || !/\d/.test(newPw.value);
        var mismatch = repeatPw.value !== newPw.value;
        var weakMsg = newPw.value !== '' && weak ? 'Use at least 8 characters with a letter and a number.' : '';
        var matchMsg = repeatPw.value !== '' && mismatch ? "Passwords don't match." : '';
        document.getElementById('acctNewErr').textContent = weakMsg;
        document.getElementById('acctConfirmErr').textContent = matchMsg;
        newPw.classList.toggle('is-invalid', weakMsg !== '');
        repeatPw.classList.toggle('is-invalid', matchMsg !== '');
        if (!pwSaveFixed && !document.getElementById('saPwForm').hasAttribute('aria-busy')) {
            pwSave.disabled = weak || mismatch || currentPw.value === '';
        }
    };
    document.getElementById('saPwForm').addEventListener('input', syncPassword);
    section(document.getElementById('saPwBtn'), document.getElementById('saPwPanel'), 'acctNew', true, syncPassword);

    // "Use this": fills the suggested password into both password fields (no reload).
    var btn = document.getElementById('useSuggestion');
    if (btn) {
        btn.addEventListener('click', function () {
            ['acctNew', 'acctConfirm'].forEach(function (id) { document.getElementById(id).value = btn.dataset.value; });
            syncPassword();
            document.getElementById('acctNew').focus();
        });
    }

    // ---------------------------------------------------- Checkout PIN (digits, checklist and Save: pin-checklist.js)
    section(document.getElementById('saPinBtn'), document.getElementById('saPinPanel'), 'acctPin', true, null);

    // ---------------------------------------------------- start
    if (pending) { sections.forEach(function (s) { s.fixed = true; }); }
    syncPersonal();
    syncPassword();
    lockOthers();
    syncWho();
    var reSync = function () { syncWho(); };
    window.addEventListener('resize', reSync);
    if (oneColumn.addEventListener) { oneColumn.addEventListener('change', reSync); }
    // A section the server reopened after an error: its first box gets focus.
    var refused = root.querySelector('.sa-alert');
    var box = refused && refused.closest('.sa-panel, .sa-form');
    var first = box && box.querySelector('input:not([type=hidden]):not([tabindex="-1"])');
    if (first) { first.focus(); }
})();
</script>

<?= $this->endSection() ?>
