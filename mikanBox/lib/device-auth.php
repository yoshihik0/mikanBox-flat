<?php
if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) { http_response_code(403); exit; } // direct request guard
// ==========================================
// mikanBox Device Authentication (lib/device-auth.php) — flat edition
// ==========================================
// The flat edition signs in with a password (the default) OR with registered devices. Both work
// only while moving from the password to devices, for MIKANBOX_DEVICE_MIGRATION_DAYS at most.
// Device mode is in force when settings.json holds no password_hash and the device store says so.
// The store is DATA_DIR/security/devices.json.php, apart from settings so that exports, MCP
// get_settings and settings saves never touch it. It keeps only SHA-256 hashes of device tokens
// and codes. Behaviour follows the SQLite edition's lib/device-auth.php (one account, no invites).

require_once __DIR__ . '/session.php';
require_once __DIR__ . '/security.php';

const MIKANBOX_DEVICE_CODE_HOURS = 3;
// A device added with a code cannot stop other devices for this long, so a stolen code
// cannot be used to lock the owner out before they notice.
const MIKANBOX_DEVICE_PROBATION_DAYS = 3;
const MIKANBOX_DEVICE_MIGRATION_DAYS = 7;
const MIKANBOX_DEVICE_EXPIRY_CHOICES = [30, 90, 180];
const MIKANBOX_DEVICE_RENEW_SECONDS = 3600;
const MIKANBOX_DEVICE_COOKIE_DAYS = 400;
const MIKANBOX_DEVICE_CODE_ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

// ---- Store ----

function mikanBoxDeviceStoreFile(): string {
    return DATA_DIR . '/security/devices.json.php';
}

function mikanBoxDeviceStoreDefaults(): array {
    return ['enabled' => false, 'expiry_days' => 30, 'devices' => [], 'codes' => [], 'used_tokens' => [], 'migrate_until' => 0, 'migrate_password' => ''];
}

/**
 * Read the store. No file: password edition, nothing registered. A file that exists but cannot be
 * read counts as device mode with no device: it fails closed, and only the setup token gets in.
 */
function mikanBoxDeviceStore(): array {
    $path = mikanBoxDeviceStoreFile();
    clearstatcache(true, $path);
    if (!file_exists($path)) return mikanBoxDeviceStoreDefaults();
    $raw = (string)@file_get_contents($path);
    $data = str_starts_with($raw, MIKANBOX_SECURITY_GUARD) ? json_decode(substr($raw, strlen(MIKANBOX_SECURITY_GUARD)), true) : null;
    if (!is_array($data)) return ['enabled' => true, 'unreadable' => true] + mikanBoxDeviceStoreDefaults();
    return $data + mikanBoxDeviceStoreDefaults();
}

/**
 * Change the store under the security lock. $operation receives the store by reference; return
 * false from it to write nothing. Throws when the store cannot be locked, read or written.
 */
function mikanBoxDeviceUpdate(callable $operation) {
    $done = mikanBoxSecurityLocked(function (string $dir) use ($operation) {
        $store = mikanBoxDeviceStore();
        if (!empty($store['unreadable'])) return null;
        $before = $store;
        $result = $operation($store);
        if ($result === false || $store === $before) return [$result];
        $temp = tempnam($dir, '.devices-');
        if ($temp === false) return null;
        if (!@rename($temp, $temp . '.php')) { @unlink($temp); return null; }
        $temp .= '.php';
        @chmod($temp, 0600);
        $json = json_encode($store, JSON_UNESCAPED_UNICODE);
        if ($json === false || @file_put_contents($temp, MIKANBOX_SECURITY_GUARD . $json) === false || !@rename($temp, mikanBoxDeviceStoreFile())) {
            @unlink($temp);
            return null;
        }
        return [$result];
    });
    if ($done === null) throw new RuntimeException(function_exists('t') ? t('err_save_failed') : 'Unable to save the device list');
    return $done[0];
}

/** Device sign-in is in force. A password in settings.json always wins (see the spec: moving a site). */
function mikanBoxDeviceMode(?array $settings = null): bool {
    $settings ??= $GLOBALS['mikanbox_settings'] ?? [];
    return (string)($settings['password_hash'] ?? '') === '' && !empty(mikanBoxDeviceStore()['enabled']);
}

/** Switch off and forget every device and code. Used setup tokens stay remembered. */
function mikanBoxDeviceDisable(): void {
    if (!file_exists(mikanBoxDeviceStoreFile())) return;
    mikanBoxDeviceUpdate(function (array &$store) {
        $store['enabled'] = false;
        $store['devices'] = [];
        $store['codes'] = [];
        $store['migrate_until'] = 0;
        $store['migrate_password'] = '';
    });
}

// ---- Moving from the password to devices ----

/**
 * The deadline of a move in progress, or 0. It is tied to the password it started with: another
 * password (changed, or a site copied over this one) wins over the device list as usual.
 */
function mikanBoxDeviceMigrationUntil(string $passwordHash): int {
    if ($passwordHash === '') return 0;
    $store = mikanBoxDeviceStore();
    if (empty($store['enabled']) || !hash_equals((string)$store['migrate_password'], hash('sha256', $passwordHash))) return 0;
    return (int)$store['migrate_until'];
}

/**
 * Past the deadline the password stops working: it is removed from $settings, and true is returned
 * so that the caller saves them. With no working device left, the move is dropped instead.
 */
function mikanBoxDeviceApplyDeadline(array &$settings): bool {
    $until = mikanBoxDeviceMigrationUntil((string)($settings['password_hash'] ?? ''));
    if ($until === 0 || $until > time()) return false;
    if (mikanBoxDeviceActiveCount() === 0) {
        try { mikanBoxDeviceDisable(); } catch (RuntimeException $error) {}
        return false;
    }
    $settings['password_hash'] = '';
    return true;
}

/** The password is gone: nothing is left to move. */
function mikanBoxDeviceEndMigration(): void {
    mikanBoxDeviceUpdate(function (array &$store) {
        $store['migrate_until'] = 0;
        $store['migrate_password'] = '';
    });
}

/** During a move, a browser signed in with the password registers itself. */
function mikanBoxDeviceRegisterHere(string $name): bool {
    $added = mikanBoxDeviceUpdate(function (array &$store) use ($name) {
        if (empty($store['enabled']) || (int)$store['migrate_until'] <= time()) return false;
        [$token, $device] = mikanBoxDeviceNewRecord($store, $name, 'password');
        $store['devices'][$device['id']] = $device;
        return [$token, $device];
    });
    if (!$added) return false;
    mikanBoxDeviceRegistered($added[0], $added[1]);
    return true;
}

// ---- Cookie ----

function mikanBoxDeviceCookieName(): string {
    return 'mikanBoxDevice' . substr(hash('sha256', realpath(CORE_DIR) ?: CORE_DIR), 0, 32);
}

function mikanBoxDeviceSetCookie(string $value, int $expires): void {
    if (PHP_SAPI === 'cli' || headers_sent()) return;
    $secure = mikanBoxRequestIsHttps();
    setcookie(mikanBoxDeviceCookieName(), $value, ['expires' => $expires, 'path' => '/', 'secure' => $secure, 'httponly' => true, 'samesite' => 'Lax']);
}

function mikanBoxDeviceClearCookie(): void {
    mikanBoxDeviceSetCookie('', time() - 3600);
    unset($_COOKIE[mikanBoxDeviceCookieName()]);
}

function mikanBoxDeviceCookieToken(): string {
    $value = $_COOKIE[mikanBoxDeviceCookieName()] ?? '';
    return (is_string($value) && preg_match('/\A[A-Za-z0-9_-]{43}\z/', $value)) ? $value : '';
}

// ---- Devices ----

function mikanBoxDeviceExpiryDays(?array $store = null): int {
    $days = (int)(($store ?? mikanBoxDeviceStore())['expiry_days'] ?? 30);
    return in_array($days, MIKANBOX_DEVICE_EXPIRY_CHOICES, true) ? $days : 30;
}

function mikanBoxDeviceSetExpiryDays(int $days): bool {
    if (!in_array($days, MIKANBOX_DEVICE_EXPIRY_CHOICES, true)) return false;
    mikanBoxDeviceUpdate(function (array &$store) use ($days) { $store['expiry_days'] = $days; });
    return true;
}

/** A name for a device the owner did not name: browser and system, e.g. "Chrome (Mac)". */
function mikanBoxDeviceAutoName(): string {
    $ua = (string)($_SERVER['HTTP_USER_AGENT'] ?? '');
    $pick = static function (array $map) use ($ua): string {
        foreach ($map as $needle => $label) if (str_contains($ua, $needle)) return $label;
        return '';
    };
    $browser = $pick(['Edg' => 'Edge', 'OPR/' => 'Opera', 'Firefox' => 'Firefox', 'FxiOS' => 'Firefox', 'CriOS' => 'Chrome', 'Chrome' => 'Chrome', 'Safari' => 'Safari']);
    $system = $pick(['iPhone' => 'iPhone', 'iPad' => 'iPad', 'Android' => 'Android', 'Macintosh' => 'Mac', 'Windows' => 'Windows', 'CrOS' => 'ChromeOS', 'Linux' => 'Linux']);
    if ($browser === '') return $system !== '' ? $system : t('device_default_name');
    return $system === '' ? $browser : "$browser ($system)";
}

function mikanBoxDeviceName(string $name): string {
    $name = trim(preg_replace('/[\x00-\x1f\x7f]+/u', ' ', $name) ?? '');
    return mb_substr($name, 0, 60) ?: '—';
}

/** A device record and the token that goes into the browser's cookie. */
function mikanBoxDeviceNewRecord(array $store, string $name, string $via): array {
    $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    $now = time();
    return [$token, [
        'id' => bin2hex(random_bytes(16)), 'token_hash' => hash('sha256', $token), 'name' => mikanBoxDeviceName($name),
        'created_at' => $now, 'last_used_at' => $now, 'expires_at' => $now + mikanBoxDeviceExpiryDays($store) * 86400,
        'seen_until' => $now, 'via' => $via,
    ]];
}

/** Send the new device's cookie and record it in the audit log. */
function mikanBoxDeviceRegistered(string $token, array $device): void {
    mikanBoxDeviceSetCookie($token, time() + MIKANBOX_DEVICE_COOKIE_DAYS * 86400);
    $_COOKIE[mikanBoxDeviceCookieName()] = $token; // this request already holds the new device
    mikanBoxCurrentDevice(true);
    mikanBoxAudit('device_registered', ['target' => $device['id']]);
}

/**
 * Switch device sign-in on and register this browser ('setup': no probation). With a password
 * hash, this starts a move: that password keeps working until the deadline.
 */
function mikanBoxDeviceEnable(string $name, string $passwordHash = ''): void {
    [$token, $device] = mikanBoxDeviceUpdate(function (array &$store) use ($name, $passwordHash) {
        $store['enabled'] = true;
        $store['migrate_until'] = $passwordHash === '' ? 0 : time() + MIKANBOX_DEVICE_MIGRATION_DAYS * 86400;
        $store['migrate_password'] = $passwordHash === '' ? '' : hash('sha256', $passwordHash);
        $store['devices'] = [];
        $store['codes'] = [];
        [$token, $device] = mikanBoxDeviceNewRecord($store, $name, 'setup');
        $store['devices'][$device['id']] = $device;
        return [$token, $device];
    });
    mikanBoxDeviceRegistered($token, $device);
}

/**
 * The registered device behind this request's cookie, or null. Renews it while in use.
 * Cached for the request.
 */
function mikanBoxCurrentDevice(bool $refresh = false): ?array {
    static $cache = false;
    if ($refresh) $cache = false;
    if ($cache !== false) return $cache;
    $token = mikanBoxDeviceCookieToken();
    if ($token === '') return $cache = null;
    $hash = hash('sha256', $token);
    $now = time();
    $store = mikanBoxDeviceStore();
    if (empty($store['enabled'])) return $cache = null;
    foreach ($store['devices'] as $id => $device) {
        if (!hash_equals((string)$device['token_hash'], $hash)) continue;
        if (!empty($device['revoked_at']) || (int)$device['expires_at'] <= $now) return $cache = null;
        if ($now - (int)$device['last_used_at'] > MIKANBOX_DEVICE_RENEW_SECONDS) {
            try {
                mikanBoxDeviceUpdate(function (array &$fresh) use ($id, $now) {
                    if (!isset($fresh['devices'][$id]) || !empty($fresh['devices'][$id]['revoked_at'])) return false;
                    $fresh['devices'][$id]['last_used_at'] = $now;
                    $fresh['devices'][$id]['expires_at'] = $now + mikanBoxDeviceExpiryDays($fresh) * 86400;
                });
            } catch (RuntimeException $error) { /* the sign-in itself still holds */ }
        }
        return $cache = $device;
    }
    return $cache = null;
}

/** Derive the session's sign-in state from the device cookie (device mode only). */
function mikanBoxDeviceLogin(): ?array {
    $device = mikanBoxCurrentDevice();
    if ($device === null) {
        mikanBoxClearAuthentication();
        return null;
    }
    mikanBoxEnsureSession();
    $_SESSION['admin_logged_in'] = true;
    return $device;
}

/** Sign the session in right after this browser was registered. */
function mikanBoxDeviceSignIn(): void {
    if (!mikanBoxEnsureSession()) throw new RuntimeException('Unable to start mikanBox session');
    mikanBoxRenewAuthentication();
    $_SESSION['admin_logged_in'] = true;
}

function mikanBoxDeviceOnProbation(array $device): bool {
    return ($device['via'] ?? '') !== 'setup'
        && (time() - (int)$device['created_at']) < MIKANBOX_DEVICE_PROBATION_DAYS * 86400;
}

/** Devices that still work, oldest first. */
function mikanBoxDeviceList(): array {
    $now = time();
    $list = array_values(array_filter(mikanBoxDeviceStore()['devices'], static fn($d) => empty($d['revoked_at']) && (int)$d['expires_at'] > $now));
    usort($list, static fn($a, $b) => (int)$a['created_at'] <=> (int)$b['created_at']);
    return $list;
}

function mikanBoxDeviceActiveCount(): int {
    return count(mikanBoxDeviceList());
}

/** Stop a device and the unused codes it issued. */
function mikanBoxDeviceRevoke(array $actor, string $id): void {
    if ($id !== $actor['id'] && mikanBoxDeviceOnProbation($actor)) {
        throw new RuntimeException(t('err_device_probation', MIKANBOX_DEVICE_PROBATION_DAYS));
    }
    $keptFirst = false;
    $stopped = mikanBoxDeviceUpdate(function (array &$store) use ($actor, $id, &$keptFirst) {
        if (!isset($store['devices'][$id])) return false;
        // While moving from the password, the device that started the move is its owner's: only
        // it may stop itself. Otherwise someone who learned the password could take the move over.
        if ((int)$store['migrate_until'] > 0 && $id !== $actor['id'] && ($store['devices'][$id]['via'] ?? '') === 'setup') {
            $keptFirst = true;
            return false;
        }
        unset($store['devices'][$id]);
        $store['codes'] = array_filter($store['codes'], static fn($c) => $c['created_by'] !== $id);
        return true;
    });
    if ($keptFirst) throw new RuntimeException(t('err_auth_migrate_keep_first'));
    if ($stopped) mikanBoxAudit('device_revoked', ['target' => $id]);
}

/** Devices added by code since this one last looked; marks them as seen. */
function mikanBoxDeviceUnseen(array $device): array {
    $since = (int)($device['seen_until'] ?? 0);
    $new = array_values(array_filter(mikanBoxDeviceList(), static fn($d) => $d['id'] !== $device['id'] && in_array($d['via'] ?? '', ['code', 'password'], true) && (int)$d['created_at'] > $since));
    if ($new) {
        $latest = max(array_map(static fn($d) => (int)$d['created_at'], $new));
        try {
            mikanBoxDeviceUpdate(function (array &$store) use ($device, $latest) {
                if (!isset($store['devices'][$device['id']])) return false;
                $store['devices'][$device['id']]['seen_until'] = $latest;
            });
        } catch (RuntimeException $error) { /* shown again next time */ }
    }
    return $new;
}

// ---- One-time codes for adding a device ----

function mikanBoxDeviceNormalizeCode(string $code): string {
    $code = strtoupper(preg_replace('/[\s\-]+/', '', $code) ?? '');
    return strtr($code, ['O' => '0', 'I' => '1', 'L' => '1']);
}

function mikanBoxDeviceIssueCode(array $creator): string {
    $code = '';
    for ($i = 0; $i < 10; $i++) $code .= MIKANBOX_DEVICE_CODE_ALPHABET[random_int(0, 31)];
    mikanBoxDeviceUpdate(function (array &$store) use ($code, $creator) {
        $now = time();
        $store['codes'] = array_filter($store['codes'], static fn($c) => (int)$c['expires_at'] > $now);
        $store['codes'][hash('sha256', $code)] = ['created_by' => $creator['id'], 'created_at' => $now, 'expires_at' => $now + MIKANBOX_DEVICE_CODE_HOURS * 3600];
    });
    mikanBoxAudit('code_issued');
    return substr($code, 0, 5) . '-' . substr($code, 5);
}

/** Register this browser with a one-time code. False when the code is wrong, used or expired. */
function mikanBoxDeviceClaimCode(string $code, string $deviceName): bool {
    $hash = hash('sha256', mikanBoxDeviceNormalizeCode($code));
    $claimed = mikanBoxDeviceUpdate(function (array &$store) use ($hash, $deviceName) {
        if (empty($store['enabled']) || !isset($store['codes'][$hash]) || (int)$store['codes'][$hash]['expires_at'] <= time()) return false;
        unset($store['codes'][$hash]);
        [$token, $device] = mikanBoxDeviceNewRecord($store, $deviceName, 'code');
        $store['devices'][$device['id']] = $device;
        return [$token, $device];
    });
    if (!$claimed) return false;
    mikanBoxDeviceRegistered($claimed[0], $claimed[1]);
    return true;
}

/** Unused codes, newest first, in the shape the shared device screen reads. */
function mikanBoxDeviceCodes(): array {
    $now = time();
    $codes = [];
    foreach (mikanBoxDeviceStore()['codes'] as $hash => $c) {
        if ((int)$c['expires_at'] > $now) $codes[] = ['code_hash' => (string)$hash, 'username' => '', 'display_name' => ''] + $c;
    }
    usort($codes, static fn($a, $b) => (int)$b['created_at'] <=> (int)$a['created_at']);
    return $codes;
}

function mikanBoxDeviceCancelCode(string $codeHash): void {
    mikanBoxDeviceUpdate(function (array &$store) use ($codeHash) { unset($store['codes'][$codeHash]); });
}

// ---- Setup token: recovery when every device is lost ----

/** 'missing' | 'weak' | 'used' | 'ready'. In device mode each token value works once. */
function mikanBoxDeviceTokenState(): string {
    $state = mikanBoxSetupTokenState();
    if ($state !== 'ready') return $state;
    return in_array(hash('sha256', mikanBoxSetupToken()), mikanBoxDeviceStore()['used_tokens'], true) ? 'used' : 'ready';
}

/** Spend the setup token: every device and code is dropped and this browser becomes the only one. */
function mikanBoxDeviceRecover(string $token, string $name): bool {
    if (!mikanBoxSetupTokenMatches($token)) return false;
    $hash = hash('sha256', trim($token));
    $result = mikanBoxDeviceUpdate(function (array &$store) use ($hash, $name) {
        if (in_array($hash, $store['used_tokens'], true)) return false;
        $store['used_tokens'][] = $hash;
        $store['enabled'] = true;
        $store['devices'] = [];
        $store['codes'] = [];
        [$newToken, $device] = mikanBoxDeviceNewRecord($store, $name, 'setup');
        $store['devices'][$device['id']] = $device;
        return [$newToken, $device];
    });
    if (!$result) return false;
    mikanBoxSetupTokenReset();
    mikanBoxDeviceRegistered($result[0], $result[1]);
    return true;
}
