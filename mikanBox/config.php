<?php
if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) { http_response_code(403); exit; } // direct request guard
// ==========================================
// mikanBox Basic Settings
// ==========================================
define('MIKANBOX_VERSION', '2.33.0');
if (!defined('CORE_DIR')) define('CORE_DIR', __DIR__);

// Site-specific options survive self-updates because local-config.php is not
// part of the update package. Example:
// define('MIKANBOX_DATA_DIR_NAME', 'mikanData');
// define('MIKANBOX_MEDIA_DIR', '/srv/example/media');
// define('MIKANBOX_MEDIA_URL', 'https://www.example.com/media/');
if (!defined('MIKANBOX_CONFIG_LOADING')) define('MIKANBOX_CONFIG_LOADING', true);
$localConfigFile = __DIR__ . '/local-config.php';
if (is_file($localConfigFile)) require_once $localConfigFile;
if (!defined('MIKANBOX_DATA_DIR_NAME')) define('MIKANBOX_DATA_DIR_NAME', 'mikanData');

require_once __DIR__ . '/lib/storage.php';
require_once __DIR__ . '/lib/media-location.php';
define(
    'MIKANBOX_DATA_DIR_BASENAME',
    mikanBoxNormalizeDataDirectoryName(
        MIKANBOX_DATA_DIR_NAME,
        [basename(__DIR__), 'media', 'api']
    )
);

// Data and the default media folder are siblings of the core directory.
// Existing core/data sites are migrated atomically, or kept in place on failure.
define(
    'DATA_DIR',
    mikanBoxResolveDataDirectory(dirname(__DIR__), __DIR__, MIKANBOX_DATA_DIR_BASENAME)
);
define('POSTS_DIR', DATA_DIR . '/posts');
define('COMPONENTS_DIR', DATA_DIR . '/components');
define('SETTINGS_FILE', DATA_DIR . '/settings.json');

// --- Security: Prevent uploaded files (e.g. disguised .php) from being executed ---
function secureMediaDirectory($dirPath) {
    if (!is_dir($dirPath)) {
        @mkdir($dirPath, 0777, true);
    }
    $htaccessPath = $dirPath . '/.htaccess';
    if (!file_exists($htaccessPath)) {
        $content = "<FilesMatch \"\\.ph(p[3457]?|t|tml)\$\">\n"
                 . "    <IfModule mod_authz_core.c>\n"
                 . "        Require all denied\n"
                 . "    </IfModule>\n"
                 . "    <IfModule !mod_authz_core.c>\n"
                 . "        Order deny,allow\n"
                 . "        Deny from all\n"
                 . "    </IfModule>\n"
                 . "</FilesMatch>\n";
        @file_put_contents($htaccessPath, $content);
    }
    $existing = @file_get_contents($htaccessPath);
    if ($existing !== false && !str_contains($existing, '# mikanBox code assets')) {
        $rules = <<<'HTACCESS'

# mikanBox code assets
<IfModule mod_mime.c>
    AddType text/javascript .js
    AddType text/css .css
    RemoveHandler .js .css
</IfModule>
<FilesMatch "(?i)\.(js|css)$">
    SetHandler none
    <IfModule mod_headers.c>
        Header set X-Content-Type-Options "nosniff"
    </IfModule>
</FilesMatch>
HTACCESS;
        @file_put_contents($htaccessPath, $existing . $rules . "\n");
    }
    // Uploaded JS/CSS opened directly in a browser: declare UTF-8 (2.18.2, appended once).
    $existing = @file_get_contents($htaccessPath);
    if ($existing !== false && !str_contains($existing, '# mikanBox code charset')) {
        @file_put_contents($htaccessPath, rtrim($existing, "\n") . "\n\n# mikanBox code charset\n<IfModule mod_mime.c>\n    AddCharset utf-8 .js .css\n</IfModule>\n");
    }
    // SVG images opened directly run no scripts (2.21.2, appended once; lines added by hand stay).
    $existing = @file_get_contents($htaccessPath);
    if ($existing !== false && !str_contains($existing, '# mikanBox svg sandbox')) {
        @file_put_contents($htaccessPath, rtrim($existing, "\n") . "\n\n# mikanBox svg sandbox\n<FilesMatch \"(?i)\\.svgz?$\">\n    <IfModule mod_headers.c>\n        Header set Content-Security-Policy \"sandbox\"\n        Header set X-Content-Type-Options \"nosniff\"\n    </IfModule>\n</FilesMatch>\n");
    }
}
// -----------------------------------------------------------------
// Timezone settings
date_default_timezone_set('Asia/Tokyo');

require_once __DIR__ . '/lib/session.php';
mikanBoxStartSession();

// Centralized loading of site settings (shared across all files)
$GLOBALS['mikanbox_settings'] = mikanBoxMediaLocationSettings(
    fn() => is_file(SETTINGS_FILE) ? (json_decode(file_get_contents(SETTINGS_FILE), true) ?: []) : []
);
define('MEDIA_DIR', mikanBoxActiveMediaDirectory($GLOBALS['mikanbox_settings']));
define('MEDIA_BASE_URL', mikanBoxActiveMediaUrl($GLOBALS['mikanbox_settings']));
secureMediaDirectory(MEDIA_DIR);
define('SITE_NAME', $GLOBALS['mikanbox_settings']['site_name'] ?? 'mikanBox');

// Reset/new installations must never inherit authenticated access.
$currentPasswordHash = (string)($GLOBALS['mikanbox_settings']['password_hash'] ?? '');
$GLOBALS['mikanbox_initial_password_hash'] = $currentPasswordHash;
require_once __DIR__ . '/lib/device-auth.php';
// A move to device sign-in that has run out of time: the password no longer works (admin.php saves).
if ($currentPasswordHash !== '' && mikanBoxDeviceApplyDeadline($GLOBALS['mikanbox_settings'])) $currentPasswordHash = '';
$deviceMoving = mikanBoxDeviceMigrationUntil($currentPasswordHash) > 0;
if ($currentPasswordHash === '') {
    // No password: either the site signs in with registered devices (the cookie decides), or
    // nothing is set up yet.
    if (mikanBoxDeviceMode()) mikanBoxDeviceLogin();
    else mikanBoxClearAuthentication();
} elseif ($deviceMoving && mikanBoxCurrentDevice()) {
    // During the move a registered browser is signed in by its cookie, as the password would.
    mikanBoxEnsureSession();
    $_SESSION['admin_logged_in'] = true;
    $_SESSION['mikanbox_password_fingerprint'] = hash('sha256', $currentPasswordHash);
    $_SESSION['mikanbox_by_device'] = true;
} elseif (($_SESSION['admin_logged_in'] ?? false) === true && !empty($_SESSION['mikanbox_by_device'])) {
    mikanBoxClearAuthentication(); // that device was stopped
} elseif (($_SESSION['admin_logged_in'] ?? false) === true
    && !hash_equals(hash('sha256', $currentPasswordHash), (string)($_SESSION['mikanbox_password_fingerprint'] ?? ''))) {
    mikanBoxClearAuthentication();
}

// CSRF token generation and verification
function generateCsrfToken() {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function verifyCsrfToken($token) {
    return isset($_SESSION['csrf_token']) && hash_equals($_SESSION['csrf_token'], $token);
}

function csrfField() {
    return '<input type="hidden" name="csrf_token" value="' . generateCsrfToken() . '">';
}
