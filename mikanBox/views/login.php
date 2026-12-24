<?php
defined('MIKANBOX') or die();
// Sign-in screen (flat edition). Included by admin.php for visitors who are not signed in.
// Expects: $loginError, $installedVersion, $settings, $isInitialSetup, $deviceMode.
$e = static fn($value) => htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
$local = $isInitialSetup && mikanBoxIsLocalRequest(); // this computer itself: no token, device name optional
if (!$local) mikanBoxSetupTokenEnsureFolder();
$setupState = $local ? 'ready' : ($deviceMode || file_exists(mikanBoxDeviceStoreFile()) ? mikanBoxDeviceTokenState() : mikanBoxSetupTokenState());
$inputStyle = 'padding: 10px; border-radius: 4px; border: 1px solid #d1d5db; font-size: 0.9rem;';
$buttonStyle = 'width: 100%; padding: 10px; font-size: 0.95rem; margin-top: 10px;';
$tokenField = static function () use ($e, $inputStyle) { ?>
    <input type="password" name="setup_token" autocomplete="off" required placeholder="<?= $e(t('device_label_setup_token')) ?>" style="<?= $inputStyle ?>">
<?php };
$deviceField = static function () use ($e, $inputStyle, $local) { ?>
    <input type="text" name="device_name" maxlength="60" <?= $local ? '' : 'required' ?> placeholder="<?= $e($local ? t('device_default_name') : t('device_label_name')) ?>" style="<?= $inputStyle ?>">
<?php };
// Shown whenever no usable setup token exists.
$tokenProblem = static function () use ($e, $setupState) {
    if ($setupState === 'weak') $text = t('device_token_weak', MIKANBOX_SETUP_TOKEN_MIN_LENGTH);
    else $text = $setupState === 'used' ? t('device_token_used') : t('flat_token_missing');
    echo '<div class="error">' . $e($text) . '</div>';
};
?>
<!DOCTYPE html>
<html lang="<?= getSystemLanguage() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title><?= mikanBoxAdminTitle($settings ?? [], t('admin_login')) ?></title>
    <link href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:opsz,wght,FILL,GRAD@24,400,0,0&display=block" rel="stylesheet">
    <link rel="stylesheet" href="admin.css?v=<?= $installedVersion ?>">
    <style>
        .auth-choice label { display: block; text-align: left; margin: 8px 0; font-size: 0.85rem; line-height: 1.5; cursor: pointer; }
        .auth-choice .auth-desc { display: block; font-weight: normal; color: #777; }
        .auth-form { display: flex; flex-direction: column; gap: 10px; }
        /* The chosen method shows its own form (no script needed). */
        #choose-password:not(:checked) ~ .form-password, #choose-device:not(:checked) ~ .form-device { display: none; }
        .auth-radio { position: absolute; opacity: 0; pointer-events: none; }
        .auth-choice .auth-option { border: 1px solid #d1d5db; border-radius: 6px; padding: 10px 12px; }
        #choose-password:checked ~ .auth-choice .opt-password, #choose-device:checked ~ .auth-choice .opt-device { border-color: #2563eb; background: #eff6ff; }
        #choose-password:focus-visible ~ .auth-choice .opt-password, #choose-device:focus-visible ~ .auth-choice .opt-device { outline: 2px solid #2563eb; }
    </style>
</head>
<body class="login-body">
    <div class="login-box">
        <div class="login-title"><span>🍊</span><span>mikanBox flat</span></div>
        <?php if (!empty($loginError)) echo '<div class="error" role="alert">' . $e($loginError) . '</div>'; ?>

        <?php if ($isInitialSetup): ?>
            <p><strong><?= t('hint_initial_setup') ?></strong></p>
            <?php if ($setupState === 'ready'): ?>
                <p><?= $e(t('auth_setup_choose')) ?></p>
                <input type="radio" name="choose" id="choose-password" class="auth-radio" checked>
                <input type="radio" name="choose" id="choose-device" class="auth-radio">
                <div class="auth-choice">
                    <label for="choose-password" class="auth-option opt-password"><strong><?= $e(t('auth_method_password')) ?></strong><span class="auth-desc"><?= $e(t('auth_method_password_desc')) ?></span></label>
                    <label for="choose-device" class="auth-option opt-device"><strong><?= $e(t('auth_method_device')) ?></strong><span class="auth-desc"><?= $e(t('auth_method_device_desc')) ?></span></label>
                </div>
                <form method="post" class="auth-form form-password">
                    <?= mikanBoxPreAuthCsrfField() ?>
                    <?php require __DIR__ . '/site-sections/password-account.php'; ?>
                    <input type="hidden" name="login_action" value="set_initial_password">
                    <?php if (!$local) $tokenField(); ?>
                    <input type="password" name="new_password" autocomplete="new-password" minlength="7" placeholder="<?= $e(t('admin_new_password')) ?>" required style="<?= $inputStyle ?>">
                    <button type="submit" class="btn btn-blue" style="<?= $buttonStyle ?>"><?= $e(t('btn_set_password')) ?></button>
                </form>
                <form method="post" class="auth-form form-device">
                    <?= mikanBoxPreAuthCsrfField() ?>
                    <input type="hidden" name="login_action" value="setup_device">
                    <?php if (!$local) $tokenField(); ?>
                    <button type="submit" class="btn btn-blue" style="<?= $buttonStyle ?>"><?= $e(t('device_btn_register')) ?></button>
                </form>
            <?php else: ?>
                <?php $tokenProblem(); ?>
            <?php endif; ?>

        <?php elseif ($deviceMode): ?>
            <?php $hasDevices = mikanBoxDeviceActiveCount() > 0; ?>
            <?php if ($hasDevices): ?>
                <p><?= $e(t('auth_unregistered_intro')) ?></p>
                <form method="post" class="auth-form">
                    <?= mikanBoxPreAuthCsrfField() ?>
                    <input type="hidden" name="login_action" value="claim">
                    <input type="text" name="code" autocomplete="off" required autofocus placeholder="XXXXX-XXXXX" style="<?= $inputStyle ?>">
                    <?php $deviceField(); ?>
                    <button type="submit" class="btn btn-blue" style="<?= $buttonStyle ?>"><?= $e(t('device_btn_register')) ?></button>
                </form>
            <?php endif; ?>
            <details style="margin-top: 18px;"<?= $hasDevices ? '' : ' open' ?>>
                <summary style="cursor: pointer; font-size: 0.85rem;"><?= $e(t('device_recovery_summary')) ?></summary>
                <p style="font-size: 0.82rem; color: var(--text-sub); line-height: 1.4;"><?= $e(t('device_recovery_intro')) ?></p>
                <?php if ($setupState === 'ready'): ?>
                    <form method="post" class="auth-form">
                        <?= mikanBoxPreAuthCsrfField() ?>
                        <input type="hidden" name="login_action" value="recover">
                        <?php $tokenField(); ?>
                        <?php $deviceField(); ?>
                        <button type="submit" class="btn btn-blue" style="<?= $buttonStyle ?>"><?= $e(t('device_btn_recover')) ?></button>
                    </form>
                <?php else: ?>
                    <?php $tokenProblem(); ?>
                <?php endif; ?>
            </details>

        <?php else: ?>
            <form method="post">
                <?php require __DIR__ . '/site-sections/password-account.php'; ?>
                <input type="hidden" name="login_action" value="login">
                <input type="password" name="password" autocomplete="current-password" placeholder="<?= $e(t('admin_password')) ?>" required autofocus>
                <button type="submit"><?= t('btn_login') ?></button>
            </form>
            <p class="login-hint">
                <?= t('admin_forgot_password_flat') ?><br>
                <?= t('admin_forgot_password_hint_flat') ?>
            </p>
        <?php endif; ?>
    </div>
</body>
</html>
