<?php
ob_start();
// ==========================================
// mikanBox Admin Panel (admin.php)
// ==========================================

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/functions.php';
require_once __DIR__ . '/lib/renderer.php';
if (is_file(__DIR__ . '/lib/visual-history.php')) require_once __DIR__ . '/lib/visual-history.php';
define('MIKANBOX', true);
// Signing in over plain HTTP is avoided: GET/HEAD go to the same address on https:// (see security.php).
mikanBoxRedirectToHttpsIfNeeded();
mikanBoxSendAdminHeaders();   // framing, sniffing and Referer rules for every admin screen (security.php)
ini_set('display_errors', '0');   // errors go to the server log, never into a page with server paths
require_once __DIR__ . '/lib/updater.php';
require_once __DIR__ . '/lib/data-transfer.php';
$installedVersion = mikanBoxUpdateReadVersion(CORE_DIR . '/config.php') ?: MIKANBOX_VERSION;


// CSRF token generation (initial or on session timeout). Without a session (nobody signed in yet)
// there is nothing to keep it in: the sign-in screens use stateless tokens instead.
if (session_status() === PHP_SESSION_ACTIVE && empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// --- Authentication ---
$isLoggedIn = isset($_SESSION['admin_logged_in']) && $_SESSION['admin_logged_in'] === true;

// Same-origin session probe (see admin-ui.js): is this browser still signed in, and which CSRF
// token is current? A form left open past the sign-in's lifetime asks before it submits, so
// what was typed is never lost to a login screen or a stale token. No CORS headers are sent,
// so only this site's own pages can read the answer.
if ($_SERVER['REQUEST_METHOD'] === 'GET' && ($_GET['action'] ?? '') === 'session_check') {
    if (ob_get_length()) ob_clean();
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($isLoggedIn
        ? ['logged_in' => true, 'csrf_token' => (string)$_SESSION['csrf_token']]
        : ['logged_in' => false]);
    exit;
}

// Initial setup / Login / Common settings
// If settings.json does not exist, initialize with an empty array
$settings = file_exists(SETTINGS_FILE) ? json_decode(file_get_contents(SETTINGS_FILE), true) : [];
// Pass reference as a global variable (Fix #8)
$GLOBALS['mikanbox_settings'] = &$settings;
if (mikanBoxDeviceApplyDeadline($settings) && saveSettings($settings)) {
    try { mikanBoxDeviceEndMigration(); } catch (RuntimeException $error) {}
}
$passwordHash = $settings['password_hash'] ?? '';
$migrateUntil = mikanBoxDeviceMigrationUntil((string)$passwordHash); // moving to devices: both work
$deviceMode = mikanBoxDeviceMode($settings);             // registered devices instead of a password
$isInitialSetup = empty($passwordHash) && !$deviceMode;  // neither is set up yet
$loginError = ''; // Initialize loginError

/** Defaults and .htaccess for a site that is being set up (or set up again after a hand-over). */
function mikanBoxFlatSetupDefaults(array &$settings): void {
    if (!empty($settings)) return;
    $settings = [
        'site_name'   => '🍊mikanBox flat',
        'description' => '',
        'keywords'    => '',
        'memo'        => 'Welcome to 🍊mikanBox flat!',
        'system_lang' => '',
        'ssg_structure' => 'directory',
        'ssg_server_structure' => 'directory',
        'ssg_export_structure' => 'file',
        'external_markdown_enabled' => false
    ];
}
function mikanBoxFlatSetupHtaccess(): void {
    // 初回セットアップ時に .htaccess が未生成であれば自動作成
    $siteRoot = dirname(CORE_DIR);
    $htaccessPath = $siteRoot . '/.htaccess';
    if (!file_exists($htaccessPath)) {
        $htaccessContent = "DirectoryIndex index.php\n\n<IfModule mod_rewrite.c>\n    RewriteEngine On\n    RewriteCond %{REQUEST_FILENAME} -f [OR]\n    RewriteCond %{REQUEST_FILENAME} -d\n    RewriteRule ^ - [L]\n    RewriteRule ^ index.php [L,QSA]\n</IfModule>\n";
        @file_put_contents($htaccessPath, $htaccessContent . "\n" . mikanBoxHtaccessCharsetBlock());
    }
    mikanBoxEnsureSiteHtaccessCharset($siteRoot); // static .md/.txt/.csv as UTF-8 (appended once, existing lines kept)
}
/** Recovery and first device setup retire MCP keys left from before, as a new password does. */
function mikanBoxFlatRetireMcpKeys(array &$settings): bool {
    if (empty($settings['mcp_api_key'])) return false;
    $settings['mcp_api_key'] = '';
    return true;
}

// Logout: a POST from the admin screen's own form with its CSRF token, so another site cannot sign
// the admin out. The redirect always goes to this file by its fixed name (never PATH_INFO).
// An old ?action=logout link only returns to the admin screen.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['logout_action'] ?? '') === '1') {
    if (session_status() === PHP_SESSION_ACTIVE && is_string($_POST['csrf_token'] ?? null) && verifyCsrfToken($_POST['csrf_token'])) {
        mikanBoxClearAuthentication();
        mikanBoxRenewAuthentication();
    }
    header('Location: ' . basename(__FILE__));
    exit;
}
if (($_GET['action'] ?? '') === 'logout') {
    header('Location: ' . basename(__FILE__));
    exit;
}

// --- Login / Initial Setup Process ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['login_action'])) {
    mikanBoxScalarPost();
    if ($_POST['login_action'] === 'set_initial_password' && $isInitialSetup) {
        // Initial password setup
        $pass = $_POST['new_password'] ?? '';
        $setupRateId = getClientIp() . '|setup';
        $setupLocked = checkLoginRateLimit($setupRateId);
        // On this computer itself no token is needed; on a server the token proves ownership.
        $setupNeedsToken = !mikanBoxIsLocalRequest();
        if (!mikanBoxPreAuthCsrfVerify($_POST['csrf_token'] ?? '')) {
            $loginError = t('err_csrf');
        } elseif ($setupLocked > 0) {
            $loginError = t('err_rate_limited', (int)ceil($setupLocked / 60));
        } elseif ($setupNeedsToken && ($setupWait = mikanBoxLoginAttemptStart($setupRateId)) > 0) {
            $loginError = t('err_rate_limited', (int)ceil($setupWait / 60));   // counted before the token is checked
        } elseif ($setupNeedsToken && !mikanBoxSetupTokenMatches($_POST['setup_token'] ?? '')) {
            recordLoginFailure($setupRateId);
            $loginError = t('err_setup_token_invalid');
        } elseif (strlen($pass) < 7) {
            $loginError = t('err_password_chars');
        } else {
            mikanBoxFlatSetupDefaults($settings);
            $settings['password_hash'] = password_hash($pass, PASSWORD_DEFAULT);
            // Setting the password again after password_hash was emptied (recovery, hand-over) also
            // retires the MCP key, as recovery does in the SQLite edition. A fresh install has none.
            $mcpKeyRetired = mikanBoxFlatRetireMcpKeys($settings);
            if (saveSettings($settings)) {
                if ($mcpKeyRetired) mikanBoxAudit('recovery');
                mikanBoxDeviceDisable();   // devices from an earlier device sign-in do not survive
                mikanBoxFlatSetupHtaccess();
                if ($setupNeedsToken) mikanBoxSetupTokenReset();
                clearLoginAttempts($setupRateId);
                if (!mikanBoxEnsureSession()) throw new RuntimeException('Unable to start mikanBox session');   // the first session file is created here
                mikanBoxRenewAuthentication();
                $_SESSION['admin_logged_in'] = true;
            $_SESSION['mikanbox_password_fingerprint'] = hash('sha256', $settings['password_hash']);
                header('Location: ' . basename(__FILE__));
                exit;
            } else {
                $loginError = t('err_save_failed');
            }
        }
    } elseif ($_POST['login_action'] === 'login' && !empty($passwordHash)) {
        // Normal login
        $rateLimitId = getClientIp() . '|login';
        $lockedRemain = checkLoginRateLimit($rateLimitId);
        if ($lockedRemain > 0) {
            $loginError = t('err_rate_limited', (int)ceil($lockedRemain / 60));
        } elseif (($loginWait = mikanBoxLoginAttemptStart($rateLimitId)) > 0) {
            $loginError = t('err_rate_limited', (int)ceil($loginWait / 60));   // counted before the password is checked
        } elseif (password_verify($_POST['password'] ?? '', $passwordHash)) {
            clearLoginAttempts($rateLimitId);
            // A password in settings.json wins over an older device list (a site copied over another),
            // unless this site is in the middle of moving from that password to devices.
            if (!$migrateUntil) { try { mikanBoxDeviceDisable(); } catch (RuntimeException $error) {} }
            if (!mikanBoxEnsureSession()) throw new RuntimeException('Unable to start mikanBox session');   // the first session file is created here
            mikanBoxRenewAuthentication();
            $_SESSION['admin_logged_in'] = true;
            $_SESSION['mikanbox_password_fingerprint'] = hash('sha256', $settings['password_hash']);
            unset($_SESSION['mikanbox_by_device']);
            header('Location: ' . basename(__FILE__));
            exit;
        } else {
            recordLoginFailure($rateLimitId);
            $loginError = t('err_wrong_password');
        }
    } elseif (in_array($_POST['login_action'], ['setup_device', 'claim', 'recover'], true)) {
        // Device sign-in: choose it at first setup, add this browser with a code, or recover.
        $action = $_POST['login_action'];
        $rateLimitId = getClientIp() . '|device';
        $lockedRemain = checkLoginRateLimit($rateLimitId);
        $deviceName = trim((string)($_POST['device_name'] ?? ''));
        $localSetup = $action === 'setup_device' && mikanBoxIsLocalRequest(); // this computer itself: no token
        // Choosing device sign-in asks for no name; adding and recovering do.
        if ($action === 'setup_device') $deviceName = mikanBoxDeviceAutoName();
        if ($action === 'setup_device' ? !$isInitialSetup : !$deviceMode) {
            // Not offered in this state: show the sign-in screen again.
        } elseif (!mikanBoxPreAuthCsrfVerify($_POST['csrf_token'] ?? '')) {
            $loginError = t('err_csrf');
        } elseif ($lockedRemain > 0) {
            $loginError = t('err_rate_limited', (int)ceil($lockedRemain / 60));
        } elseif ($deviceName === '') {
            $loginError = t('err_device_name_required');
        } elseif (!$localSetup && ($wait = mikanBoxLoginAttemptStart($rateLimitId)) > 0) {
            $loginError = t('err_rate_limited', (int)ceil($wait / 60));   // counted before the token or code is checked
        } else {
            try {
                if ($action === 'claim') {
                    $done = mikanBoxDeviceClaimCode((string)($_POST['code'] ?? ''), $deviceName);
                    if (!$done) $loginError = t('err_device_code_invalid');
                } elseif ($localSetup) {
                    mikanBoxDeviceEnable($deviceName);
                    $done = true;
                } else {
                    $done = mikanBoxDeviceRecover((string)($_POST['setup_token'] ?? ''), $deviceName);
                    if (!$done) $loginError = t('err_setup_token_invalid');
                }
                if (!$done) {
                    recordLoginFailure($rateLimitId);
                } else {
                    clearLoginAttempts($rateLimitId);
                    if ($action !== 'claim') {
                        if ($isInitialSetup) mikanBoxFlatSetupDefaults($settings);
                        $mcpKeyRetired = mikanBoxFlatRetireMcpKeys($settings);
                        if (($isInitialSetup || $mcpKeyRetired) && !saveSettings($settings)) throw new RuntimeException(t('err_save_failed'));
                        if ($mcpKeyRetired || $action === 'recover') mikanBoxAudit('recovery');
                        if ($isInitialSetup) mikanBoxFlatSetupHtaccess();
                    }
                    mikanBoxDeviceSignIn();
                    header('Location: ' . basename(__FILE__));
                    exit;
                }
            } catch (RuntimeException $error) {
                $loginError = $error->getMessage();
            }
        }
    }
}

// An ajax action from a browser that is no longer signed in gets JSON (401), never the login page.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax_request']) && ($isInitialSetup || !$isLoggedIn)) {
    if (ob_get_length()) ob_clean();
    http_response_code(401);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(['success' => false, 'message' => t('err_session_expired'), 'session_expired' => true], JSON_UNESCAPED_UNICODE);
    exit;
}

// Show the sign-in screen if not signed in
if ($isInitialSetup || !$isLoggedIn) {
    if (ob_get_length()) ob_clean();
    require __DIR__ . '/views/login.php';
    exit;
}

// ==========================================
// Post-login Processing (Routing & Data Saving)
// Right after a system update the admin screen reloads with update_checked. The update itself was
// run by the previous version's updater, so the new version tidies the old tests/ folder here.
if (isset($_GET['update_checked'])) {
    require_once __DIR__ . '/lib/updater.php';
    mikanBoxUpdateRemoveRetiredTests(dirname(CORE_DIR));
    mikanBoxUpdateRemoveRetiredProgramFiles(CORE_DIR);   // files earlier versions shipped, left by the previous updater
}
// ==========================================
// Logged in: Load common data
// $settings is already loaded above
// Preview of a saved page in the output it publishes (Markdown versions and data pages as UTF-8 text).
if (isset($_GET['page_preview']) && is_string($_GET['page_preview'])) {
    require_once __DIR__ . '/lib/editor-preview.php';
    if (ob_get_length()) ob_clean();
    mikanBoxRenderSavedPreview($settings, $_GET['page_preview'], is_string($_GET['stash'] ?? null) ? $_GET['stash'] : '');
    exit;
}
$site_name = $settings['site_name'] ?? SITE_NAME;
$view = $_GET['view'] ?? 'pages';
if ($view === 'design') $view = 'components'; // 'design' is an alias for 'components'

// 🍊 Tag Guide Helper (Reusable)
$renderTagGuide = function() {
    global $helpFile;
    include __DIR__ . '/views/tag-guide.php';
};

// SSG Path Settings
$ssgDir = $settings['ssg_dir'] ?? ($settings['last_ssg_dir'] ?? '');
// サイトルート = CORE_DIR(mikanBox/)の親ディレクトリ
$siteRoot = dirname(CORE_DIR);
$ssgAbsPath = !empty($ssgDir) ? $siteRoot . '/' . ltrim($ssgDir, '/') : $siteRoot;
// プレビューリンク用（admin.phpからの相対パス）
$lastSsgRelPath = '../' . (($ssgDir !== '') ? rtrim($ssgDir, '/') . '/' : '');

$editId = $_GET['edit'] ?? null;
$message = $_SESSION['admin_message'] ?? '';
unset($_SESSION['admin_message']);

// A device added by someone else since this one last looked is worth a second look.
if ($deviceMode && $_SERVER['REQUEST_METHOD'] === 'GET' && !isset($_GET['ajax_users']) && ($currentDevice = mikanBoxCurrentDevice())) {
    $unseenDevices = mikanBoxDeviceUnseen($currentDevice);
    // A banner, not a toast: it is marked seen once shown, so it must not fade away unread.
    if ($unseenDevices) $deviceNotice = t('auth_new_notice', implode(', ', array_map(static fn($d) => $d['name'], $unseenDevices)));
}
if ($migrateUntil && $_SERVER['REQUEST_METHOD'] === 'GET' && !isset($_GET['ajax_users'])) {
    $currentDevice = mikanBoxCurrentDevice();
    if (!$currentDevice) {
        $deviceNotice = t('auth_migrate_banner', date('Y-m-d H:i', $migrateUntil));
    } elseif ($unseenDevices = mikanBoxDeviceUnseen($currentDevice)) {
        $deviceNotice = t('auth_new_notice', implode(', ', array_map(static fn($d) => $d['name'], $unseenDevices)));
    }
}

// --- Save / Action Processing (with CSRF verification) ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_action'])) {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        if (isset($_POST['ajax_request'])) {
            if (ob_get_length()) ob_clean();
            http_response_code(403);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => false, 'message' => t('err_csrf')], JSON_UNESCAPED_UNICODE);
            exit;
        }
        die(t('err_csrf'));
    }

    if (str_starts_with((string)$_POST['save_action'], 'transfer_')) {
        if (ob_get_length()) ob_clean();
        mikanBoxTransferHandle((string)$_POST['save_action']);
    }

    if (in_array($_POST['save_action'], ['system_update', 'system_restore'], true)) {
        require_once __DIR__ . '/lib/updater.php';
        try {
            if ($_POST['save_action'] === 'system_update') {
                $result = mikanBoxInstallUpdate(
                    'yoshihik0/mikanBox-flat',
                    $installedVersion,
                    CORE_DIR,
                    DATA_DIR,
                    $_POST['target_version'] ?? null,
                    $_POST['update_ref'] ?? '',
                    !empty($_POST['reinstall'])
                );
                $message = !empty($result['success'])
                    ? t('msg_system_update_success', $result['version'])
                        . (($result['htaccess'] ?? '') === 'failed' ? ' ' . t('msg_htaccess_charset_manual') : '')
                    : t('update_error_' . ($result['code'] ?? 'internal'));
            } else {
                $result = mikanBoxRestorePreviousVersion(CORE_DIR, DATA_DIR);
                if (!empty($result['success'])) mikanBoxAudit('system_restored');
                $message = !empty($result['success'])
                    ? t('msg_system_restore_success', $result['version'])
                    : t('update_error_' . ($result['code'] ?? 'internal'));
            }
        } catch (Throwable $e) {
            $message = t('update_error_internal');
        }
        unset($_SESSION['mikanbox_latest_ver_' . md5('yoshihik0/mikanBox-flat')]);
        $_SESSION['admin_message'] = $message;
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        header('Pragma: no-cache');
        header('Location: admin.php?view=settings&update_checked=' . rawurlencode((string)microtime(true)), true, 303);
        exit;
    }
    
    // Path Context for Actions
    $activeSsgDir = isset($_POST['ssg_dir']) ? (string)$_POST['ssg_dir'] : $ssgDir;
    // 絶対パスで解決（CWDに依存しない）
    $activeSsgAbsPath = !empty($activeSsgDir) ? $siteRoot . '/' . ltrim($activeSsgDir, '/') : $siteRoot;
    if (in_array($_POST['save_action'], ['integrity_check', 'integrity_accept'], true)) {
        mikanBoxIntegrityHandle((string)$_POST['save_action'], 'yoshihik0/mikanBox-flat', $activeSsgAbsPath);   // answers with JSON and ends the request
    }
    $activeSsgRelPath = '../' . (($activeSsgDir !== '') ? rtrim($activeSsgDir, '/') . '/' : '');

    // Initialize common renderer for actions
    require_once __DIR__ . '/lib/renderer.php';
    $renderer = new MikanBoxRenderer($settings);

    if ($_POST['save_action'] === 'preview_stash') {
        if (!$isLoggedIn) { http_response_code(403); exit; }
        require_once __DIR__ . '/lib/editor-preview.php';
        if (ob_get_length()) ob_clean();
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['token' => mikanBoxPreviewStashStore($_POST)]);
        exit;
    }

    if ($_POST['save_action'] === 'preview_page') {
        if (!$isLoggedIn) { http_response_code(403); exit; }
        require_once __DIR__ . '/lib/editor-preview.php';
        if (ob_get_length()) ob_clean();
        mikanBoxRenderEditorPreview($settings, $_POST);
        exit;
    }

    if ($_POST['save_action'] === 'save_page') {
        $id = (string)($_POST['id'] ?? '');
        if ($id === '') $id = 'page_' . time();
        $status = $_POST['status'] ?? 'draft';
        $oldId = (string)($_POST['old_id'] ?? '');

        // A legacy ID can still be edited in place. New IDs pass the current validation.
        $idError = $id === $oldId ? null : mikanBoxValidateNewId($id, 'page');
        $message = $idError ?? mikanBoxValidatePageSave($id, $oldId, [
            'category' => trim($_POST['category'] ?? ''),
            'output_format' => (string)($_POST['output_format'] ?? 'html'),
        ], $settings);
        $result = [];
        if ($message === null) {
            $result = mikanBoxSaveEditorPage($id, $oldId, (string)($_POST['overwrite_page'] ?? ''), ($_POST['backup_overwritten_page'] ?? '') === '1', function ($existingPageData) use ($status) {
                $updatedAt = $_POST['updated_at'] ?? date('Y-m-d H:i:s');
                $data = [
                    'title' => $_POST['title'] ?? '',
                    'category' => trim($_POST['category'] ?? ''),
                    'status' => $status,
                    'description' => $_POST['description'] ?? '',
                    'memo' => $_POST['memo'] ?? '',
                    'keywords' => $_POST['keywords'] ?? '',
                    'ogp_image' => $_POST['ogp_image'] ?? '',
                    'content_md' => $_POST['content_md'] ?? '',
                    'css' => $_POST['css'] ?? '',
                    'js' => $_POST['js'] ?? '',
                    'is_html' => isset($_POST['is_html']) ? true : false,
                    'wrapper_comp' => ($_POST['wrapper_comp'] ?? '') ?: '_layout',
                    'exclude_tracking' => isset($_POST['tracking_option_present']) ? isset($_POST['exclude_tracking']) : !empty($existingPageData['exclude_tracking'] ?? false),
                    'sort_order' => (int)($_POST['sort_order'] ?? 0),
                    'updated_at' => $updatedAt
                ] + mikanBoxPageFormatFields([
                    'output_format' => (string)($_POST['output_format'] ?? 'html'),
                    'md_footer_comps' => (string)($_POST['md_footer_comps'] ?? ''),
                    'expand_tags' => isset($_POST['expand_tags_present']) ? isset($_POST['expand_tags']) : null,
                ], $existingPageData ?: null);
                $data = mikanBoxNormalizeLegacyPage($data); // a "db" status from an old form means output format "mikanBox DB"
                $data = mikanBoxApplyPageDates($data, $existingPageData ?: null);
                return $data;
            });
            $message = $result['message'] ?? t('msg_page_saved', $id);
            if (isset($result['backup_id'])) $message .= ' ' . t('msg_page_overwrite_backup', $result['backup_id']);
        }

        $pageSaveFailed = !isset($result['data']);
        $pageIdConflict = $result['page_id_conflict'] ?? null;
        if (!$pageSaveFailed) {
            $data = $result['data'];
            require_once __DIR__ . '/lib/ssg.php';
            $ssg = new MikanBoxSSG($renderer, $activeSsgAbsPath);
            if ($oldId !== '' && $oldId !== $id) {
                if (function_exists('mbv_hist_forget')) mbv_hist_forget($oldId);
                $ssg->deletePage($oldId, mikanBoxPageOutputFormat($result['source']));
            }
            if ($result['target'] !== null) {
                if ($id !== $oldId && function_exists('mbv_hist_forget')) mbv_hist_forget($id);
                $targetFormat = mikanBoxPageOutputFormat($result['target']);
                if ($targetFormat !== $data['output_format']) $ssg->deletePage($id, $targetFormat);
            }

            $ssgOpts = [
                'structure' => $settings['ssg_structure'] ?? 'directory',
                'copy_media' => ($settings['ssg_mode'] ?? 'server') === 'export',
                'selected_pages' => [$id]
            ];
            $ssg = new MikanBoxSSG($renderer, $activeSsgAbsPath, $ssgOpts);
            
            if ($status !== 'public_static') {
                $ssg->deletePage($id);
            }

            if (isset($_POST['save_and_preview'])) {
                header('Location: ' . $renderer->getPageLink($id, ''));
                exit;
            }
            $editId = $id;
        }
    }
    elseif ($_POST['save_action'] === 'save_page_status') {
        $id = $_POST['id'];
        $newStatus = $_POST['status'];
        $data = loadData(POSTS_DIR, $id);
        if ($data) {
            $previous = $data;
            $data['status'] = $newStatus;
            $data = mikanBoxApplyPageDates(mikanBoxNormalizeLegacyPage($data), $previous);
            if (!saveData(POSTS_DIR, $id, $data)) {
                mikanBoxAdminDone('admin.php?view=pages#pages', t('err_save_failed'), [], false);
            }
            
            // Sync SSG if needed
            require_once __DIR__ . '/lib/ssg.php';
            $ssg = new MikanBoxSSG($renderer, $activeSsgAbsPath, ['selected_pages'=>[$id]]);
            if ($newStatus === 'public_static') {
                $ssg->build();
            } else {
                $ssg->deletePage($id);
            }
            mikanBoxAdminDone('admin.php?view=pages#pages', t('msg_page_saved', $id));
        }
    }
    elseif ($_POST['save_action'] === 'delete_page') {
        $id = $_POST['id'];
        require_once __DIR__ . '/lib/ssg.php';
        if (!mikanBoxRemovePublishedPageOutput($id, loadData(POSTS_DIR, $id), $settings)) {
            mikanBoxAdminDone('admin.php?view=pages', t('err_page_output_delete'), [], false);
        }
        if (deleteData(POSTS_DIR, $id)) {
            if (function_exists('mbv_hist_forget')) mbv_hist_forget($id);   // ビジュアル編集の履歴
            mikanBoxAdminDone('admin.php?view=pages', t('msg_page_deleted', $id), ['deleted' => $id]);
        } else {
            mikanBoxAdminDone('admin.php?view=pages', t('err_page_delete'), [], false);
            $message = t('err_page_delete');
        }
    }
    elseif ($_POST['save_action'] === 'save_comp') {
        $id = $_POST['id'];
        $compType = $_POST['comp_type'] ?? 'part';
        if ($compType === 'ai_doc') {
            if (substr(strtolower($id), -3) !== '.md') {
                $id .= '.md';
            }
        }
        if(empty($id)) $id = 'comp_' . time();
        $oldId = $_POST['old_id'] ?? null;

        // Duplicate slug check: warn if creating new component with existing ID
        $compIdError = (!empty($oldId) && (string)$oldId === (string)$id) ? null : mikanBoxValidateNewId((string)$id, 'component');
        if ($compIdError !== null) {
            $message = $compIdError;
        } elseif (empty($oldId) && loadData(COMPONENTS_DIR, $id) !== null) {
            $message = t('err_slug_exists', $id);
        } else {
        $data = [
            'html' => $_POST['html'],
            'css' => $_POST['css'] ?? '',
            'js' => $_POST['js'] ?? '',
            'memo' => $_POST['memo'] ?? '',
            'is_global' => !isset($_POST['use_scope']),
            'is_wrapper' => ($compType === 'wrapper'),
            'is_ai_doc' => ($compType === 'ai_doc'),
        ];
        if (saveData(COMPONENTS_DIR, $id, $data)) {
            // Delete old file if ID has changed
            if ($oldId && $oldId !== $id) {
                deleteData(COMPONENTS_DIR, $oldId);
            }
            $message = t('msg_comp_saved', $id);
            $editId = $id; // Keep in edit mode after saving
        } else {
            $message = t('err_comp_save');
        }
        } // end duplicate slug check
    }
    elseif ($_POST['save_action'] === 'delete_comp') {
        $id = $_POST['id'];
        if (deleteData(COMPONENTS_DIR, $id)) {
            mikanBoxAdminDone('admin.php?view=components#design', t('msg_comp_deleted', $id), ['deleted' => $id]);
        } else {
            mikanBoxAdminDone('admin.php?view=components#design', t('err_comp_delete'), [], false);
            $message = t('err_comp_delete');
        }
    }
    elseif ($_POST['save_action'] === 'upload_media') {
        if (isset($_FILES['image'])) {
            $err = $_FILES['image']['error'];
            if ($err === UPLOAD_ERR_OK) {
                $processed = [];
                $tmpPath = $_FILES['image']['tmp_name'];
                $originalName = basename($_FILES['image']['name']);
                
                // Security: Validate Extension
                $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
                $allowedExts = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'svg', 'mp3', 'm4a', 'mp4', 'js', 'css'];
                if ((mediaIsCodeAsset($originalName) && $_FILES['image']['name'] !== $originalName) || !in_array($ext, $allowedExts) || !mediaValidFilename(preg_replace('/[^a-zA-Z0-9_\-\.]/', '_', $originalName))
                    || (mediaIsCodeAsset($originalName) && ($_FILES['image']['size'] > 10000000 || !mediaValidCodeContent($originalName, file_get_contents($tmpPath))))) {
                    $message = t('err_upload_failed') . " (Invalid file extension)";
                } else {
                    $category = $_POST['cat'] ?? $_GET['cat'] ?? '';
                    $resolvedName = resolveMediaSaveName($originalName, $category);
                    $targetPath = MEDIA_DIR . '/' . $resolvedName;
                    
                    if (!is_dir(MEDIA_DIR)) mkdir(MEDIA_DIR, 0777, true);
                    $auditBefore = mikanBoxAuditFileHash($targetPath);
                    if (move_uploaded_file($tmpPath, $targetPath)) {
                        if ($ext === 'svg') {
                            file_put_contents($targetPath, sanitizeSvgContent(file_get_contents($targetPath)));
                        }

                        // Optional per-upload optimisation. Both options rewrite the
                        // file that was just stored, and WebP conversion renames it,
                        // which is only safe because nothing references it yet.
                        $optMaxDim = !empty($_POST['opt_resize']) ? max(0, (int)($_POST['opt_max_dim'] ?? 0)) : 0;
                        $optWebp = !empty($_POST['opt_webp']);
                        if (!mediaIsCodeAsset($resolvedName) && ($optMaxDim > 0 || $optWebp)) {
                            $processed = mediaProcessUploadedImage($resolvedName, $optMaxDim, $optWebp);
                            $resolvedName = $processed['filename'];
                            $targetPath = MEDIA_DIR . '/' . $resolvedName;
                        }
                        mikanBoxAuditMedia('media_uploaded', $resolvedName, $auditBefore);
                        if (!empty($processed['skipped'])) {
                            $message = t('msg_media_optimize_skipped', $resolvedName);
                        } elseif (!empty($processed['changed'])) {
                            $message = t('msg_media_optimized', $resolvedName);
                        } else {
                            $message = t('msg_media_uploaded', $resolvedName);
                        }
                    } else {
                        $message = t('err_upload_failed');
                    }
                }
            } else {
                switch($err) {
                    case UPLOAD_ERR_INI_SIZE: $message = t('err_file_size'); break;
                    case UPLOAD_ERR_NO_FILE: $message = t('err_no_file'); break;
                    default: $message = t('err_upload_failed') . " ($err)"; break;
                }
            }
        }
    }
    elseif ($_POST['save_action'] === 'delete_media') {
        $name = basename($_POST['filename']);
        $path = MEDIA_DIR . '/' . $name;
        $auditBefore = mikanBoxAuditFileHash($path);
        if (file_exists($path) && unlink($path)) {
            mikanBoxAuditMedia('media_deleted', $name, $auditBefore);
            $message = t('msg_media_deleted', $name);
        } else {
            $message = t('err_delete_failed');
        }
    }
    elseif ($_POST['save_action'] === 'resize_media') {
        $name = basename($_POST['filename']);
        $targetPath = MEDIA_DIR . '/' . $name;
        
        if (strtolower(pathinfo($targetPath, PATHINFO_EXTENSION)) === 'gif') {
            // GD reads only the first frame of a gif, so resizing one would
            // silently discard the animation. The UI hides the control; this
            // guards the handler itself.
            $message = t('err_media_gif_no_resize');
        } elseif (file_exists($targetPath) && function_exists('imagecreatefromjpeg')) {
            $info = getimagesize($targetPath);
            if ($info) {
                $srcW = $info[0];
                $srcH = $info[1];
                $type = $info[2];
                
                $newWidth = !empty($_POST['new_width']) ? (int)$_POST['new_width'] : null;
                $newHeight = !empty($_POST['new_height']) ? (int)$_POST['new_height'] : null;

                if (($newWidth || $newHeight) && !mediaImageFitsInMemory($srcW, $srcH, $srcW, $srcH)) {
                    // GD would need more memory than the limit allows; abort with a
                    // message instead of letting the request die with a fatal error.
                    $message = t('msg_media_optimize_skipped', $name);
                } elseif ($newWidth || $newHeight) {
                    if ($newWidth && !$newHeight) {
                        $newHeight = (int)($srcH * ($newWidth / $srcW));
                    } elseif (!$newWidth && $newHeight) {
                        $newWidth = (int)($srcW * ($newHeight / $srcH));
                    }
                    
                    $auditBefore = mikanBoxAuditFileHash($targetPath);
                    $dstImg = imagecreatetruecolor($newWidth, $newHeight);
                    
                    switch ($type) {
                        case IMAGETYPE_JPEG: $srcImg = imagecreatefromjpeg($targetPath); break;
                        case IMAGETYPE_PNG: 
                            $srcImg = imagecreatefrompng($targetPath);
                            imagealphablending($dstImg, false);
                            imagesavealpha($dstImg, true);
                            break;
                        case IMAGETYPE_GIF: $srcImg = imagecreatefromgif($targetPath); break;
                        // WebP is a compile-time option in GD, so calling the
                        // function unguarded would be a fatal error where it is off.
                        case IMAGETYPE_WEBP: $srcImg = function_exists('imagecreatefromwebp') ? imagecreatefromwebp($targetPath) : null; break;
                        default: $srcImg = null;
                    }
                    
                    if ($srcImg) {
                        imagecopyresampled($dstImg, $srcImg, 0, 0, 0, 0, $newWidth, $newHeight, $srcW, $srcH);
                        switch ($type) {
                            case IMAGETYPE_JPEG: imagejpeg($dstImg, $targetPath, 85); break;
                            case IMAGETYPE_PNG: imagepng($dstImg, $targetPath); break;
                            case IMAGETYPE_GIF: imagegif($dstImg, $targetPath); break;
                            case IMAGETYPE_WEBP: if (function_exists('imagewebp')) imagewebp($dstImg, $targetPath); break;
                        }
                        mikanBoxAuditMedia('media_changed', $name, $auditBefore);
                        $message = t('msg_media_resized', $name);
                    }
                }
            }
        } else {
            $message = t('err_resize_failed');
        }
    }
    elseif ($_POST['save_action'] === 'save_settings' || $_POST['save_action'] === 'save_memo') {
        // Shared logic for saving settings (Fix #8)
        if ($_POST['save_action'] === 'save_settings') {
            if (!empty($_POST['new_password'])) {
                // While moving to devices the password cannot change (a screen opened earlier may
                // still show the field): the device list belongs to the password the move began with.
                if ($migrateUntil) {
                    $message = t('err_auth_migrating_password');
                    $passwordSaveFailed = true;
                    goto skip_post_actions;
                } elseif (!password_verify($_POST['current_password'] ?? '', $passwordHash)) {
                    $message = t('err_current_password');
                    $passwordSaveFailed = true;
                    goto skip_post_actions;
                }
                if (strlen($_POST['new_password']) < 7) {
                    $message = t('err_password_chars');
                    $passwordSaveFailed = true;
                    goto skip_post_actions;
                }
            }
            if (empty($settings['site_id'])) {
                $postedSiteId = trim((string)($_POST['site_id'] ?? ''));
                $settings['site_id'] = preg_match('/^site-[a-f0-9]{16}$/', $postedSiteId)
                    ? $postedSiteId
                    : 'site-' . bin2hex(random_bytes(8));
            }
            if (isset($_POST['tracking_head_code']) || isset($_POST['tracking_body_code']) || isset($_POST['tracking_id'])) {
                $trackingIdInput = strtoupper(trim((string)($_POST['tracking_id'] ?? '')));
                $settings['tracking_id'] = mikanBoxTrackingIdValid($trackingIdInput) ? $trackingIdInput : '';
                $settings['tracking_head_code'] = trim((string)($_POST['tracking_head_code'] ?? ''));
                $settings['tracking_body_code'] = trim((string)($_POST['tracking_body_code'] ?? ''));
                // A legacy tracking component moves into the code field on save; one that cannot move stays until code or an ID replaces it.
                $trackingLegacyMoved = mikanBoxTrackingLegacyHtml($settings) !== null;
                if ($trackingLegacyMoved || mikanBoxTrackingSnippets($settings) !== null) $settings['tracking_component'] = '';
            }
            if (isset($_POST['site_name'])) $settings['site_name'] = $_POST['site_name'];
            if (isset($_POST['site_url'])) {
                $siteUrl = rtrim(trim((string)$_POST['site_url']), '/');
                $siteUrlScheme = strtolower((string)parse_url($siteUrl, PHP_URL_SCHEME));
                $settings['site_url'] = $siteUrl === '' || (
                    in_array($siteUrlScheme, ['http', 'https'], true)
                    && filter_var($siteUrl, FILTER_VALIDATE_URL)
                ) ? $siteUrl : '';
            }
            $allowedSiteEnvironments = ['production', 'staging', 'development', 'local', 'unspecified'];
            $postedSiteEnvironment = (string)($_POST['site_environment'] ?? 'unspecified');
            $settings['site_environment'] = in_array($postedSiteEnvironment, $allowedSiteEnvironments, true)
                ? $postedSiteEnvironment
                : 'unspecified';
            if (isset($_POST['system_lang'])) $settings['system_lang'] = $_POST['system_lang'];
            if (isset($_POST['ssg_root_url'])) $settings['ssg_root_url'] = $_POST['ssg_root_url'];
            if (isset($_POST['description'])) $settings['description'] = $_POST['description'];
            if (isset($_POST['keywords'])) $settings['keywords'] = $_POST['keywords'];
            if (isset($_POST['ogp_image'])) $settings['ogp_image'] = $_POST['ogp_image'];
            if (isset($_POST['pages_per_page'])) $settings['pages_per_page'] = (int)$_POST['pages_per_page'];
            if (isset($_POST['media_per_page'])) $settings['media_per_page'] = (int)$_POST['media_per_page'];
            if (isset($_POST['category_candidates'])) $settings['category_candidates'] = $_POST['category_candidates'];
            if (isset($_POST['external_markdown_present'])) $settings['external_markdown_enabled'] = isset($_POST['external_markdown_enabled']);

            // Current password and minimum length were checked before changing settings.
            if (!empty($_POST['new_password'])) {
                $settings['password_hash'] = password_hash($_POST['new_password'], PASSWORD_DEFAULT);
            }
        } elseif ($_POST['save_action'] === 'save_memo') {
            $settings['memo'] = $_POST['memo'] ?? '';
        }
        
        if (saveSettings($settings)) {
            if (!$deviceMode) $_SESSION['mikanbox_password_fingerprint'] = hash('sha256', $settings['password_hash']);
            $message = t('msg_update_success');
        } else {
            $message = t('err_save_failed');
        }
    }
    elseif ($_POST['save_action'] === 'switch_to_device') {
        // Password → device sign-in: this browser becomes the first device. The password keeps
        // working while the other devices are registered, until finished or the deadline.
        $rateLimitId = getClientIp() . '|login';
        $ok = false;
        if ($deviceMode || $migrateUntil) {
            $message = t('err_session_error');
        } elseif (($wait = mikanBoxLoginAttemptStart($rateLimitId)) > 0) {
            $message = t('err_rate_limited', (int)ceil($wait / 60));
        } elseif (!password_verify((string)($_POST['current_password'] ?? ''), $passwordHash)) {
            recordLoginFailure($rateLimitId);
            $message = t('err_current_password');
        } else {
            clearLoginAttempts($rateLimitId);
            try {
                mikanBoxDeviceEnable(mikanBoxDeviceAutoName(), (string)$passwordHash);
                $message = t('msg_auth_migrate_started');
                $ok = true;
            } catch (RuntimeException $error) {
                $message = $error->getMessage();
            }
        }
        mikanBoxAdminDone('admin.php?view=site#password', $message, [], $ok);
    }
    elseif (in_array($_POST['save_action'], ['register_device', 'finish_migration', 'cancel_migration'], true)) {
        $action = $_POST['save_action'];
        $currentDevice = $migrateUntil ? mikanBoxCurrentDevice() : null;
        $ok = false;
        $previous = $settings;
        $message = t('err_session_error');
        try {
            if (!$migrateUntil) {
                // nothing to do
            } elseif ($action === 'finish_migration' && ($currentDevice['via'] ?? '') !== 'setup') {
                // Finishing belongs to the device that started the move.
                $message = t('err_auth_migrate_first_device');
            } elseif ($action === 'register_device' && !$currentDevice) {
                $ok = mikanBoxDeviceRegisterHere(mikanBoxDeviceAutoName());
                if ($ok) $message = t('msg_auth_device_registered');
            } elseif ($action === 'finish_migration') {
                $settings['password_hash'] = '';
                if (saveSettings($settings)) {
                    $ok = true;
                    mikanBoxDeviceEndMigration();
                    unset($_SESSION['mikanbox_password_fingerprint'], $_SESSION['mikanbox_by_device']);
                    $message = t('msg_auth_switched_device');
                } else {
                    $settings = $previous;
                    $message = t('err_save_failed');
                }
            } elseif ($action === 'cancel_migration') {
                // The starting device just cancels. Any other signed-in browser proves it knows the
                // password, which is all cancelling gives back (and the way out if that device is lost).
                if (($currentDevice['via'] ?? '') !== 'setup') {
                    $rateLimitId = getClientIp() . '|login';
                    if (($wait = mikanBoxLoginAttemptStart($rateLimitId)) > 0) {
                        mikanBoxAdminDone('admin.php?view=site#password', t('err_rate_limited', (int)ceil($wait / 60)), [], false);
                    }
                    if (!password_verify((string)($_POST['current_password'] ?? ''), $passwordHash)) {
                        recordLoginFailure($rateLimitId);
                        mikanBoxAdminDone('admin.php?view=site#password', t('err_current_password'), [], false);
                    }
                    clearLoginAttempts($rateLimitId);
                }
                mikanBoxDeviceDisable();
                mikanBoxDeviceClearCookie();
                $_SESSION['mikanbox_password_fingerprint'] = hash('sha256', $settings['password_hash']);
                unset($_SESSION['mikanbox_by_device']);
                $ok = true;
                $message = t('msg_auth_migrate_cancelled');
            }
        } catch (RuntimeException $error) {
            $message = $error->getMessage();
        }
        mikanBoxAdminDone('admin.php?view=site#password', $message, [], $ok);
    }
    elseif ($_POST['save_action'] === 'switch_to_password') {
        // Device sign-in → password. A device that may not stop others may not do this either:
        // it removes every device.
        $currentDevice = $deviceMode ? mikanBoxCurrentDevice() : null;
        $pass = (string)($_POST['new_password'] ?? '');
        $ok = false;
        $previous = $settings;
        if (!$currentDevice) {
            $message = t('err_session_error');
        } elseif (mikanBoxDeviceOnProbation($currentDevice)) {
            $message = t('err_device_probation', MIKANBOX_DEVICE_PROBATION_DAYS);
        } elseif (strlen($pass) < 7) {
            $message = t('err_password_chars');
        } else {
            $settings['password_hash'] = password_hash($pass, PASSWORD_DEFAULT);
            if (saveSettings($settings)) {
                $_SESSION['mikanbox_password_fingerprint'] = hash('sha256', $settings['password_hash']);
                try { mikanBoxDeviceDisable(); } catch (RuntimeException $error) { /* the password wins anyway */ }
                mikanBoxDeviceClearCookie();
                $ok = true;
            } else {
                $settings = $previous;
            }
            $message = $ok ? t('msg_auth_switched_password') : t('err_save_failed');
        }
        mikanBoxAdminDone('admin.php?view=site#password', $message, [], $ok);
    }
    elseif (in_array($_POST['save_action'], ['device_code_create', 'device_code_cancel', 'device_revoke', 'device_expiry'], true)) {
        $action = $_POST['save_action'];
        $currentDevice = ($deviceMode || $migrateUntil) ? mikanBoxCurrentDevice() : null;
        $ok = false;
        if (!$currentDevice) {
            $message = t('err_session_error');
        } else {
            try {
                if ($action === 'device_code_create') {
                    // Shown once, in the section itself: a toast would vanish before it could be copied.
                    $_SESSION['device_code_flash'] = ['code' => mikanBoxDeviceIssueCode($currentDevice), 'invite' => false];
                    $message = t('msg_device_code_issued');
                } elseif ($action === 'device_code_cancel') {
                    mikanBoxDeviceCancelCode((string)($_POST['code_hash'] ?? ''));
                    $message = t('msg_device_code_cancelled');
                } elseif ($action === 'device_revoke') {
                    $deviceId = (string)($_POST['device_id'] ?? '');
                    mikanBoxDeviceRevoke($currentDevice, $deviceId);
                    if ($deviceId === $currentDevice['id']) {
                        // Signing this browser out changes what the screen is: the one place that reloads.
                        mikanBoxDeviceClearCookie();
                        mikanBoxClearAuthentication();
                        mikanBoxRenewAuthentication();
                        mikanBoxAdminDone(basename(__FILE__), '', ['redirect' => basename(__FILE__)]);
                    }
                    $message = t('msg_device_stopped');
                } else {
                    if (!mikanBoxDeviceSetExpiryDays((int)($_POST['days'] ?? 0))) throw new RuntimeException(t('err_save_failed'));
                    $message = t('msg_device_expiry_saved');
                }
                $ok = true;
            } catch (RuntimeException $error) {
                $message = $error->getMessage();
            }
        }
        mikanBoxAdminDone('admin.php?view=site#password', $message, [], $ok);
    }
    elseif ($_POST['save_action'] === 'add_category') {
        $newCat = trim($_POST['category'] ?? '');
        $newCat = preg_replace('/[^a-zA-Z0-9_\-]/', '', $newCat);
        if (empty($newCat)) {
            $message = t('err_invalid_category');
            $success = false;
        } else {
            $candidates = array_filter(array_map('trim', explode(',', $settings['category_candidates'] ?? '')));
            if (!in_array($newCat, $candidates)) {
                $candidates[] = $newCat;
                $settings['category_candidates'] = implode(', ', $candidates);
                $saved = saveSettings($settings) !== false;
                if ($saved) {
                    $message = sprintf(t('msg_category_added'), $newCat);
                    $success = true;
                } else {
                    $message = t('err_category_add_failed_msg');
                    $success = false;
                }
            } else {
                $message = sprintf(t('err_category_exists'), $newCat);
                $success = true;
            }
        }
        if (isset($_POST['ajax_request'])) {
            header('Content-Type: application/json');
            echo json_encode(['success' => $success, 'message' => $message]);
            exit;
        }
    }
    elseif ($_POST['save_action'] === 'delete_category') {
        $delCat = trim($_POST['category'] ?? '');
        $confirmed = isset($_POST['confirmed']) && $_POST['confirmed'] === '1';

        if (empty($delCat)) {
            $message = t('err_category_not_specified');
            $success = false;
        } else {
            $allPageIds = getFileList(POSTS_DIR);
            $usageCount = 0;
            foreach ($allPageIds as $pid) {
                $pData = loadData(POSTS_DIR, $pid);
                if ($pData && !empty($pData['category'])) {
                    $cats = array_filter(array_map('trim', explode(',', $pData['category'])));
                    if (in_array($delCat, $cats)) {
                        $usageCount++;
                    }
                }
            }

            if ($usageCount > 0 && !$confirmed) {
                if (isset($_POST['ajax_request'])) {
                    header('Content-Type: application/json');
                    echo json_encode([
                        'success' => false,
                        'require_confirm' => true,
                        'usage_count' => $usageCount,
                        'message' => sprintf(t('category_delete_in_use_confirm'), $usageCount)
                    ]);
                    exit;
                } else {
                    $message = sprintf(t('err_category_in_use'), $usageCount);
                    $success = false;
                }
            } else {
                $candidates = array_filter(array_map('trim', explode(',', $settings['category_candidates'] ?? '')));
                $newCandidates = array_diff($candidates, [$delCat]);
                $settings['category_candidates'] = implode(', ', $newCandidates);
                $savedSettings = saveSettings($settings) !== false;
                
                $updatedPages = 0;
                foreach ($allPageIds as $pid) {
                    $pData = loadData(POSTS_DIR, $pid);
                    if ($pData && !empty($pData['category'])) {
                        $cats = array_filter(array_map('trim', explode(',', $pData['category'])));
                        if (in_array($delCat, $cats)) {
                            $newCats = array_diff($cats, [$delCat]);
                            $pData['category'] = implode(', ', $newCats);
                            $pData['updated_at'] = date('Y-m-d H:i:s');
                            if (saveData(POSTS_DIR, $pid, $pData)) {
                                $updatedPages++;
                            }
                        }
                    }
                }
                
                if ($savedSettings) {
                    $message = sprintf(t('msg_category_deleted'), $delCat) . ($updatedPages > 0 ? sprintf(t('msg_category_removed_from_pages'), $updatedPages) : "");
                    $success = true;
                } else {
                    $message = t('err_category_delete_failed_msg');
                    $success = false;
                }
            }
        }
        if (isset($_POST['ajax_request'])) {
            header('Content-Type: application/json');
            echo json_encode(['success' => $success, 'message' => $message]);
            exit;
        }
    }
    elseif ($_POST['save_action'] === 'convert_media_webp') {
        try {
            $result = mediaConvertExistingToWebp((string)($_POST['filename'] ?? ''));
            $success = true;
            $message = sprintf(t('msg_media_webp_converted'), $result['filename']) . sprintf(t('msg_media_links_updated'), $result['updated']);
        } catch (Throwable $error) {
            $success = false;
            $message = $error->getMessage();
        }
        if (isset($_POST['ajax_request'])) {
            header('Content-Type: application/json');
            echo json_encode(['success'=>$success,'message'=>$message]);
            exit;
        }
    }
    elseif ($_POST['save_action'] === 'rename_media') {
        $oldName = basename((string)($_POST['old_filename'] ?? ''));
        $newName = basename((string)($_POST['new_filename'] ?? ''));
        $newName = preg_replace('/[^a-zA-Z0-9_\-\.]/', '_', $newName);
        $newName = preg_replace_callback('/\.[^.]+$/', fn($m) => strtolower($m[0]), $newName);
        $confirmed = $_POST['confirmed'] ?? null;
        try {
            if ($newName === '') throw new RuntimeException(t('err_filename_empty'));
            if (!mediaValidFilename($oldName) || !mediaValidFilename($newName) || strtolower(pathinfo($oldName, PATHINFO_EXTENSION)) !== strtolower(pathinfo($newName, PATHINFO_EXTENSION))) throw new RuntimeException(t('err_media_extension_change'));
            if (!is_file(MEDIA_DIR . '/' . $oldName)) throw new RuntimeException(t('err_original_file_not_found'));
            if (file_exists(MEDIA_DIR . '/' . $newName)) throw new RuntimeException(sprintf(t('err_rename_target_exists'), $newName));
            $count = mediaReferenceCount($oldName);
            if ($count > 0 && $confirmed === null) {
                header('Content-Type: application/json');
                echo json_encode(['success'=>false,'require_confirm'=>true,'message'=>sprintf(t('media_rename_in_use_confirm'), $count)]);
                exit;
            }
            $result = mediaRenameExisting($oldName, $newName, $confirmed === '1');
            $success = true;
            $message = sprintf(t('msg_media_renamed'), $newName);
            if ($confirmed === '1') $message .= sprintf(t('msg_media_links_updated'), $result['updated']);
        } catch (Throwable $error) {
            $success = false;
            $message = $error->getMessage();
        }
        if (isset($_POST['ajax_request'])) {
            header('Content-Type: application/json');
            echo json_encode(['success'=>$success,'message'=>$message]);
            exit;
        }
    }
    elseif ($_POST['save_action'] === 'ssg_save_settings') {
        $settings['ssg_dir'] = $_POST['ssg_dir'] ?? '';
        $settings['ssg_mode'] = in_array($_POST['ssg_mode'] ?? '', ['server', 'export'], true) ? $_POST['ssg_mode'] : 'server';
        $settings['ssg_server_structure'] = in_array($_POST['ssg_server_structure'] ?? '', ['directory', 'file'], true) ? $_POST['ssg_server_structure'] : 'directory';
        $settings['ssg_export_structure'] = in_array($_POST['ssg_export_structure'] ?? '', ['directory', 'file'], true) ? $_POST['ssg_export_structure'] : 'file';
        $settings['ssg_structure'] = $settings['ssg_mode'] === 'export' ? $settings['ssg_export_structure'] : $settings['ssg_server_structure'];
        $settings['ssg_link_mode'] = in_array($_POST['ssg_link_mode'] ?? '', ['relative', 'absolute'], true) ? $_POST['ssg_link_mode'] : 'relative';
        if (isset($_POST['ssg_root_url'])) $settings['ssg_root_url'] = trim($_POST['ssg_root_url']);
        try {
            $settings = mikanBoxApplySsgMediaLocation($settings, $_POST);
        } catch (RuntimeException $error) {
            mikanBoxAdminDone('admin.php?view=settings#ssg', $error->getMessage(), [], false);
        }
        if (saveSettings($settings)) {
            $message = t('msg_update_success');
        } else {
            $message = t('err_save_failed');
        }
        // Update helper variables for immediate use in UI
        $ssgDir = $settings['ssg_dir'] ?? '';
        $lastSsgRelPath = '../' . (($ssgDir !== '') ? rtrim($ssgDir, '/') . '/' : '');
    }
    elseif ($_POST['save_action'] === 'ssg_build') {
        require_once __DIR__ . '/lib/ssg.php';

        $ssgMode = in_array($_POST['ssg_mode'] ?? ($settings['ssg_mode'] ?? 'server'), ['server', 'export'], true)
            ? ($_POST['ssg_mode'] ?? ($settings['ssg_mode'] ?? 'server'))
            : 'server';
        $ssgLinkMode = in_array($_POST['ssg_link_mode'] ?? ($settings['ssg_link_mode'] ?? 'relative'), ['relative', 'absolute'], true)
            ? ($_POST['ssg_link_mode'] ?? ($settings['ssg_link_mode'] ?? 'relative'))
            : 'relative';
        if ($ssgMode === 'server') $ssgLinkMode = 'absolute';
        if ($ssgMode === 'export' && trim($activeSsgDir) === '') {
            $activeSsgDir = 'export';
            $activeSsgAbsPath = $siteRoot . '/export';
            $activeSsgRelPath = '../export/';
        }

        $ssgServerStructure = in_array($_POST['ssg_server_structure'] ?? ($settings['ssg_server_structure'] ?? 'directory'), ['directory', 'file'], true)
            ? ($_POST['ssg_server_structure'] ?? ($settings['ssg_server_structure'] ?? 'directory'))
            : 'directory';
        $ssgExportStructure = in_array($_POST['ssg_export_structure'] ?? ($settings['ssg_export_structure'] ?? 'file'), ['directory', 'file'], true)
            ? ($_POST['ssg_export_structure'] ?? ($settings['ssg_export_structure'] ?? 'file'))
            : 'file';
        $ssgStructure = in_array($_POST['ssg_structure'] ?? '', ['directory', 'file'], true)
            ? $_POST['ssg_structure']
            : ($ssgMode === 'export' ? $ssgExportStructure : $ssgServerStructure);
        if ($ssgMode === 'export') {
            $ssgExportStructure = $ssgStructure;
        } else {
            $ssgServerStructure = $ssgStructure;
        }

        $settings['ssg_dir'] = $activeSsgDir;
        $settings['ssg_structure'] = $ssgStructure;
        $settings['ssg_server_structure'] = $ssgServerStructure;
        $settings['ssg_export_structure'] = $ssgExportStructure;
        $settings['ssg_mode'] = $ssgMode;
        $settings['ssg_link_mode'] = $ssgLinkMode;
        if (isset($_POST['ssg_root_url'])) $settings['ssg_root_url'] = trim($_POST['ssg_root_url']);
        try {
            $settings = mikanBoxApplySsgMediaLocation($settings, $_POST);
        } catch (RuntimeException $error) {
            mikanBoxAdminDone('admin.php?view=settings#ssg', $error->getMessage(), [], false);
        }
        $renderer = new MikanBoxRenderer($settings);

        $ssgOpts = [
            'structure' => $settings['ssg_structure'],
            'selected_pages' => [], // Build all that are public_static
            'output_mode' => $ssgMode,
            'link_mode' => $ssgLinkMode,
            'copy_media' => $ssgMode === 'export',
        ];

        $ssg = new MikanBoxSSG($renderer, $activeSsgAbsPath, $ssgOpts);
        $ssg->clear(); // Remove old files (handles structure format changes)
        $results = $ssg->build();
        $built = array_filter($results, fn($r) => strpos($r, 'Error') === false);
        $errors = array_filter($results, fn($r) => strpos($r, 'Error') !== false);
        $message = t('msg_ssg_finished', count($built));
        if (!empty($errors)) $message .= ' / ' . implode(', ', $errors);
        if (empty($results)) $message .= t('msg_html_pages_none');
        
        // What this build covered, for the state shown beside the build button.
        if (empty($errors)) $settings['last_build'] = mikanBoxBuildRecord();
        $saved = saveSettings($settings);
        if (!$saved) {
            $message .= ' / ' . t('err_save_failed');
        }
        // The SSG panel builds in place, so the result goes back as JSON and the
        // user keeps the screen they were on.
        if (isset($_POST['ajax_request'])) {
            header('Content-Type: application/json');
            echo json_encode([
                'success' => $saved && empty($errors),
                'message' => $message,
                'count'   => count($built),
            ]);
            exit;
        }
        $_SESSION['admin_message'] = $message;
        header("Location: admin.php?view=settings#ssg");
        exit;
    }
    elseif ($_POST['save_action'] === 'ssg_clear') {
        require_once __DIR__ . '/lib/ssg.php';
        $ssg = new MikanBoxSSG($renderer, $activeSsgAbsPath, []);
        $msg = $ssg->clear();
        $message = "Cleared: " . $msg;
    }
    elseif ($_POST['save_action'] === 'ssg_delete_page') {
        require_once __DIR__ . '/lib/ssg.php';
        $pid = $_POST['id'];
        $ssg = new MikanBoxSSG($renderer, $activeSsgAbsPath, []);
        $count = $ssg->deletePage($pid);
        $message = "Static files for '$pid' deleted ($count files).";
    }
    elseif ($_POST['save_action'] === 'set_mcp_enabled') {
        $saved = mikanBoxMcpSetEnabled(($_POST['mcp_enabled'] ?? '') === '1');
        mikanBoxAdminDone(basename(__FILE__) . '#mcp-api-key', $saved ? t('msg_update_success') : t('err_save_failed'), [], (bool)$saved);
    }
    elseif ($_POST['save_action'] === 'generate_mcp_key') {
        // A named key: the key itself is shown once, in the response; only its fingerprint is kept.
        $newKey = mikanBoxMcpKeyAdd($settings, (string)($_POST['mcp_key_name'] ?? ''));
        if ($newKey === '') {
            mikanBoxAdminDone(basename(__FILE__) . '#mcp-api-key', t('err_mcp_key_limit', MIKANBOX_MCP_KEY_LIMIT), [], false);
        }
        // 保存はストレージ層へ通す（SQLite版ではデータベースが読み取り元になるため、
        // settings.json への直接書き込みでは発行したキーが反映されない）。
        $saved = saveSettings($settings);
        mikanBoxAdminDone(basename(__FILE__) . '#mcp-api-key', $saved ? t('msg_mcp_key_generated') : t('err_save_failed'), ['mcp_api_key' => $saved ? $newKey : ''], (bool)$saved);
    }
    elseif ($_POST['save_action'] === 'revoke_mcp_key') {
        $saved = mikanBoxMcpKeyRevoke($settings, (string)($_POST['mcp_key_id'] ?? '')) && saveSettings($settings);
        mikanBoxAdminDone(basename(__FILE__) . '#mcp-api-key', $saved ? t('msg_mcp_key_revoked') : t('err_save_failed'), [], (bool)$saved);
    }
    elseif ($_POST['save_action'] === 'change_status') {
        $id = $_POST['id'];
        $status = $_POST['status'];
        $data = loadData(POSTS_DIR, $id);
        if ($data) {
            $previous = $data;
            $data['status'] = $status;
            $data = mikanBoxApplyPageDates(mikanBoxNormalizeLegacyPage($data), $previous);
            if (saveData(POSTS_DIR, $id, $data)) {
                require_once __DIR__ . '/lib/ssg.php';
                $ssgOpts = [
                    'structure' => $settings['ssg_structure'] ?? 'directory',
                    'copy_media' => ($settings['ssg_mode'] ?? 'server') === 'export',
                    'selected_pages' => [$id]
                ];
                $ssg = new MikanBoxSSG($renderer, $activeSsgAbsPath, $ssgOpts);
                if ($status === 'public_static') {
                    $ssg->build();
                } else {
                    $ssg->deletePage($id);
                }
                $message = t('msg_status_changed', $id);
            }
        }
    }
}
skip_post_actions:

// Return JSON response for AJAX saves and skip rendering page
if (isset($_POST['ajax_request'])) {
    $responseData = [
        'success' => empty($passwordSaveFailed) && empty($pageSaveFailed),
        'message' => $message ?? t('msg_update_success'),
        'editId' => $editId ?? null
    ];
    if (isset($pageIdConflict)) {
        http_response_code(409);
        $responseData['page_id_conflict'] = $pageIdConflict;
    }
    // Compute preview URL for page saves so JS can inject/update the preview button
    if (($_POST['save_action'] ?? '') === 'save_page' && empty($pageSaveFailed) && isset($editId)) {
        $savedStatus = $_POST['status'] ?? 'draft';
        $ssgStruct = $settings['ssg_structure'] ?? 'directory';
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $siteDir = dirname(dirname($_SERVER['SCRIPT_NAME']));
        if ($siteDir === '/' || $siteDir === '.') $siteDir = '';
        $siteBaseUrl = $scheme . '://' . $_SERVER['HTTP_HOST'] . $siteDir;
        $savedPage = loadData(POSTS_DIR, $editId);
        $responseData['updated_at'] = $savedPage['updated_at'] ?? '';
        $savedExtension = mikanBoxFormatExtension(mikanBoxPageOutputFormat($savedPage));
        if ($savedExtension !== null) {
            // Markdown-only and data pages live at /id.<extension> in every URL style.
            $ssgDirForUrl = $settings['ssg_dir'] ?? '';
            $root = $savedStatus === 'public_static'
                ? (!empty($settings['ssg_root_url']) ? rtrim($settings['ssg_root_url'], '/') : $siteBaseUrl . (($ssgDirForUrl !== '') ? '/' . trim($ssgDirForUrl, '/') : ''))
                : $siteBaseUrl;
            $responseData['preview_url'] = $root . '/' . $editId . '.' . $savedExtension;
        } elseif ($editId === 'index') {
            $responseData['preview_url'] = $siteBaseUrl . '/';
        } elseif ($savedStatus === 'public_static') {
            $ssgDirForUrl = $settings['ssg_dir'] ?? '';
            $staticRoot = !empty($settings['ssg_root_url'])
                ? rtrim($settings['ssg_root_url'], '/')
                : $siteBaseUrl . (($ssgDirForUrl !== '') ? '/' . trim($ssgDirForUrl, '/') : '');
            $responseData['preview_url'] = $staticRoot . '/' . $editId . ($ssgStruct === 'directory' ? '/' : '.html');
        } else {
            $responseData['preview_url'] = $siteBaseUrl . '/' . $editId;
        }
    }
    header('Content-Type: application/json; charset=utf-8');
    if (ob_get_length()) ob_clean();
    echo json_encode($responseData, JSON_UNESCAPED_UNICODE);
    exit;
}

// --- Fetch data for edit mode ---
$editData = null;
// $editId might be set in POST processing, so only fetch from GET if null
if ($editId === null) {
    $editId = isset($_GET['edit']) ? $_GET['edit'] : null;
}

if ($editId) {
    if ($view === 'pages') $editData = loadData(POSTS_DIR, $editId);
    elseif ($view === 'components') $editData = loadData(COMPONENTS_DIR, $editId);
}

// --- AJAX Editor Fragment Endpoint ---
if (isset($_GET['ajax_editor'])) {
    $helpFile = (getSystemLanguage() === 'ja') ? 'https://yoshihiko.com/mikanbox/help_ja.html' : 'https://yoshihiko.com/mikanbox/help_en.html';
    $site_name = $settings['site_name'] ?? SITE_NAME;
    $ssgDir = $settings['ssg_dir'] ?? ($settings['last_ssg_dir'] ?? '');
    $lastSsgRelPath = '../' . (($ssgDir !== '') ? rtrim($ssgDir, '/') . '/' : '');
    ob_start();
    if ($view === 'pages') {
        include __DIR__ . '/views/page-editor.php';
    } elseif ($view === 'components') {
        include __DIR__ . '/views/design-editor.php';
    }
    $htmlFromFragment = ob_get_clean();
    if (ob_get_length()) ob_clean(); // Clean the top-level buffer
    header('Content-Type: text/html; charset=UTF-8');
    echo $htmlFromFragment;
    exit;
}

// --- AJAX Media Fragment Endpoint ---
if (isset($_GET['ajax_media'])) {
    ob_start();
    include __DIR__ . '/views/media.php';
    $html = ob_get_clean();
    header('Content-Type: text/html; charset=UTF-8');
    echo $html;
    exit;
}

// --- AJAX Pages List Fragment Endpoint ---
if (isset($_GET['ajax_pages'])) {
    $helpFile = (getSystemLanguage() === 'ja') ? 'https://yoshihiko.com/mikanbox/help_ja.html' : 'https://yoshihiko.com/mikanbox/help_en.html';
    $editId = null;
    ob_start();
    include __DIR__ . '/views/pages.php';
    $html = ob_get_clean();
    header('Content-Type: text/html; charset=UTF-8');
    echo $html;
    exit;
}

// --- AJAX Comps List Fragment Endpoint ---
if (isset($_GET['ajax_comps'])) {
    $helpFile = (getSystemLanguage() === 'ja') ? 'https://yoshihiko.com/mikanbox/help_ja.html' : 'https://yoshihiko.com/mikanbox/help_en.html';
    $editId = null;
    ob_start();
    include __DIR__ . '/views/design.php';
    $html = ob_get_clean();
    header('Content-Type: text/html; charset=UTF-8');
    echo $html;
    exit;
}

// ==========================================
// Admin Panel HTML
// ==========================================
$helpFile = (getSystemLanguage() === 'ja') ? 'https://yoshihiko.com/mikanbox/help_ja.html' : 'https://yoshihiko.com/mikanbox/help_en.html';
if (ob_get_length()) ob_clean();
?>
<!DOCTYPE html>
<html lang="<?= getSystemLanguage() ?>">
<head>
    <meta charset="UTF-8">
    <title><?= mikanBoxAdminTitle($settings) ?></title>
    <link href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:opsz,wght,FILL,GRAD@24,400,0,0&display=block" rel="stylesheet">
    <link rel="stylesheet" href="admin.css?v=<?= $installedVersion ?>">
</head>
<body>
<script>(function(){
    // ページ読み込み中の全transitionを抑制（scrollイベントによるフラッシュ防止）
    var s=document.createElement('style');s.id='init-notransition';
    s.textContent='body,.side-nav a{transition:none!important}';
    document.head.appendChild(s);
    var bg=sessionStorage.getItem('mikan_bg');
    if(bg){document.body.style.backgroundColor=bg;sessionStorage.removeItem('mikan_bg');}
})();</script>

<?php
function getIcon($name) {
    $icons = [
        'page' => 'description',
        'component' => 'widgets',
        'media' => 'image',
        'save' => 'save',
        'view' => 'visibility',
        'upload' => 'upload',
        'video' => 'videocam',
        'audio' => 'music_note',
        'cloud' => 'cloud_upload',
        'logout' => 'logout',
        'globe' => 'language',
        'sparkles' => 'auto_awesome',
        'edit' => 'edit',
        'delete' => 'delete',
        'download' => 'download',
        'arrow_back' => 'arrow_back',
        'add' => 'add',
        'copy' => 'content_copy',
        'open_in_new' => 'open_in_new',
        'reset' => 'restart_alt',
        'check' => 'check',
        'visual' => 'edit_square'
    ];
    $iconName = $icons[$name] ?? '';
    return $iconName ? '<span class="material-symbols-outlined icon">' . $iconName . '</span>' : '';
}
?>


<div id="drop-zone"><?= getIcon('cloud') ?> <?= t('hint_drop_upload') ?></div>

<nav class="side-nav">
    <div class="side-nav-brand">
        <span class="emoji">🍊</span>
        <span class="text">mikanBox<br>flat</span>
    </div>
    
    <a href="#pages" class="nav-pages" title="<?= t('nav_pages') ?>">
        <?= getIcon('page') ?>
        <span><?= t('nav_pages') ?></span>
    </a>

    <?php if ($view === 'pages' && ($editId !== null || isset($_GET['new']))): ?>
    <a href="#page-editor" class="nav-edit active" data-editor-type="page" title="<?= t('btn_edit') ?>">
        <?= getIcon('edit') ?>
        <span><?= t('btn_edit') ?></span>
        <span class="close-badge" data-url="admin.php#pages" title="<?= t('btn_close') ?>">×</span>
    </a>
    <?php endif; ?>
    <a href="#site" class="nav-settings" title="<?= t('nav_settings') ?>">
        <?= getIcon('save') ?>
        <span><?= t('nav_settings') ?></span>
    </a>
    <a href="#design" class="nav-design" title="<?= t('nav_design') ?>">
        <?= getIcon('component') ?>
        <span><?= t('nav_design') ?></span>
    </a>

    <?php if ($view === 'components' && ($editId !== null || isset($_GET['new']))): ?>
    <a href="#design-editor" class="nav-edit active" data-editor-type="design" title="<?= t('btn_edit') ?>">
        <?= getIcon('edit') ?>
        <span><?= t('btn_edit') ?></span>
        <span class="close-badge" data-url="admin.php#design" title="<?= t('btn_close') ?>">×</span>
    </a>
    <?php endif; ?>

    <a href="#media" class="nav-media" title="<?= t('nav_media') ?>">
        <?= getIcon('media') ?>
        <span><?= t('nav_media') ?></span>
    </a>
</nav>
<div class="main">
    <!-- ==============================================
         Main Unified View (All sections via includes)
         ============================================== -->
    <?php if (!empty($deviceNotice)): ?>
    <div class="error" role="alert" style="margin: 0 0 16px;"><?= htmlspecialchars($deviceNotice, ENT_QUOTES, 'UTF-8') ?></div>
    <?php endif; ?>
    <div class="page-top-links">
        <a href="<?= $lastSsgRelPath ?>" target="_blank"><?= t('admin_view_site') ?></a>
        <?php if (getenv('MIKANBOX_DESKTOP_READY') === false && !$deviceMode && !($migrateUntil && mikanBoxCurrentDevice())): ?><form method="post" action="<?= htmlspecialchars(basename(__FILE__), ENT_QUOTES, 'UTF-8') ?>" style="display:inline;margin:0;"><input type="hidden" name="logout_action" value="1"><input type="hidden" name="csrf_token" value="<?= htmlspecialchars((string)($_SESSION['csrf_token'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"><button type="submit" class="link-button"><?= t('admin_logout') ?></button></form><?php endif; ?>
    </div>
    <?php if (mikanBoxCliServerWithoutRouter()): ?><p class="admin-alert" role="alert"><?= htmlspecialchars(t('warn_cli_server_no_router'), ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
    <?php if (($mbDataProbe = mikanBoxDataProtectionProbe()) !== null): ?><p class="admin-alert" id="data-protection-alert" role="alert" hidden data-probe="<?= htmlspecialchars($mbDataProbe, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars(t('warn_data_dir_readable'), ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
    
    <!-- Category Cloud -->
    <?php
    $allPageIds = getFileList(POSTS_DIR);
    $allCategories = [];
    foreach ($allPageIds as $pid) {
        $pData = loadData(POSTS_DIR, $pid);
        if ($pData && !empty($pData['category'])) {
            $cats = array_filter(array_map('trim', explode(',', $pData['category'])));
            foreach ($cats as $c) {
                if ($c !== '') $allCategories[] = $c;
            }
        }
    }
    if (!empty($settings['category_candidates'])) {
        $registeredCats = array_filter(array_map('trim', explode(',', $settings['category_candidates'])));
        foreach ($registeredCats as $c) {
            if ($c !== '') $allCategories[] = $c;
        }
    }
    $allCategories = array_unique($allCategories);
    
    $selectedCat = $_GET['cat'] ?? '';
    if ($selectedCat !== '' && !in_array($selectedCat, $allCategories)) {
        $allCategories[] = $selectedCat;
    }
    sort($allCategories);
    // Structural "_" categories follow the ordinary ones and are shown dimmed.
    usort($allCategories, fn($a, $b) => [mikanBoxIsStructuralCategory($a), $a] <=> [mikanBoxIsStructuralCategory($b), $b]);
    ?>
    <div class="category-cloud-wrap">
        <div class="category-cloud">
            <span class="category-cloud-label"><?= t('category_cloud_label') ?></span>
            <a href="?cat=" class="category-cloud-tag <?= $selectedCat === '' ? 'active' : '' ?>">
                <?= t('all_pages') ?>
            </a>
            <?php foreach ($allCategories as $c): ?>
                <span class="category-cloud-tag-wrap">
                    <a href="?cat=<?= urlencode($c) ?>" class="category-cloud-tag <?= $selectedCat === $c ? 'active' : '' ?><?= mikanBoxIsStructuralCategory($c) ? ' is-structural' : '' ?>"<?= mikanBoxIsStructuralCategory($c) ? ' title="' . htmlspecialchars(t('category_structural_hint')) . '"' : '' ?>>
                        <?= htmlspecialchars($c) ?>
                    </a>
                    <span class="category-delete-badge" data-category="<?= htmlspecialchars($c) ?>" title="<?= t('category_delete_confirm_title') ?>">&times;</span>
                </span>
            <?php endforeach; ?>
            <span class="category-control-group" style="display: inline-flex; align-items: center; gap: 8px; white-space: nowrap;">
                <span class="category-cloud-divider" style="margin: 0;">|</span>
                <a href="#" class="category-cloud-tag btn-add-cat" style="border-style: dashed; background: transparent; display: inline-flex; align-items: center; gap: 5px;">
                    <?= getIcon('add') ?> <?= t('btn_add') ?>
                </a>
                <a href="#" class="category-cloud-tag btn-toggle-del-cat" style="border-style: dashed; background: transparent; display: inline-flex; align-items: center; gap: 5px;">
                    <?= getIcon('delete') ?> <?= t('btn_delete') ?>
                </a>
                <input type="text" id="new-category-input" placeholder="<?= t('placeholder_new_category') ?>" style="display: none; width: 120px; padding: 4px 10px; border-radius: 8px; border: 1px solid #ff8c00; font-size: 0.85rem; height: 30px; box-sizing: border-box; vertical-align: middle;">
            </span>
        </div>
    </div>

    <?php include __DIR__ . '/views/pages.php'; ?>

    <?php include __DIR__ . '/views/site.php'; ?>

    <?php include __DIR__ . '/views/design.php'; ?>

    <?php include __DIR__ . '/views/media.php'; ?>




    <script>window.__MIKAN_UI = <?= json_encode(['confirmTitle' => t('btn_delete'), 'confirmOk' => t('btn_delete_confirm'), 'cancel' => t('btn_cancel'), 'saveFailed' => t('err_save_failed'), 'done' => t('msg_update_success'), 'networkError' => t('err_network_error'), 'sessionExpired' => t('err_session_expired')], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;</script>
    <?= mikanBoxInlineAdminScript('admin-ui.js') ?>    <script>
    // ブラウザのスクロール復元を無効にして競合させない
    if ('scrollRestoration' in history) history.scrollRestoration = 'manual';
    let restoredReloadPosition = false;
    function reloadPreservingPosition() {
        try {
            const open = [...document.querySelectorAll('details')].map(detail => detail.open);
            sessionStorage.setItem('mikanbox-reload-position', JSON.stringify({y: window.scrollY, open}));
        } catch (e) {}
        window.location.reload();
    }
    (function restoreReloadPosition() {
        try {
            const saved = JSON.parse(sessionStorage.getItem('mikanbox-reload-position') || 'null');
            if (!saved) return;
            sessionStorage.removeItem('mikanbox-reload-position');
            // A position kept before an update that never came back here (signed out, closed tab) is not used later.
            if (saved.at && Date.now() - saved.at > 300000) return;
            restoredReloadPosition = true;
            document.querySelectorAll('details').forEach((detail, i) => { if (saved.open[i] !== undefined) detail.open = saved.open[i]; });
            // Frames do not run in a background tab, so the position is also set on a timer.
            const back = () => window.scrollTo({top: saved.y, behavior: 'instant'});
            requestAnimationFrame(back);
            setTimeout(back, 60);
        } catch (e) {}
    })();

    // エディター読み込み時: 遅延なしで即スムーズスクロール開始（window.onload より大幅に早い）
    (function() {
        if (restoredReloadPosition) return;
        var hash = window.location.hash;
        if (hash === '#page-editor' || hash === '#design-editor' || hash === '#pages' || hash === '#media') {
            var el = document.querySelector(hash);
            if (el) el.scrollIntoView({ behavior: 'smooth' });
        }
    })();

    const dropZone = document.getElementById('drop-zone');
    const fileInput = document.getElementById('file-input');
    const uploadForm = document.getElementById('upload-form');

    // Files can be dropped only on the Media section (they are uploaded there). Elsewhere the
    // page shows "no drop" instead of silently uploading, and file inputs (such as the import
    // forms) keep the browser's own behaviour of taking the dropped file.
    const isFileInput = (target) => target instanceof Element && target.matches('input[type="file"]');
    const inMediaSection = (target) => target instanceof Element && !!target.closest('#media, #drop-zone');

    window.addEventListener('dragover', (e) => {
        if (isFileInput(e.target)) return;
        e.preventDefault();
        const allowed = inMediaSection(e.target) && !!uploadForm;
        if (e.dataTransfer) e.dataTransfer.dropEffect = allowed ? 'copy' : 'none';
        if (dropZone) dropZone.classList.toggle('active', allowed);
    });

    window.addEventListener('dragleave', (e) => {
        if (e.relatedTarget === null && dropZone) {
            dropZone.classList.remove('active');
        }
    });

    window.addEventListener('drop', async (e) => {
        if (isFileInput(e.target)) return;
        e.preventDefault();
        if (dropZone) dropZone.classList.remove('active');
        if (!inMediaSection(e.target)) return;
        const files = e.dataTransfer.files;
        if (files.length > 0 && uploadForm) {
            // Build from the form itself rather than by hand, so every field it
            // carries (csrf token, upload options) is included automatically and
            // dropped files behave exactly like files picked through the input.
            const formData = new FormData(uploadForm);
            formData.set('image', files[0]);
            await doMediaUpload(formData);
        }
    });

    if (uploadForm) {
        uploadForm.addEventListener('submit', async (e) => {
            e.preventDefault();
            await doMediaUpload(new FormData(uploadForm));
        });
    }

    // Remember the upload options across page loads. These are per-operator
    // conveniences rather than site configuration, so they live in the browser
    // instead of settings.json.
    (function initUploadOptions() {
        const optResize = document.getElementById('opt-resize');
        const optMaxDim = document.getElementById('opt-max-dim');
        const optWebp = document.getElementById('opt-webp');
        if (!optResize && !optWebp) return;

        const KEY = 'mikanbox_upload_options';
        let saved = {};
        try { saved = JSON.parse(localStorage.getItem(KEY)) || {}; } catch (e) { saved = {}; }

        if (optResize && typeof saved.resize === 'boolean') optResize.checked = saved.resize;
        if (optMaxDim && saved.maxDim) optMaxDim.value = saved.maxDim;
        if (optWebp && typeof saved.webp === 'boolean') optWebp.checked = saved.webp;

        const details = document.getElementById('upload-options');
        if (details && saved.open) details.open = true;

        const persist = () => {
            try {
                localStorage.setItem(KEY, JSON.stringify({
                    resize: optResize ? optResize.checked : false,
                    maxDim: optMaxDim ? optMaxDim.value : '',
                    webp: optWebp ? optWebp.checked : false,
                    open: details ? details.open : false
                }));
            } catch (e) { /* private mode: fall back to per-session defaults */ }
        };

        [optResize, optMaxDim, optWebp].forEach((el) => {
            if (el) el.addEventListener('change', persist);
        });
        if (details) details.addEventListener('toggle', persist);
    })();

    async function doMediaUpload(formData) {
        const btn = document.getElementById('upload-btn');
        const origHtml = btn ? btn.innerHTML : '';
        if (btn) { btn.textContent = '<?= t('msg_uploading') ?>'; btn.disabled = true; }
        formData.append('ajax_request', '1');
        const urlParams = new URLSearchParams(window.location.search);
        const cat = urlParams.get('cat') || '';
        if (cat && !formData.has('cat')) {
            formData.append('cat', cat);
        }
        try {
            const res = await fetch(window.location.href, { method: 'POST', body: formData });
            const json = await res.json().catch(() => ({}));
            showToast(json.message || '', !json.success);
            if (json.success) {
                if (fileInput) fileInput.value = '';
                await refreshMediaGrid();
            }
        } catch(err) {
            showToast('<?= t('err_upload_failed') ?>', true);
        } finally {
            if (btn) { btn.innerHTML = origHtml; btn.disabled = false; }
        }
    }

    // Keep the viewport stable while a refreshed list replaces its old DOM.
    let listRefreshCount = 0, savedOverflowAnchor = '';

    // ---- Navigation scrolling (open/close editors) -------------------------------
    // A smooth scroll can be cut short by a list refresh that restores the old position,
    // by images or fonts changing the layout, or by the browser skipping the animation.
    // settleScroll() scrolls, then checks where the target ended up and corrects it.
    let navigationScrollPending = 0;
    // Scroll to an element by its measured position (window.scrollTo), not scrollIntoView:
    // the result is the same in every browser and can be checked afterwards.
    function viewportHeight() { return window.innerHeight || document.documentElement.clientHeight || 800; }
    function scrollToElement(el, block, behavior) {
        const rect = el.getBoundingClientRect();
        let top = rect.top + window.scrollY;
        if (block === 'center' && rect.height < viewportHeight()) top -= (viewportHeight() - rect.height) / 2;
        window.scrollTo({ top: Math.max(0, Math.round(top)), behavior });
    }
    function settleScroll(getTarget) {
        const first = getTarget();
        if (!first || !first.el) return Promise.resolve();
        navigationScrollPending++;
        return new Promise(resolve => {
            let finished = false;
            const finish = () => {
                if (finished) return;
                finished = true;
                window.removeEventListener('scrollend', onEnd);
                const target = getTarget();
                if (target && target.el) {
                    const rect = target.el.getBoundingClientRect();
                    const inView = target.block === 'center'
                        ? rect.top >= 0 && rect.bottom <= viewportHeight()
                        : Math.abs(rect.top) <= 40;
                    if (!inView) scrollToElement(target.el, target.block || 'start', 'instant');
                }
                navigationScrollPending--;
                resolve();
            };
            let endTimer;
            const onEnd = () => { clearTimeout(endTimer); endTimer = setTimeout(finish, 80); };
            window.addEventListener('scrollend', onEnd);
            scrollToElement(first.el, first.block || 'start', 'smooth');
            setTimeout(finish, 1200); // also when no scroll was needed or scrollend is unsupported
        });
    }

    function replaceListPreservingScroll(oldList, newList) {
        if (!oldList || !newList) return;
        const y = window.scrollY;
        const root = document.documentElement;
        if (listRefreshCount++ === 0) {
            savedOverflowAnchor = root.style.overflowAnchor;
            root.style.overflowAnchor = 'none';
        }
        // Reserve the old height until the replacement has been laid out.
        newList.style.minHeight = oldList.getBoundingClientRect().height + 'px';
        oldList.replaceWith(newList);
        // While an editor is being opened or closed, its own scroll decides the position.
        const keepPosition = navigationScrollPending === 0;
        const replacedAt = performance.now();
        if (keepPosition) window.scrollTo({top: y, behavior: 'instant'});
        requestAnimationFrame(() => {
            newList.style.minHeight = '';
            // Only right after the replacement: a frame delayed in a background tab must not
            // pull the page back long after something else has scrolled it.
            if (keepPosition && navigationScrollPending === 0 && performance.now() - replacedAt < 200) window.scrollTo({top: y, behavior: 'instant'});
            requestAnimationFrame(() => {
                if (--listRefreshCount === 0) root.style.overflowAnchor = savedOverflowAnchor;
            });
        });
    }

    async function refreshMediaGrid() {
        try {
            const urlParams = new URLSearchParams(window.location.search);
            urlParams.set('ajax_media', '1');
            const res = await fetch('?' + urlParams.toString());
            const html = await res.text();
            const temp = document.createElement('div');
            temp.innerHTML = html;
            const newWrap = temp.querySelector('#media-list-wrap');
            const oldWrap = document.querySelector('#media-list-wrap');
            replaceListPreservingScroll(oldWrap, newWrap);
        } catch(err) {}
    }

    async function refreshPageList() {
        try {
            const urlParams = new URLSearchParams(window.location.search);
            urlParams.set('ajax_pages', '1');
            urlParams.set('view', 'pages');
            const res = await fetch('?' + urlParams.toString());
            const html = await res.text();
            const temp = document.createElement('div');
            temp.innerHTML = html;
            const newWrap = temp.querySelector('#pages-table-wrap');
            const oldWrap = document.querySelector('#pages-table-wrap');
            replaceListPreservingScroll(oldWrap, newWrap);
            // Also refresh pagination controls if any
            const newPag = temp.querySelector('#pages .pagination');
            const oldPag = document.querySelector('#pages .pagination');
            if (newPag && oldPag) {
                oldPag.outerHTML = newPag.outerHTML;
            } else if (oldPag) {
                oldPag.remove();
            } else if (newPag) {
                const tableWrap = document.querySelector('#pages-table-wrap');
                if (tableWrap) tableWrap.parentNode.insertBefore(newPag, tableWrap.nextSibling);
            }
        } catch(err) {}
    }

    async function refreshCompList() {
        try {
            const res = await fetch('?ajax_comps=1&view=design');
            const html = await res.text();
            const temp = document.createElement('div');
            temp.innerHTML = html;
            const newWrap = temp.querySelector('#comps-table-wrap');
            const oldWrap = document.querySelector('#comps-table-wrap');
            replaceListPreservingScroll(oldWrap, newWrap);
        } catch(err) {}
    }

    // save_action値がメディア操作（AJAXで別途ハンドリングされる）かどうかを判定
    function isMediaFormAction(action) {
        return action === 'resize_media' || action === 'delete_media' || action === 'rename_media' || action === 'convert_media_webp';
    }

    // Resize, rename and delete media forms - event delegation
    document.addEventListener('submit', async function(e) {
        const form = e.target;
        const actionInput = form.querySelector('input[name="save_action"]');
        if (!actionInput) return;
        const action = actionInput.value;
        if (isMediaFormAction(action)) {
            e.preventDefault();
            
            if (action === 'delete_media') {
                const confirmed = await window.showConfirmDialog('<?= t('hint_confirm_delete') ?>', '<?= t('btn_delete') ?>', '<?= t('btn_delete_confirm') ?>', 'btn-red');
                if (!confirmed) return;
            }
            if (action === 'convert_media_webp') {
                // The file name and the links that use it change, so ask first (as in Cloud).
                const fileName = form.querySelector('input[name="filename"]')?.value || '';
                const confirmed = await window.showConfirmDialog(<?= json_encode(t('confirm_media_webp')) ?>.replace('%s', fileName), <?= json_encode(t('btn_convert_webp')) ?>, <?= json_encode(t('btn_convert_webp')) ?>, 'btn-blue');
                if (!confirmed) return;
            }
            const formData = new FormData(form);
            formData.append('ajax_request', '1');
            try {
                const res = await fetch(window.location.href, { method: 'POST', body: formData });
                const json = await res.json().catch(() => ({}));
                
                if (action === 'rename_media' && json.require_confirm) {
                    const dialog = document.getElementById('rename-confirm-dialog');
                    const msgEl = document.getElementById('rename-dialog-message');
                    const btnCancel = document.getElementById('btn-rename-cancel');
                    const btnOnly = document.getElementById('btn-rename-only');
                    const btnUpdate = document.getElementById('btn-rename-update');
                    
                    if (dialog && msgEl && btnCancel && btnOnly && btnUpdate) {
                        msgEl.textContent = json.message;
                        dialog.showModal();
                        
                        const choice = await new Promise((resolve) => {
                            const onCancel = () => { dialog.close(); resolve('cancel'); };
                            const onOnly = () => { dialog.close(); resolve('only'); };
                            const onUpdate = () => { dialog.close(); resolve('update'); };
                            
                            btnCancel.addEventListener('click', onCancel, { once: true });
                            btnOnly.addEventListener('click', onOnly, { once: true });
                            btnUpdate.addEventListener('click', onUpdate, { once: true });
                            
                            dialog.addEventListener('close', () => {
                                btnCancel.removeEventListener('click', onCancel);
                                btnOnly.removeEventListener('click', onOnly);
                                btnUpdate.removeEventListener('click', onUpdate);
                                resolve('cancel');
                            }, { once: true });
                        });
                        
                        if (choice === 'update') {
                            formData.append('confirmed', '1');
                            const res2 = await fetch(window.location.href, { method: 'POST', body: formData });
                            const json2 = await res2.json().catch(() => ({}));
                            showToast(json2.message || '', !json2.success);
                            if (json2.success) await refreshMediaGrid();
                        } else if (choice === 'only') {
                            formData.append('confirmed', '0');
                            const res2 = await fetch(window.location.href, { method: 'POST', body: formData });
                            const json2 = await res2.json().catch(() => ({}));
                            showToast(json2.message || '', !json2.success);
                            if (json2.success) await refreshMediaGrid();
                        } else {
                            const newFileInput = form.querySelector('input[name="new_filename"]');
                            const oldFileInput = form.querySelector('input[name="old_filename"]');
                            if (newFileInput && oldFileInput) {
                                newFileInput.value = oldFileInput.value;
                            }
                        }
                    }
                } else {
                    showToast(json.message || '', !json.success);
                    if (json.success) await refreshMediaGrid();
                }
            } catch(err) {
                showToast('<?= t('err_save_failed') ?>', true);
            }
        }
    });

    async function copyToClipboard(text) {
        try {
            await navigator.clipboard.writeText(text);
            showToast('<?= t('msg_copied') ?>');
        } catch (err) {
            // Fallback for older browsers or non-secure contexts
            const textArea = document.createElement("textarea");
            textArea.value = text;
            document.body.appendChild(textArea);
            textArea.select();
            try {
                document.execCommand('copy');
                showToast('<?= t('msg_copied') ?>');
            } catch (err) {
                showToast('<?= t('msg_copy_failed') ?>', true);
            }
            document.body.removeChild(textArea);
        }
    }
    async function csvConvertAndCopy() {
        const fileInput = document.getElementById('csv-file-input');
        const btn = document.getElementById('csv-copy-btn');
        if (!fileInput.files[0]) { showToast('<?= t('csv_no_file') ?>', true); return; }
        const buffer = await fileInput.files[0].arrayBuffer();
        const bytes = new Uint8Array(buffer);
        let encoding = 'UTF-8';
        if (bytes[0] === 0xEF && bytes[1] === 0xBB && bytes[2] === 0xBF) {
            encoding = 'UTF-8'; // UTF-8 BOM
        } else {
            const probe = new TextDecoder('UTF-8', { fatal: false }).decode(buffer);
            if (probe.includes('\uFFFD')) encoding = 'Shift_JIS';
        }
        const reader = new FileReader();
        reader.onload = function(e) {
            const text = e.target.result.replace(/\r\n/g, '\n').replace(/\r/g, '\n');
            const rows = [];
            let cur = '', inQ = false;
            const fields = [];
            for (let i = 0; i <= text.length; i++) {
                const c = text[i];
                if (c === '"') {
                    if (inQ && text[i+1] === '"') { cur += '"'; i++; }
                    else inQ = !inQ;
                } else if ((c === ',' && !inQ)) {
                    fields.push(cur); cur = '';
                } else if ((c === '\n' && !inQ) || c === undefined) {
                    fields.push(cur); cur = '';
                    if (fields.some(f => f.trim())) rows.push([...fields]);
                    fields.length = 0;
                } else {
                    cur += c;
                }
            }
            if (rows.length < 2) return;
            const headers = rows[0].map(h => h.trim().replace(/[^a-zA-Z0-9]/g, '_').replace(/^_+|_+$/g, ''));
            let output = '';
            for (let i = 1; i < rows.length; i++) {
                const row = rows[i];
                output += `{{DATAROW:${i}}}\n`;
                headers.forEach((h, j) => {
                    if (h) output += `{{DATA:${h}}}${(row[j] || '').trim()}{{/DATA}}\n`;
                });
                output += `{{/DATAROW}}\n\n`;
            }
            copyToClipboard(output).then(() => {
                const orig = btn.innerHTML;
                btn.textContent = '<?= t('csv_copied') ?>';
                setTimeout(() => btn.innerHTML = orig, 2000);
            });
        };
        reader.readAsText(fileInput.files[0], encoding);
    }
    function copyAiPrompt() {
        const textarea = document.getElementById('ai-prompt-editor');
        copyToClipboard(textarea.value).then(() => {
            showToast('<?= t('msg_prompt_copied') ?>');
        });
    }
    async function changePageStatus(id, newStatus) {
        // Same path as every other save: still signed in? (shows the expired message if not) and the
        // current token, which the page keeps in its forms. Never a value baked in at page load.
        if (!(await MikanUI.ensureSession())) return;
        const tokenInput = document.querySelector('input[name="csrf_token"]');
        const formData = new FormData();
        formData.append('save_action', 'save_page_status');
        formData.append('id', id);
        formData.append('status', newStatus);
        formData.append('csrf_token', tokenInput ? tokenInput.value : '');
        formData.append('ajax_request', '1');
        try {
            const res = await fetch(window.location.href, { method: 'POST', body: formData });
            if (res.ok) {
                const json = await res.json().catch(()=>({}));
                showToast(json.message || '<?= t('msg_update_success') ?? '保存しました' ?>');
                
                await refreshPageList();
            } else {
                showToast('<?= t('err_save_failed') ?>', true);
            }
        } catch(err) {
            showToast('<?= t('err_network_error') ?>', true);
        }
    }
    let isNavigating = false;
    function updateScrollPos() {
        // ナビゲーション中はスクロール位置の更新をスキップ（アイコンの一瞬の色変化を防ぐ）
        if (isNavigating) return;
        const sections = [
            { id: 'pages', color: '#e0f2fe', navId: 'nav-pages' }, // page-list
            { id: 'site', color: '#ffffff', navId: 'nav-settings' }, // site settings start
            { id: 'ssg-accordion', color: '#ffffff', navId: 'nav-settings' },
            { id: 'settings', color: '#ffffff', navId: 'nav-settings' },
            { id: 'backup', color: '#ffffff', navId: 'nav-settings' },
            { id: 'design', color: '#fffbeb', navId: 'nav-design' }, // design
            { id: 'media', color: '#f0fdf4', navId: 'nav-media' }    // media
        ];

        let scrollY = window.scrollY + window.innerHeight / 3;
        let current = sections[0];

        for (const sec of sections) {
            const el = document.getElementById(sec.id);
            if (el) {
                const rect = el.getBoundingClientRect();
                const top = rect.top + window.scrollY - 100;
                if (scrollY >= top) {
                    current = sec;
                }
            }
        }

        if (current) {
            document.body.style.backgroundColor = current.color;
            document.querySelectorAll('.side-nav a:not(.nav-edit)').forEach(btn => {
                const shouldBeActive = btn.classList.contains(current.navId);
                if (shouldBeActive && !btn.classList.contains('active')) {
                    btn.classList.add('active');
                } else if (!shouldBeActive && btn.classList.contains('active')) {
                    btn.classList.remove('active');
                }
            });
        }
    }

    // Scroll to parent section first, then navigate after scroll completes
    function navigateAfterScroll(targetUrl) {
        if (isNavigating) return;
        isNavigating = true;

        // Extract hash from targetUrl to find scroll target
        const hashIndex = targetUrl.indexOf('#');
        const hash = hashIndex !== -1 ? targetUrl.substring(hashIndex) : null;
        const scrollTarget = hash ? document.querySelector(hash) : null;

        // ナビアイコンのtransitionを停止してスクロール中のピクつきを防ぐ
        document.querySelectorAll('.side-nav a').forEach(a => a.style.transition = 'none');

        // Apply closing animation to nav-edit button if it exists
        const navEdit = document.querySelector('.side-nav .nav-edit');
        const hasClosingAnim = navEdit && targetUrl.indexOf('edit=') === -1 && targetUrl.indexOf('new=1') === -1;
        if (hasClosingAnim) {
            navEdit.classList.add('closing');
        }

        function doNavigate() {
            window.isDirty = false;
            sessionStorage.setItem('mikan_bg', document.body.style.backgroundColor || '');
            window.location.href = targetUrl;
        }

        // Wait for closing animation to finish (500ms) before navigating
        const animDelay = hasClosingAnim ? 500 : 0;

        if (scrollTarget) {
            scrollTarget.scrollIntoView({ behavior: 'smooth' });
            // Wait for scroll to finish, then navigate
            let scrollTimer;
            const onScrollEnd = () => {
                clearTimeout(scrollTimer);
                scrollTimer = setTimeout(() => {
                    window.removeEventListener('scroll', onScrollEnd);
                    // Ensure animation has completed before navigating
                    const elapsed = performance.now() - navStartTime;
                    const remaining = Math.max(0, animDelay - elapsed);
                    setTimeout(doNavigate, remaining);
                }, 150); // 150ms after last scroll event = scroll finished
            };
            const navStartTime = performance.now();
            window.addEventListener('scroll', onScrollEnd);
            // Fallback: if we're already at the target (no scroll happens)
            scrollTimer = setTimeout(() => {
                window.removeEventListener('scroll', onScrollEnd);
                const elapsed = performance.now() - navStartTime;
                const remaining = Math.max(0, animDelay - elapsed);
                setTimeout(doNavigate, remaining);
            }, 600);
        } else {
            setTimeout(doNavigate, animDelay);
        }
    }

    // ==========================================
    // SPA Editor Open / Close
    // ==========================================
    function createNavEditButton(type) {
        // type: 'page' or 'design'
        const hash = type === 'page' ? '#page-editor' : '#design-editor';
        const closeUrl = type === 'page' ? 'admin.php#pages' : 'admin.php#design';
        const a = document.createElement('a');
        a.href = hash;
        a.className = 'nav-edit active';
        a.dataset.editorType = type;
        a.title = '<?= t('btn_edit') ?>';
        a.innerHTML = '<?= getIcon('edit') ?><span><?= t('btn_edit') ?></span>' +
            '<span class="close-badge" data-url="' + closeUrl + '" title="<?= t('btn_close') ?>">×</span>';
        return a;
    }

    function getNavEditAnchor(type) {
        // nav-edit を挿入すべき位置の直後の兄弟要素を返す
        if (type === 'page') return document.querySelector('.side-nav .nav-settings');
        return document.querySelector('.side-nav .nav-media');
    }

    function bindDirtyTrackers(container) {
        container.querySelectorAll('input, textarea, select').forEach(el => {
            el.addEventListener('input', () => { window.isDirty = true; });
            el.addEventListener('change', () => { window.isDirty = true; });
        });
    }

    let _spaEditorAbortController = null;

    function spaOpenEditor(type, editId, afterSave = false) {
        // type: 'page' or 'design'
        const view = type === 'page' ? 'pages' : 'design';
        const slotId = type === 'page' ? 'page-editor-slot' : 'design-editor-slot';
        const editorId = type === 'page' ? 'page-editor' : 'design-editor';
        const param = editId ? 'edit=' + encodeURIComponent(editId) : 'new=1';
        const url = 'admin.php?view=' + view + '&' + param + '&ajax_editor=1';

        // 前のfetchが進行中なら中断する（ダブルクリック対策）
        if (_spaEditorAbortController) {
            _spaEditorAbortController.abort();
        }
        _spaEditorAbortController = new AbortController();

        // 同じtypeのエディタが既に開いているときは、新しい内容が届くまでそのまま見せ、同じ場所で入れ替える
        // （空にしてから読み込むと、画面が一瞬縮んで位置が飛ぶ）
        const replacing = !!document.getElementById(editorId);

        return fetch(url, { signal: _spaEditorAbortController.signal })
            .then(r => r.text())
            .then(html => {
                const slot = document.getElementById(slotId);
                if (!slot) return;

                // エディタHTMLをDOMに挿入
                slot.innerHTML = html;
                
                // 動的にスクリプトを実行する
                slot.querySelectorAll('script').forEach(oldScript => {
                    const newScript = document.createElement('script');
                    Array.from(oldScript.attributes).forEach(attr => newScript.setAttribute(attr.name, attr.value));
                    newScript.appendChild(document.createTextNode(oldScript.innerHTML));
                    oldScript.parentNode.replaceChild(newScript, oldScript);
                });

                const editor = document.getElementById(editorId);
                if (!editor) return;

                // nav-editボタンを追加（入れ替えのときは古いものを外してから）
                const oldNav = document.querySelector(`.side-nav .nav-edit[data-editor-type="${type}"]`);
                if (oldNav) oldNav.remove();
                const navBtn = createNavEditButton(type);
                const anchor = getNavEditAnchor(type);
                if (anchor) anchor.parentNode.insertBefore(navBtn, anchor);

                // isDirtyトラッカーをバインド
                bindDirtyTrackers(editor);
                window.isDirty = false;

                // URLを更新（一覧の絞り込み cat・fmt・q などは保つ）
                const editorParams = listUrlParams(view);
                if (editId) editorParams.set('edit', editId); else editorParams.set('new', '1');
                const newUrl = 'admin.php?' + editorParams.toString() + '#' + editorId;
                if (!afterSave) history.pushState({ spaEditor: true, type, editId }, '', newUrl);

                // 開くときも、どのエディタも同じ動き: 先頭へスクロールしながら、新しく開くときだけ育つように現れる
                // (タイマーで始める: 裏のタブではアニメーションのフレームが止まるため)
                if (!afterSave) setTimeout(() => settleScroll(() => ({ el: document.getElementById(editorId), block: 'start' })), 0);
                if (!replacing) MikanUI.expand(editor);
            })
            .catch(err => {
                if (err.name === 'AbortError') return; // ダブルクリックによるキャンセルは無視
                showToast('<?= t('err_editor_load_failed') ?>', true);
                console.error(err);
            });
    }

    // The list's own parameters (cat, fmt, q, ...) without the editor's.
    function listUrlParams(view) {
        const params = new URLSearchParams(window.location.search);
        ['edit', 'new', 'rev', 'ajax_editor', 'ajax_pages', 'ajax_media', 'ajax_comps', 'ajax_request'].forEach(key => params.delete(key));
        params.set('view', view);
        return params;
    }

    function spaCloseEditor(type) {
        const editorId = type === 'page' ? 'page-editor' : 'design-editor';
        const slotId = type === 'page' ? 'page-editor-slot' : 'design-editor-slot';
        const sectionId = type === 'page' ? 'pages' : 'design';
        const editor = document.getElementById(editorId);
        const navEdit = document.querySelector(`.side-nav .nav-edit[data-editor-type="${type}"]`);
        // The row to come back to: the page (or component) that was being edited.
        const editedId = editor ? ((editor.querySelector('input[name="old_id"]') || {}).value || (editor.querySelector('input[name="id"]') || {}).value || '') : '';
        const editedRow = () => {
            if (!editedId) return null;
            const selector = type === 'page' ? '#pages-table-wrap tr[data-page-id]' : '#comps-table-wrap tr[data-component-id]';
            return [...document.querySelectorAll(selector)].find(row => (row.dataset.pageId ?? row.dataset.componentId) === editedId) || null;
        };

        isNavigating = true;
        document.querySelectorAll('.side-nav a').forEach(a => a.style.transition = 'none');

        // nav-editの閉じるアニメーション
        if (navEdit) navEdit.classList.add('closing');

        // 閉じ先セクションの色とナビ状態を、先に明示的にセット
        const sectionColors = { pages: '#e0f2fe', design: '#fffbeb', media: '#f0fdf4' };
        const sectionNavs = { pages: 'nav-pages', design: 'nav-design', media: 'nav-media' };
        document.body.style.backgroundColor = sectionColors[sectionId] || '#ffffff';
        const targetNav = sectionNavs[sectionId];
        if (targetNav) {
            document.querySelectorAll('.side-nav a:not(.nav-edit)').forEach(btn => {
                btn.classList.toggle('active', btn.classList.contains(targetNav));
            });
        }
        // URLは先に戻す: 一覧の更新は今のURL（cat・fmt・q）で絞り込むので、閉じても絞り込みとボタンの表示が一致する
        history.pushState({ spaEditor: false }, '', 'admin.php?' + listUrlParams(type === 'page' ? 'pages' : 'design').toString() + '#' + sectionId);
        window.isDirty = false;

        // どのエディタも同じ動き: 一覧を最新にして → 編集していた行へ戻りながら、エディタを畳む
        (async () => {
            try {
                const before = editor ? editor.getBoundingClientRect().top : 0;
                navigationScrollPending++;
                try { await (type === 'page' ? refreshPageList() : refreshCompList()); }
                catch (err) { /* the list keeps what it had */ }
                finally { navigationScrollPending--; }
                // 一覧の高さが変わっても、見えているエディタは動かさない
                if (editor) {
                    const shift = editor.getBoundingClientRect().top - before;
                    if (shift) window.scrollBy({ top: shift, behavior: 'instant' });
                }
                // One motion, in the order a person reads the page: (1) the editor fades out where it
                // is (its height stays, so nothing moves), (2) the view glides up to the top of the
                // list (the page keeps its length meanwhile, so the position cannot jump), (3) only
                // then is the editor's space removed, out of sight. Reduced motion: close at once.
                const sectionTop = () => document.getElementById(sectionId);
                const topY = () => { const t = sectionTop(); return t ? t.getBoundingClientRect().top + window.scrollY : 0; };
                if (editor) await MikanUI.fadeOut(editor, 200);
                await MikanUI.scrollToY(topY());
                const slot0 = document.getElementById(slotId);
                if (slot0) slot0.innerHTML = '';
                { const t = sectionTop(); if (t && Math.abs(t.getBoundingClientRect().top) > 4) window.scrollTo({ top: Math.max(0, Math.round(topY())), behavior: 'instant' }); }
            } finally {
                const slot = document.getElementById(slotId);
                if (slot) slot.innerHTML = '';
                if (navEdit) navEdit.remove();
                setTimeout(() => {
                    isNavigating = false;
                    document.querySelectorAll('.side-nav a').forEach(a => a.style.transition = '');
                    updateScrollPos();
                }, 200);
            }
        })();
    }

    function getEditorTypeFromUrl(url) {
        if (url.indexOf('view=pages') !== -1 || url.indexOf('#page-editor') !== -1 || url.indexOf('#pages') !== -1) return 'page';
        if (url.indexOf('view=design') !== -1 || url.indexOf('#design-editor') !== -1 || url.indexOf('#design') !== -1) return 'design';
        return null;
    }

    function spaHandlePendingNavigation() {
        const url = window.pendingTargetUrl;
        if (!url) return;

        // 閉じるボタンからの場合 → SPA close
        if (window.pendingCloseBtn) {
            const type = (url.indexOf('#pages') !== -1) ? 'page' : 'design';
            spaCloseEditor(type);
            return;
        }

        // 編集リンクからの場合 → SPA open
        if (url.indexOf('edit=') !== -1 || url.indexOf('new=1') !== -1) {
            const type = url.indexOf('#page-editor') !== -1 ? 'page' : 'design';
            const urlObj = new URL(url, window.location.origin);
            const editId = urlObj.searchParams.get('edit') || null;
            spaOpenEditor(type, editId);
            return;
        }

        // それ以外 → 通常のナビゲーション
        window.location.href = url;
    }

    // popstate: ブラウザの戻る/進む対応
    window.addEventListener('popstate', function(e) {
        const state = e.state;
        if (state && state.spaEditor === false) {
            // 閉じた状態に戻る
            const pageEditor = document.getElementById('page-editor');
            const designEditor = document.getElementById('design-editor');
            if (pageEditor) { document.getElementById('page-editor-slot').innerHTML = ''; }
            if (designEditor) { document.getElementById('design-editor-slot').innerHTML = ''; }
            const navEdit = document.querySelector('.side-nav .nav-edit');
            if (navEdit) navEdit.remove();
            window.isDirty = false;
            updateScrollPos();
        } else if (state && state.spaEditor === true) {
            // 開いた状態に戻る → フェッチして再表示
            spaOpenEditor(state.type, state.editId);
        }
    });

    window.onload = function() {
        // 早期スクリプトで注入した transition 抑制を解除する前に正しい状態を設定
        updateScrollPos();
        // scroll/resizeリスナーはonload内で登録（ハッシュスクロール中の誤発火を防ぐ）
        window.addEventListener('scroll', updateScrollPos, {passive: true});
        window.addEventListener('resize', updateScrollPos, {passive: true});
        requestAnimationFrame(() => requestAnimationFrame(() => {
            // 正しいbg・nav状態が設定された後にtransition抑制を解除
            var fix = document.getElementById('init-notransition');
            if (fix) fix.remove();
        }));
        
        // Unsaved changes tracker
        // Scoped to the page/design editor containers only (if server-rendered open on initial load).
        // Elements outside an open editor (e.g. inline status dropdowns in the list) must not
        // mark the app as dirty, or the unsaved-changes modal pops up with no editor open.
        window.isDirty = false;
        const initialPageEditor = document.getElementById('page-editor');
        const initialDesignEditor = document.getElementById('design-editor');
        if (initialPageEditor) bindDirtyTrackers(initialPageEditor);
        if (initialDesignEditor) bindDirtyTrackers(initialDesignEditor);
        
        window.addEventListener('beforeunload', function (e) {
            if (window.isDirty) {
                e.preventDefault();
                e.returnValue = '';
            }
        });

        // ページ内リンクの滑らかなスクロール（CSS全体への指定を外すための代替処理）
        document.querySelectorAll('.side-nav a[href^="#"]').forEach(link => {
            link.addEventListener('click', function(e) {
                if (e.target.closest('.close-badge')) return; // close-badge は body ハンドラーに任せる
                const target = document.querySelector(this.hash);
                if (target) {
                    e.preventDefault();
                    target.scrollIntoView({ behavior: 'smooth' });
                    history.pushState(null, null, this.hash);
                }
            });
        });

        // Global unsaved changes interceptor (Replaces default confirm & covers internal navigations)
        document.body.addEventListener('click', function(e) {
            // --- SPA: 編集リンクのインターセプト ---
            const editLink = e.target.closest('a[href*="edit="][href*="#page-editor"], a[href*="new=1"][href*="#page-editor"], a[href*="edit="][href*="#design-editor"], a[href*="new=1"][href*="#design-editor"]');
            if (editLink && !e.target.closest('.close-badge')) {
                e.preventDefault();
                e.stopPropagation();

                if (window.isDirty) {
                    window.pendingTargetUrl = editLink.href;
                    window.pendingCloseBtn = false;
                    const modal = document.getElementById('unsaved-modal');
                    if (modal) modal.style.display = 'flex';
                    return;
                }

                const href = editLink.getAttribute('href');
                const type = href.indexOf('#page-editor') !== -1 ? 'page' : 'design';
                const urlParams = new URLSearchParams(href.split('?')[1]?.split('#')[0] || '');
                const editId = urlParams.get('edit') || null;
                spaOpenEditor(type, editId);
                return;
            }

            // --- 閉じるボタン（SPA処理） ---
            const closeBtn = e.target.closest('.editor-focus-bg a.btn-gray[href^="admin.php#"]') || e.target.closest('.side-nav .close-badge');

            if (closeBtn) {
                e.preventDefault();
                e.stopPropagation();

                const targetUrl = closeBtn.dataset.url || closeBtn.href || closeBtn.closest('a').href;

                if (window.isDirty) {
                    window.pendingTargetUrl = targetUrl;
                    window.pendingCloseBtn = true;
                    const modal = document.getElementById('unsaved-modal');
                    if (modal) modal.style.display = 'flex';
                } else {
                    // SPA close
                    const type = (targetUrl.indexOf('#pages') !== -1) ? 'page' : 'design';
                    spaCloseEditor(type);
                }
            } else if (window.isDirty) {
                // Internal app navigation that leaves the editor
                const link = e.target.closest('a');
                if (link && link.href && link.href.startsWith(window.location.origin) && link.href !== window.location.href && !link.href.includes('javascript:') && !link.hasAttribute('download')) {
                    // Let native scroll happen for safe sidebar jumps
                    const isSideNav = link.closest('.side-nav') && link.getAttribute('href') && link.getAttribute('href').startsWith('#');
                    
                    if (!isSideNav && link.target !== '_blank') {
                        // This navigation discards the current view (like opening another page). Show custom modal!
                        e.preventDefault();
                        e.stopPropagation();
                        window.pendingTargetUrl = link.href;
                        // It's not the close button, we just want to navigate to the new page after save
                        window.pendingCloseBtn = false; 
                        const modal = document.getElementById('unsaved-modal');
                        if (modal) modal.style.display = 'flex';
                    }
                }
            }
        }, true);
        
        // Modal Handlers
        const unsavedModal = document.getElementById('unsaved-modal');
        if (unsavedModal) {
            document.getElementById('btn-modal-cancel').onclick = () => unsavedModal.style.display = 'none';
            document.getElementById('btn-modal-discard').onclick = () => {
                unsavedModal.style.display = 'none';
                window.isDirty = false;
                spaHandlePendingNavigation();
            };
            document.getElementById('btn-modal-save').onclick = async () => {
                const saveBtn = document.querySelector('.editor-focus-bg form button[name="save_action"], .editor-focus-bg form button[type="submit"]');
                if (saveBtn) {
                    const form = saveBtn.closest('form');
                    const originalBtnText = saveBtn.innerHTML;
                    const originalModalText = document.getElementById('btn-modal-save').innerHTML;
                    
                    const savingHtml = '<span class="material-symbols-outlined icon" style="animation: spin 1s linear infinite;">sync</span> ' + <?= json_encode(t('msg_saving')) ?>;
                    saveBtn.innerHTML = savingHtml;
                    saveBtn.disabled = true;
                    document.getElementById('btn-modal-save').innerHTML = savingHtml;
                    document.getElementById('btn-modal-save').disabled = true;
                    
                    try {
                        const result = form.id === 'page-form'
                            ? await MikanUI.postPage(form, saveBtn, () => { unsavedModal.style.display = 'none'; })
                            : await MikanUI.post(form, saveBtn);
                        if (result.cancelled) return;
                        if (result.ok) {
                            window.isDirty = false;
                            unsavedModal.style.display = 'none';
                            spaHandlePendingNavigation();
                        } else {
                            showToast(result.json.message || '<?= t('err_save_failed') ?>', true);
                        }
                    } catch(e) {
                        showToast('<?= t('err_network_error_detail') ?>', true);
                        unsavedModal.style.display = 'none';
                    } finally {
                        saveBtn.innerHTML = originalBtnText;
                        saveBtn.disabled = false;
                        document.getElementById('btn-modal-save').innerHTML = originalModalText;
                        document.getElementById('btn-modal-save').disabled = false;
                    }
                } else {
                    document.getElementById('btn-modal-discard').click();
                }
            };
        }
        
        // Modeless AJAX Savelogic
        document.addEventListener('submit', async function(e) {
            const form = e.target;
            const submitter = e.submitter;
            const actionInput = (submitter && submitter.name === 'save_action') ? submitter : form.querySelector('input[name="save_action"]');
            const action = actionInput ? actionInput.value : '';
            
            const ajaxActions = ['save_page', 'save_comp', 'save_settings', 'save_memo', 'ssg_save_settings'];
            
            if (ajaxActions.includes(action)) {
                e.preventDefault();
                const originalText = submitter.innerHTML;
                submitter.innerHTML = '<span class="material-symbols-outlined icon" style="animation: spin 1s linear infinite;">sync</span> ' + <?= json_encode(t('msg_saving')) ?>;
                submitter.disabled = true;
                
                try {
                    const formData = new FormData(form);
                    if (submitter && submitter.name) formData.append(submitter.name, submitter.value);
                    if (!formData.has('save_action') && actionInput) formData.append('save_action', actionInput.value);
                    formData.append('ajax_request', '1');
                    
                    const result = action === 'save_page'
                        ? await MikanUI.postPage(form, submitter)
                        : await fetch(window.location.href, { method: 'POST', body: formData }).then(async res => {
                            return { ok: res.ok, json: await res.json().catch(() => ({})) };
                        });
                    if (result.cancelled) return;
                    const { ok, json } = result;
                    if (ok) {
                        if (json.success === false) { showToast(json.message || <?= json_encode(t('err_save_failed')) ?>, true); return; }
                        window.isDirty = false;
                        showToast(json.message || '<?= t('msg_update_success') ?? '保存しました' ?>');
                        // Language change requires full reload to apply server-side translations
                        if (action === 'save_settings' && formData.has('system_lang')) {
                            setTimeout(reloadPreservingPosition, 600);
                            return;
                        }

                        const idInput = form.elements.namedItem('id');
                        const oldIdInput = form.elements.namedItem('old_id');
                        if (action === 'save_page' && typeof json.editId === 'string') {
                            const previousId = oldIdInput.value;
                            idInput.value = oldIdInput.value = json.editId;
                            if (json.editId !== previousId) {
                                const params = listUrlParams('pages');
                                params.set('edit', json.editId);
                                history.replaceState({ spaEditor: true, type: 'page', editId: json.editId }, '', 'admin.php?' + params + '#page-editor');
                                refreshPageList();
                                await spaOpenEditor('page', json.editId, true);
                                return;
                            }
                        } else if (oldIdInput && idInput && !oldIdInput.value) {
                            oldIdInput.value = idInput.value;
                        }

                        if (action === 'save_page') {
                            refreshPageList();
                            const dateField = form.elements.namedItem('updated_at');
                            if (dateField && json.updated_at) dateField.value = json.updated_at;
                        } else if (action === 'save_comp') {
                            refreshCompList();
                        }
                    } else {
                        // 401 (signed out) and 403 (stale token) come back as JSON with their own message.
                        showToast(json.message || '<?= t('err_save_failed') ?>', true);
                    }
                } catch(err) {
                    showToast('<?= t('err_network_error') ?>', true);
                } finally {
                    submitter.innerHTML = originalText;
                    submitter.disabled = false;
                }
            }
        });
    };
    
<?php if (($message ?? '') !== ''): ?>
    // Notices from a non-ajax POST (page saved, component deleted, build finished)
    // travel through the session. Without this they were read and dropped unseen.
    (() => {
        const carried = <?= json_encode($message, JSON_UNESCAPED_UNICODE) ?>;
        const show = () => showToast(carried);
        if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', show);
        else show();
    })();
<?php endif; ?>



    // Global submit event listener to intercept native delete operations
    document.addEventListener('submit', async function(e) {
        const form = e.target;
        
        // Skip AJAX forms (like media forms) that are handled elsewhere
        const actionInput = form.querySelector('input[name="save_action"]');
        const action = actionInput ? actionInput.value : '';
        if (isMediaFormAction(action)) {
            return;
        }

        if (form.dataset.confirmed === '1') {
            return;
        }
        
        const submitter = e.submitter;
        const isDeleteAction = 
            (submitter && submitter.name === 'save_action' && (submitter.value === 'delete_page' || submitter.value === 'delete_comp')) ||
            (action === 'delete_user');
            
        if (isDeleteAction) {
            e.preventDefault();
            e.stopPropagation();
            
            let msg = '<?= t('hint_confirm_delete') ?>';
            if (action === 'delete_user') {
                msg = <?= json_encode(t('confirm_delete_user', '%s'), JSON_UNESCAPED_UNICODE) ?>.replace('%s', form.dataset.displayName || '');
            }
            
            const confirmed = await window.showConfirmDialog(msg, '<?= t('btn_delete') ?>', '<?= t('btn_delete_confirm') ?>', 'btn-red');
            if (!confirmed) return;
            // Deleting runs in place: no page reload, the message goes to the toast.
            try {
                const { ok, json } = await MikanUI.post(form, submitter);
                showToast(json.message || '<?= t('msg_update_success') ?>', !ok);
                if (!ok) return;
                window.isDirty = false;
                if (action === 'delete_user') await MikanUI.refresh('#users-mgmt');
                else spaCloseEditor(submitter.value === 'delete_page' ? 'page' : 'design');
            } catch (err) {
                showToast('<?= t('err_network_error') ?>', true);
            }
        }
    });
    
    if (!document.getElementById('spin-keyframes')) {
        const style = document.createElement('style');
        style.id = 'spin-keyframes';
        style.textContent = `@keyframes spin { 100% { transform: rotate(360deg); } }`;
        document.head.appendChild(style);
    }

    // Category Cloud control handlers
    document.addEventListener('click', async function(e) {
        const addBtn = e.target.closest('.btn-add-cat');
        if (addBtn) {
            e.preventDefault();
            addBtn.style.display = 'none';
            const input = document.getElementById('new-category-input');
            if (input) {
                input.style.display = 'inline-block';
                input.focus();
            }
            return;
        }

        const toggleDelBtn = e.target.closest('.btn-toggle-del-cat');
        if (toggleDelBtn) {
            e.preventDefault();
            const wrap = document.querySelector('.category-cloud-wrap');
            if (wrap) {
                const isActive = wrap.classList.toggle('delete-mode');
                if (isActive) {
                    toggleDelBtn.innerHTML = '<?= getIcon("check") ?> <?= t('btn_done') ?>';
                    toggleDelBtn.style.color = '#15803d';
                    toggleDelBtn.style.borderColor = '#bbf7d0';
                } else {
                    toggleDelBtn.innerHTML = '<?= getIcon("delete") ?> <?= t('btn_delete') ?>';
                    toggleDelBtn.style.color = '';
                    toggleDelBtn.style.borderColor = '';
                }
            }
            return;
        }

        // In delete mode the whole category deletes it, not only its small × mark.
        const deleteBadge = e.target.closest('.category-delete-badge')
            || e.target.closest('.category-cloud-wrap.delete-mode .category-cloud-tag-wrap')?.querySelector('.category-delete-badge');
        if (deleteBadge) {
            e.preventDefault();
            const val = deleteBadge.getAttribute('data-category');
            if (!val) return;

            const sendDeleteRequest = async (confirmed = false) => {
                const formData = new FormData();
                formData.append('save_action', 'delete_category');
                formData.append('category', val);
                formData.append('ajax_request', '1');
                if (confirmed) {
                    formData.append('confirmed', '1');
                }
                const csrfInput = document.querySelector('input[name="csrf_token"]');
                if (csrfInput) formData.append('csrf_token', csrfInput.value);

                try {
                    const res = await fetch(window.location.href, { method: 'POST', body: formData });
                    const json = await res.json().catch(() => ({}));

                    if (json.success) {
                        const wrap = deleteBadge.closest('.category-cloud-tag-wrap');
                        if (wrap) wrap.remove();

                        const url = new URL(window.location.href);
                        if (url.searchParams.get('cat') === val) {
                            url.searchParams.delete('cat');
                            url.searchParams.delete('p_pages');
                            url.searchParams.delete('p_media');
                            url.searchParams.delete('media_all');
                            history.pushState(null, '', url.pathname + url.search + url.hash);

                            document.querySelectorAll('.category-cloud-tag').forEach(el => el.classList.remove('active'));
                            const allTag = document.querySelector('a.category-cloud-tag[href="?cat="]');
                            if (allTag) allTag.classList.add('active');
                        }

                        await Promise.all([refreshPageList(), refreshMediaGrid()]);
                        showToast(json.message);
                    } else if (json.require_confirm) {
                        const dialog = document.getElementById('cat-delete-confirm-dialog');
                        const msgEl = document.getElementById('cat-delete-dialog-message');
                        const btnCancel = document.getElementById('btn-cat-delete-cancel');
                        const btnOk = document.getElementById('btn-cat-delete-ok');
                        
                        if (dialog && msgEl && btnCancel && btnOk) {
                            msgEl.textContent = json.message;
                            dialog.showModal();
                            
                            const confirmed = await new Promise((resolve) => {
                                const onCancel = () => { dialog.close(); resolve(false); };
                                const onOk = () => { dialog.close(); resolve(true); };
                                
                                btnCancel.addEventListener('click', onCancel, { once: true });
                                btnOk.addEventListener('click', onOk, { once: true });
                                
                                dialog.addEventListener('close', () => {
                                    btnCancel.removeEventListener('click', onCancel);
                                    btnOk.removeEventListener('click', onOk);
                                    resolve(false);
                                }, { once: true });
                            });
                            
                            if (confirmed) {
                                await sendDeleteRequest(true);
                            }
                        }
                    } else {
                        showToast(json.message, true);
                    }
                } catch (err) {
                    showToast('<?= t('err_category_delete_failed') ?>', true);
                }
            };

            await sendDeleteRequest(false);
        }
    });

    const newCatInput = document.getElementById('new-category-input');
    if (newCatInput) {
        newCatInput.addEventListener('keydown', async function(e) {
            if (e.key === 'Enter') {
                e.preventDefault();
                const val = newCatInput.value.trim();
                if (val) {
                    const formData = new FormData();
                    formData.append('save_action', 'add_category');
                    formData.append('category', val);
                    formData.append('ajax_request', '1');
                    const csrfInput = document.querySelector('input[name="csrf_token"]');
                    if (csrfInput) formData.append('csrf_token', csrfInput.value);

                    try {
                        const res = await fetch(window.location.href, { method: 'POST', body: formData });
                        const json = await res.json().catch(() => ({}));
                        
                        if (json.success) {
                            let existingTag = null;
                            document.querySelectorAll('.category-cloud-tag').forEach(tag => {
                                if (tag.textContent.trim() === val) existingTag = tag;
                            });

                            if (!existingTag) {
                                const wrap = document.createElement('span');
                                wrap.className = 'category-cloud-tag-wrap';

                                const newTag = document.createElement('a');
                                newTag.href = `?cat=${encodeURIComponent(val)}`;
                                newTag.className = 'category-cloud-tag';
                                newTag.textContent = val;

                                const badge = document.createElement('span');
                                badge.className = 'category-delete-badge';
                                badge.setAttribute('data-category', val);
                                badge.title = '<?= t('category_delete_confirm_title') ?>';
                                badge.innerHTML = '&times;';

                                wrap.appendChild(newTag);
                                wrap.appendChild(badge);

                                const controlGroup = document.querySelector('.category-control-group');
                                if (controlGroup) {
                                    controlGroup.parentNode.insertBefore(wrap, controlGroup);
                                } else {
                                    newCatInput.parentNode.insertBefore(wrap, newCatInput);
                                }
                            }
                            showToast(json.message);
                        } else {
                            showToast(json.message, true);
                        }
                    } catch(err) {
                        showToast('<?= t('err_category_add_failed') ?>', true);
                    } finally {
                        newCatInput.value = '';
                        newCatInput.style.display = 'none';
                        const btn = document.querySelector('.btn-add-cat');
                        if (btn) btn.style.display = 'inline-flex';
                    }
                }
            }
        });
    }

    // Category Cloud click handler
    document.addEventListener('click', async function(e) {
        const tag = e.target.closest('.category-cloud-tag');
        if (!tag) return;
        if (tag.closest('.category-cloud-wrap.delete-mode') && tag.closest('.category-cloud-tag-wrap')) { e.preventDefault(); return; }
        if (tag.classList.contains('btn-add-cat') || tag.classList.contains('btn-toggle-del-cat')) return;

        e.preventDefault();
        const url = new URL(tag.href, window.location.href);
        document.querySelectorAll('.category-cloud-tag').forEach(el => el.classList.remove('active'));
        tag.classList.add('active');

        url.searchParams.delete('p_pages');
        url.searchParams.delete('p_media');
        url.searchParams.delete('media_all');
        history.pushState(null, '', url.pathname + url.search + url.hash);
        await Promise.all([refreshPageList(), refreshMediaGrid()]);
    });

    // Media filter toggle click handler
    document.addEventListener('click', async function(e) {
        const btn = e.target.closest('.media-filter-toggle-btn');
        if (!btn) return;

        e.preventDefault();
        const url = new URL(btn.href, window.location.href);
        history.pushState(null, '', url.pathname + url.search + url.hash);
        await refreshMediaGrid();
    });

    // Modeless AJAX Pagination click handler
    document.addEventListener('click', async function(e) {
        const link = e.target.closest('.pagination-link');
        if (!link) return;

        e.preventDefault();
        const url = new URL(link.href, window.location.href);
        const pPages = url.searchParams.get('p_pages');
        const pMedia = url.searchParams.get('p_media');

        history.pushState(null, '', url.pathname + url.search + url.hash);

        // The refreshed list must not pull the page back to the old position: the section
        // top is where the page ends up (measured scroll, checked after it settles).
        navigationScrollPending++;
        try {
            if (pPages) {
                await refreshPageList();
            } else if (pMedia) {
                await refreshMediaGrid();
            }
        } finally { navigationScrollPending--; }

        if (url.hash && document.querySelector(url.hash)) {
            await settleScroll(() => ({ el: document.querySelector(url.hash), block: 'start' }));
        }
    });
    </script>
</div>

<footer>
    &copy; 2026 🍊mikanBox flat v<?= $installedVersion ?> by <a href="http://yoshihiko.com" target="_blank">yoshihiko.com</a>
</footer>

<style>
.unsaved-modal-overlay {
    position: fixed; top: 0; left: 0; right: 0; bottom: 0;
    background: rgba(0,0,0,0.5); z-index: 10000;
    display: flex; align-items: center; justify-content: center;
    animation: fadeIn 0.2s ease forwards;
}
.unsaved-modal-content {
    background: #fff; padding: 30px; border-radius: 12px;
    box-shadow: 0 10px 30px rgba(0,0,0,0.2); max-width: 500px; text-align: center;
    font-family: system-ui, sans-serif;
}
.unsaved-modal-actions {
    display: flex; gap: 10px; justify-content: center; margin-top: 20px;
}
.unsaved-modal-actions .btn {
    white-space: nowrap;
}
.unsaved-modal-content h3 { margin-top: 0; font-size: 1.2rem; color: #333; }
.unsaved-modal-content p { color: #666; font-size: 0.95rem; margin-bottom: 20px; line-height: 1.5; }
@keyframes fadeIn { 0% { opacity: 0; } 100% { opacity: 1; } }
</style>

<!-- Native Dialog for category delete confirmation -->
<dialog id="cat-delete-confirm-dialog" class="custom-dialog">
    <h3 style="margin-top:0; margin-bottom:12px; font-size:1.05rem; display:flex; align-items:center; gap:8px; color:var(--text);">
        <span class="material-symbols-outlined" style="color: #ef4444;">warning</span> <?= t('category_delete_confirm_title') ?>
    </h3>
    <p id="cat-delete-dialog-message" style="font-size:0.9rem; line-height:1.5; margin-bottom:20px; color:#475569;"></p>
    <div class="dialog-buttons" style="display:flex; justify-content:flex-end; gap:8px; flex-wrap:wrap;">
        <button id="btn-cat-delete-cancel" class="btn btn-small" style="background:#f1f5f9; color:#1e293b; border: 1px solid #cbd5e1;"><?= t('btn_cancel') ?></button>
        <button id="btn-cat-delete-ok" class="btn btn-small btn-red"><?= t('btn_delete_confirm') ?></button>
    </div>
</dialog>

<!-- Native Dialog for media rename confirmation -->
<dialog id="rename-confirm-dialog" class="custom-dialog">
    <h3 style="margin-top:0; margin-bottom:12px; font-size:1.05rem; display:flex; align-items:center; gap:8px; color:var(--text);">
        <span class="material-symbols-outlined" style="color: #f59e0b;">warning</span> <?= t('media_rename_confirm_title') ?>
    </h3>
    <p id="rename-dialog-message" style="font-size:0.9rem; line-height:1.5; margin-bottom:20px; color:#475569;"></p>
    <div class="dialog-buttons" style="display:flex; justify-content:flex-end; gap:8px; flex-wrap:wrap;">
        <button id="btn-rename-cancel" class="btn btn-small" style="background:#f1f5f9; color:#1e293b; border: 1px solid #cbd5e1;"><?= t('btn_rename_cancel') ?></button>
        <button id="btn-rename-only" class="btn btn-small" style="background:#f1f5f9; color:#1e293b; border: 1px solid #cbd5e1;"><?= t('btn_rename_only') ?></button>
        <button id="btn-rename-update" class="btn btn-small btn-blue"><?= t('btn_rename_update') ?></button>
    </div>
</dialog>



<div id="unsaved-modal" class="unsaved-modal-overlay" style="display: none;">
    <div class="unsaved-modal-content">
        <h3><?= t('modal_unsaved_title') ?></h3>
        <p><?= t('modal_unsaved_text') ?></p>
        <div class="unsaved-modal-actions">
            <button id="btn-modal-save" class="btn btn-blue"><?= getIcon('save') ?> <?= t('btn_save_and_close') ?></button>
            <button id="btn-modal-discard" class="btn btn-red"><?= getIcon('delete') ?> <?= t('btn_discard_and_close') ?></button>
            <button id="btn-modal-cancel" class="btn btn-gray"><?= t('btn_cancel') ?></button>
        </div>
    </div>
</div>

<?= mikanBoxInlineAdminScript('preview-editor.js') ?>
</body>
</html>
