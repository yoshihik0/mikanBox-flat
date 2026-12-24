<?php
defined('MIKANBOX') or die();
// Sign-in method (flat edition): one box for the method in use, with switching to the other one
// folded under it (the same box as "Add a key"). Included by views/site.php.
// The device screen itself is shared with the SQLite edition.
$e = static fn($value) => htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
$authDevices = mikanBoxDeviceMode();
$authUntil = $authDevices ? 0 : mikanBoxDeviceMigrationUntil((string)($GLOBALS['mikanbox_settings']['password_hash'] ?? ''));
$me = ($authDevices || $authUntil) ? mikanBoxCurrentDevice() : null;
$titleStyle = 'font-size: 1rem; margin: 0 0 15px; color: var(--text);';
$subheadStyle = 'font-size: 0.95rem; margin: 20px 0 12px; color: var(--text); border-bottom: 1px solid #e2e8f0; padding-bottom: 5px;';
$switchBoxStyle = 'margin-bottom: 0; border: 1px solid #e2e8f0; border-radius: 8px; background: #fafafa;';
$switchSummaryStyle = 'padding: 10px 15px; cursor: pointer; display: flex; align-items: center; justify-content: space-between; border-bottom: none; background: transparent;';
$switchBodyStyle = 'padding: 15px; border-top: 1px solid #e2e8f0; background: #fff; border-bottom-left-radius: 8px; border-bottom-right-radius: 8px;';
$accountHintClass = 'sub-text sub-text-block';
$switchSummary = static function (string $label) use ($switchSummaryStyle, $e): string {
    return '<summary class="header section-header accordion-summary" style="' . $switchSummaryStyle . '">'
        . '<h3 style="font-size: 0.95rem; margin: 0; color: var(--text); display: inline-flex; align-items: center; gap: 8px; pointer-events: none;">'
        . '<span class="material-symbols-outlined icon">swap_horiz</span> ' . $e($label) . '</h3><span class="accordion-arrow" style="font-size: 0.75rem; opacity: 0.5;">▼</span></summary>';
};
?>
    <div id="password">
        <div class="section-container section-tight">
            <details class="section-accordion"<?= !empty($_SESSION['device_code_flash']) ? ' open' : '' ?>>
                <summary class="header section-header accordion-summary">
                    <h2 class="accordion-title">
                        <?= $e(t('auth_section_title')) ?> <span class="accordion-arrow">▼</span>
                    </h2>
                </summary>
                <div class="editor-container editor-container-sub">
                    <div class="panel-card">
                        <h3 style="<?= $titleStyle ?>"><?= $e(t('auth_current_method', t($authUntil ? 'auth_method_migrating' : ($authDevices ? 'auth_method_device' : 'auth_method_password')))) ?></h3>
                    <?php if ($authUntil): ?>
                        <?php $askFirst = static fn(string $key) => ' data-confirm="' . $e(t($key)) . '" data-confirm-title="' . $e(t('auth_section_title')) . '" data-confirm-ok="' . $e(t('btn_ok')) . '"'; ?>
                        <p class="sub-text"><?= $e(t('auth_migrate_status', date('Y-m-d H:i', $authUntil))) ?></p>
                        <p class="sub-text"><?= $e(t('auth_migrate_steps')) ?></p>
                        <?php if ($me): ?>
                            <?php
                            $multiUser = false;
                            $deviceListOnly = true;
                            $protectStartingDevice = true;
                            $usersList = [['username' => '', 'display_name' => '']];
                            $deviceRefresh = '#password';
                            require __DIR__ . '/device-accounts-body.php';
                            ?>
                        <?php else: ?>
                            <form method="post" data-ajax data-refresh="#password">
                                <?= csrfField() ?><input type="hidden" name="save_action" value="register_device">
                                <button type="submit" class="btn btn-blue btn-small"><?= getIcon('add') ?> <?= $e(t('auth_register_this')) ?></button>
                            </form>
                        <?php endif; ?>
                        <?php if (($me['via'] ?? '') === 'setup'): ?>
                            <form method="post" data-ajax data-refresh="#password"<?= $askFirst('auth_confirm_finish') ?> style="margin-top: 20px;">
                                <?= csrfField() ?><input type="hidden" name="save_action" value="finish_migration">
                                <button type="submit" class="btn btn-blue btn-small"><?= $e(t('auth_migrate_finish')) ?></button>
                            </form>
                            <form method="post" data-ajax data-refresh="#password"<?= $askFirst('auth_confirm_cancel') ?> style="margin-top: 12px;">
                                <?= csrfField() ?><input type="hidden" name="save_action" value="cancel_migration">
                                <button type="submit" class="btn btn-gray btn-small"><?= $e(t('auth_migrate_cancel')) ?></button>
                            </form>
                        <?php else: ?>
                            <p class="sub-text"><?= $e(t('auth_migrate_first_device')) ?></p>
                            <form method="post" data-ajax data-refresh="#password"<?= $askFirst('auth_confirm_cancel') ?>>
                                <?= csrfField() ?><input type="hidden" name="save_action" value="cancel_migration">
                                <div class="form-group">
                                    <label><?= $e(t('label_current_password')) ?></label>
                                    <input type="password" required name="current_password" autocomplete="current-password" style="max-width:300px;">
                                </div>
                                <button type="submit" class="btn btn-gray btn-small"><?= $e(t('auth_migrate_cancel')) ?></button>
                            </form>
                        <?php endif; ?>
                    <?php elseif (!$authDevices): ?>
                        <form method="post">
                            <?php require __DIR__ . '/site-sections/password-account.php'; ?>
                            <input type="hidden" name="save_action" value="save_settings">
                            <?= csrfField() ?>
                            <h4 style="<?= $subheadStyle ?>"><?= $e(t('label_change_password')) ?></h4>
                            <div class="form-group">
                                <label><?= $e(t('label_current_password')) ?></label>
                                <input type="password" required name="current_password" autocomplete="current-password" style="max-width:300px;">
                            </div>
                            <div class="form-group">
                                <label><?= $e(t('admin_new_password')) ?></label>
                                <input type="password" required minlength="7" name="new_password" autocomplete="new-password" style="max-width:300px;">
                            </div>
                            <button type="submit" class="btn btn-blue btn-small"><?= getIcon('save') ?> <?= $e(t('btn_save')) ?></button>
                        </form>

                        <hr style="border: 0; border-top: 1px solid #e2e8f0; margin: 20px 0 15px;">
                        <details class="section-accordion" style="<?= $switchBoxStyle ?>">
                            <?= $switchSummary(t('auth_switch_to_device')) ?>
                            <div style="<?= $switchBodyStyle ?>">
                                <small class="sub-text sub-text-intro"><?= $e(t('auth_switch_to_device_intro')) ?></small>
                                <form method="post" data-ajax data-refresh="#password">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="save_action" value="switch_to_device">
                                    <div class="form-group">
                                        <label><?= $e(t('label_current_password')) ?></label>
                                        <input type="password" required name="current_password" autocomplete="current-password" style="max-width:300px;">
                                    </div>
                                    <button type="submit" class="btn btn-blue btn-small"><?= $e(t('auth_switch_to_device')) ?></button>
                                </form>
                            </div>
                        </details>
                    <?php elseif ($me): ?>
                        <?php
                        $multiUser = false;
                        $usersList = [['username' => '', 'display_name' => '']];
                        $deviceRefresh = '#password';
                        require __DIR__ . '/device-accounts-body.php';
                        $onProbation = mikanBoxDeviceOnProbation($me);
                        ?>

                        <hr style="border: 0; border-top: 1px solid #e2e8f0; margin: 20px 0 15px;">
                        <details class="section-accordion" style="<?= $switchBoxStyle ?>">
                            <?= $switchSummary(t('auth_switch_to_password')) ?>
                            <div style="<?= $switchBodyStyle ?>">
                                <small class="sub-text sub-text-intro"><?= $e(t('auth_switch_to_password_intro')) ?></small>
                                <?php if ($onProbation): ?><p class="error" role="status"><?= $e(t('err_device_probation', MIKANBOX_DEVICE_PROBATION_DAYS)) ?></p><?php endif; ?>
                                <form method="post" data-ajax data-refresh="#password" data-confirm="<?= $e(t('auth_confirm_switch_password')) ?>" data-confirm-title="<?= $e(t('auth_section_title')) ?>" data-confirm-ok="<?= $e(t('btn_ok')) ?>">
                                    <?php require __DIR__ . '/site-sections/password-account.php'; ?>
                                    <?= csrfField() ?>
                                    <input type="hidden" name="save_action" value="switch_to_password">
                                    <div class="form-group">
                                        <label><?= $e(t('admin_new_password')) ?></label>
                                        <input type="password" required minlength="7" name="new_password" autocomplete="new-password" style="max-width:300px;">
                                    </div>
                                    <button type="submit" class="btn btn-blue btn-small"<?= $onProbation ? ' disabled' : '' ?>><?= $e(t('auth_switch_to_password')) ?></button>
                                </form>
                            </div>
                        </details>
                    <?php endif; ?>
                    </div>
                </div>
            </details>
        </div>
    </div>
