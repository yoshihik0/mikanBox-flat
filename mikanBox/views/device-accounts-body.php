<?php
defined('MIKANBOX') or die();
// Devices (and, in the SQLite edition, users): the same screen for both PHP editions.
// SQLite includes it from views/device-accounts.php, flat from views/auth-section.php.
// Wording and structure follow mikanBox-cloud's "Devices and users" section.
// $deviceListOnly (flat, while moving to devices): the list without the rest.
// $protectStartingDevice (flat, same time): no stop button for the device that started the move.
// Expects: $multiUser, $usersList (flat: one entry with username ''), $deviceRefresh.
$me = mikanBoxCurrentDevice();
$e = static fn($value) => htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
$when = static fn($ts) => date('Y-m-d H:i', (int)$ts);
$devices = $me ? mikanBoxDeviceList() : [];
$devicesByUser = [];
foreach ($devices as $d) $devicesByUser[$d['username'] ?? ''][] = $d;
$codes = $me ? mikanBoxDeviceCodes() : [];
$deviceNames = [];
foreach ($devices as $d) $deviceNames[$d['id']] = $d['name'];
$probation = $me ? mikanBoxDeviceOnProbation($me) : false;
// A code is shown once, right under the button that issued it (the flash is consumed here).
$issued = is_array($_SESSION['device_code_flash'] ?? null) ? $_SESSION['device_code_flash'] : null;
unset($_SESSION['device_code_flash']);
$codeBox = static function (bool $invite) use ($issued, $e): string {
    if (!$issued || (bool)$issued['invite'] !== $invite) return '';
    return '<div class="issued-code" role="status"><div class="issued-code-value">' . $e($issued['code']) . '</div><div class="sub-text">' . $e(t('device_code_panel_note', $issued['invite'] ? MIKANBOX_DEVICE_INVITE_HOURS : MIKANBOX_DEVICE_CODE_HOURS)) . '</div></div>';
};
$headingStyle = 'font-size: 0.95rem; margin: 18px 0 12px; color: var(--text); border-bottom: 1px solid #e2e8f0; padding-bottom: 5px;';
$boxStyle = 'margin-top: 15px; margin-bottom: 15px; border: 1px solid #e2e8f0; border-radius: 8px; background: #fafafa;';
$boxSummaryStyle = 'padding: 10px 15px; cursor: pointer; display: flex; align-items: center; justify-content: space-between; border-bottom: none; background: transparent;';
$boxBodyStyle = 'padding: 15px; border-top: 1px solid #e2e8f0; background: #fff; border-bottom-left-radius: 8px; border-bottom-right-radius: 8px;';
?>
                    <?php $deviceListOnly = !empty($deviceListOnly); ?>
                    <?php if (!$deviceListOnly): ?><p class="sub-text sub-text-intro"><?= $e(t('device_section_intro')) ?></p><?php endif; ?>
                    <?php if ($probation): ?>
                        <p class="error" role="status"><?= $e(t('device_probation_notice', MIKANBOX_DEVICE_PROBATION_DAYS)) ?></p>
                    <?php endif; ?>

                    <!-- Users, each with their devices -->
                    <div id="users-list-wrap">
                        <h3 style="<?= $headingStyle ?>"><?= $e(t($multiUser ? 'device_users_devices_title' : 'device_col_device')) ?></h3>
                        <?php foreach ($usersList as $u): $isSelf = !$multiUser || $u['username'] === ($_SESSION['admin_username'] ?? ''); ?>
                            <div class="account-user">
                                <?php if ($multiUser): ?>
                                <div class="account-user-head">
                                    <span class="account-user-name"><?= $e($u['display_name']) ?><code><?= $e($u['username']) ?></code></span>
                                    <?php if (!$isSelf && count($usersList) > 1 && !$probation): ?>
                                        <form method="post" class="delete-user-form" data-display-name="<?= $e($u['display_name']) ?>">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="save_action" value="delete_user">
                                            <input type="hidden" name="username" value="<?= $e($u['username']) ?>">
                                            <button type="submit" class="btn btn-red btn-small"><?= $e(t('btn_delete')) ?></button>
                                        </form>
                                    <?php elseif ($isSelf): ?>
                                        <span class="sub-text"><?= $e(t('label_logged_in')) ?></span>
                                    <?php endif; ?>
                                </div>
                                <?php endif; ?>
                                <?php if (!empty($devicesByUser[$u['username']])): ?>
                                    <div class="account-table-wrap">
                                        <table class="account-table">
                                            <thead>
                                                <tr>
                                                    <th><?= $e(t('device_col_device')) ?></th>
                                                    <th><?= $e(t('device_col_added')) ?></th>
                                                    <th><?= $e(t('device_col_last_used')) ?></th>
                                                    <th><?= $e(t('device_col_expires')) ?></th>
                                                    <th></th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                <?php foreach ($devicesByUser[$u['username']] as $d): $isMe = $me && $d['id'] === $me['id']; ?>
                                                    <tr>
                                                        <td><?= $e($d['name']) ?><?php if ($isMe): ?> <span class="sub-text">(<?= $e(t('device_this_device')) ?>)</span><?php endif; ?></td>
                                                        <td><?= $e($when($d['created_at'])) ?></td>
                                                        <td><?= $e($when($d['last_used_at'])) ?></td>
                                                        <td><?= $e($when($d['expires_at'])) ?></td>
                                                        <td class="account-actions">
                                                            <?php if ($isMe || (!$probation && !(!empty($protectStartingDevice) && ($d['via'] ?? '') === 'setup'))): ?>
                                                                <form method="post" class="inline" data-ajax data-refresh="<?= $deviceRefresh ?>" data-confirm="<?= $e($isMe ? t('device_confirm_stop_self') : t('device_confirm_stop_other')) ?>" data-confirm-ok="<?= $e(t('btn_ok')) ?>">
                                                                    <?= csrfField() ?>
                                                                    <input type="hidden" name="save_action" value="device_revoke">
                                                                    <input type="hidden" name="device_id" value="<?= $e($d['id']) ?>">
                                                                    <button type="submit" class="btn btn-red btn-small"><?= $e(t('device_btn_stop')) ?></button>
                                                                </form>
                                                            <?php endif; ?>
                                                        </td>
                                                    </tr>
                                                <?php endforeach; ?>
                                            </tbody>
                                        </table>
                                    </div>
                                <?php else: ?>
                                    <p class="account-user-empty"><?= $e(t('device_no_devices')) ?></p>
                                <?php endif; ?>
                                <?php if ($multiUser && $isSelf): ?>
                                    <form method="post" class="account-name-form" data-ajax data-refresh="<?= $deviceRefresh ?>">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="save_action" value="update_my_account">
                                        <label for="my-display-name"><?= $e(t('device_display_name_label')) ?></label>
                                        <input type="text" id="my-display-name" name="display_name" required maxlength="120" value="<?= $e($u['display_name']) ?>">
                                        <button type="submit" class="btn btn-gray btn-small"><?= $e(t('btn_save')) ?></button>
                                    </form>
                                <?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                    </div>

                    <?php if (!$deviceListOnly): ?>
                    <!-- Add a device -->
                    <details class="section-accordion" style="<?= $boxStyle ?>"<?= $issued ? ' open' : '' ?>>
                        <summary class="header section-header accordion-summary" style="<?= $boxSummaryStyle ?>">
                            <h3 style="font-size: 0.95rem; margin: 0; color: var(--text); display: inline-flex; align-items: center; gap: 8px; pointer-events: none;">
                                <?= getIcon('add') ?> <?= $e(t('device_add_summary')) ?>
                            </h3>
                            <span class="accordion-arrow" style="font-size: 0.75rem; opacity: 0.5;">▼</span>
                        </summary>
                        <div style="<?= $boxBodyStyle ?>">
                            <p class="sub-text"><?= $e(t($multiUser ? 'device_add_intro' : 'auth_add_intro')) ?></p>
                            <form method="post" data-ajax data-refresh="<?= $deviceRefresh ?>">
                                <?= csrfField() ?>
                                <input type="hidden" name="save_action" value="device_code_create">
                                <button type="submit" class="btn btn-blue btn-small"><?= getIcon('add') ?> <?= $e(t('device_btn_issue_code')) ?></button>
                            </form>
                            <?= $codeBox(false) ?>
                            <?php if ($multiUser): ?>
                            <h4 style="margin: 20px 0 10px; font-size: 0.9rem;"><?= $e(t('device_invite_title')) ?></h4>
                            <p class="sub-text"><?= $e(t('device_invite_admin_intro')) ?></p>
                            <form method="post" data-ajax data-refresh="<?= $deviceRefresh ?>">
                                <?= csrfField() ?>
                                <input type="hidden" name="save_action" value="device_code_create">
                                <input type="hidden" name="invite" value="1">
                                <button type="submit" class="btn btn-blue btn-small"><?= getIcon('add') ?> <?= $e(t('device_btn_invite')) ?></button>
                            </form>
                            <?= $codeBox(true) ?>
                            <?php endif; ?>
                        </div>
                    </details>

                    <?php if ($codes): ?>
                        <h3 style="<?= $headingStyle ?>"><?= $e(t('device_codes_title')) ?></h3>
                        <div class="account-table-wrap">
                            <table class="account-table">
                                <thead>
                                    <tr>
                                        <?php if ($multiUser): ?><th><?= $e(t('device_col_user')) ?></th><?php endif; ?>
                                        <th><?= $e(t('device_col_issued_by')) ?></th>
                                        <th><?= $e(t('device_col_expires')) ?></th>
                                        <th></th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($codes as $c): ?>
                                        <tr>
                                            <?php if ($multiUser): ?><td><?php if ($c['username'] === ''): ?><?= $e(t('device_invite_mark')) ?><?php else: ?><code><?= $e($c['username']) ?></code><?php if ($c['display_name'] !== ''): ?> (<?= $e(t('device_invite_mark')) ?>)<?php endif; ?><?php endif; ?></td><?php endif; ?>
                                            <td><?= $e($deviceNames[$c['created_by']] ?? '—') ?></td>
                                            <td><?= $e($when($c['expires_at'])) ?></td>
                                            <td class="account-actions">
                                                <form method="post" class="inline" data-ajax data-refresh="<?= $deviceRefresh ?>">
                                                    <?= csrfField() ?>
                                                    <input type="hidden" name="save_action" value="device_code_cancel">
                                                    <input type="hidden" name="code_hash" value="<?= $e($c['code_hash']) ?>">
                                                    <button type="submit" class="btn btn-gray btn-small"><?= $e(t('device_btn_cancel_code')) ?></button>
                                                </form>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>

                    <form method="post" class="device-expiry-form" data-ajax data-refresh="<?= $deviceRefresh ?>">
                        <?= csrfField() ?>
                        <input type="hidden" name="save_action" value="device_expiry">
                        <label><?= $e(t('device_expiry_label')) ?>
                            <select name="days">
                                <?php foreach (MIKANBOX_DEVICE_EXPIRY_CHOICES as $days): ?>
                                    <option value="<?= $days ?>"<?= $days === mikanBoxDeviceExpiryDays() ? ' selected' : '' ?>><?= $e(t('device_days', $days)) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <button type="submit" class="btn btn-gray btn-small"><?= $e(t('btn_save')) ?></button>
                    </form>

                    <p class="sub-text"><?= $e(t('device_recovery_note')) ?></p>
                    <?php endif; ?>
