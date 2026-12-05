<?php
/**
 * THE LOVE SHACK — Admin Authentication Helper
 * Google OAuth 2.0 / OpenID Connect Session & Authorization Guard
 */

declare(strict_types=1);

require_once __DIR__ . '/functions.php';

/**
 * Determine whether the current request arrived over HTTPS.
 */
function is_https_request(): bool {
    if (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off') {
        return true;
    }
    return (int)($_SERVER['SERVER_PORT'] ?? 0) === 443;
}

/**
 * Start PHP session with secure cookie attributes for local HTTP and production HTTPS.
 * Uses SameSite=Lax so the session cookie survives the OAuth top-level redirect back from Google.
 */
function start_secure_admin_session(): void {
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    if (!headers_sent()) {
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        session_name('LS_ADMIN_SESSID');
        session_set_cookie_params([
            'lifetime' => 0,
            'path'     => '/',
            'domain'   => '',
            'secure'   => is_https_request(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    session_start();
}

start_secure_admin_session();

function is_admin_logged_in(): bool {
    return !empty($_SESSION['admin_user_id'])
        && !empty($_SESSION['admin_username'])
        && !empty($_SESSION['admin_role'])
        && !empty($_SESSION['admin_google_sub'])
        && ($_SESSION['admin_auth_provider'] ?? '') === 'google';
}

function require_admin_login(): void {
    if (!is_admin_logged_in()) {
        header('Location: login.php');
        exit;
    }

    $pdo = get_db_connection();
    if (!$pdo) {
        admin_logout();
        header('Location: login.php?error=db_unavailable');
        exit;
    }

    try {
        $stmt = $pdo->prepare(
            "SELECT id, username, full_name, email, role, google_sub, is_active
             FROM admin_users
             WHERE id = ? AND google_sub = ? AND is_active = 1
             LIMIT 1"
        );
        $stmt->execute([(int)$_SESSION['admin_user_id'], (string)$_SESSION['admin_google_sub']]);
        $user = $stmt->fetch();

        if (!$user) {
            admin_logout();
            header('Location: login.php?error=inactive');
            exit;
        }

        $_SESSION['admin_username'] = $user['username'];
        $_SESSION['admin_name'] = $user['full_name'];
        $_SESSION['admin_email'] = $user['email'];
        $_SESSION['admin_role'] = $user['role'];
    } catch (Exception $e) {
        error_log('Admin session verification error: ' . $e->getMessage());
        admin_logout();
        header('Location: login.php?error=db_unavailable');
        exit;
    }
}

function admin_complete_session_login(array $user, string $googleSub): void {
    if (session_status() === PHP_SESSION_ACTIVE && !headers_sent()) {
        session_regenerate_id(true);
    }

    $_SESSION['admin_user_id']       = (int)$user['id'];
    $_SESSION['admin_username']      = (string)$user['username'];
    $_SESSION['admin_name']          = (string)$user['full_name'];
    $_SESSION['admin_email']         = (string)$user['email'];
    $_SESSION['admin_role']          = (string)($user['role'] ?? 'admin');
    $_SESSION['admin_google_sub']    = $googleSub;
    $_SESSION['admin_auth_provider'] = 'google';
}

/**
 * Authenticate a verified Google identity against approved `admin_users` records.
 */
function admin_authenticate_google(array $googleIdentity, ?PDO $overridePdo = null): array {
    $sub = trim((string)($googleIdentity['sub'] ?? ''));
    $email = strtolower(trim((string)($googleIdentity['email'] ?? '')));
    $emailVerified = ($googleIdentity['email_verified'] ?? false) === true;

    if ($sub === '' || $email === '' || !$emailVerified) {
        return [
            'success' => false,
            'code'    => 'unverified_email',
            'error'   => 'A verified Google account is required to sign in.',
        ];
    }

    $pdo = $overridePdo ?? get_db_connection();
    if (!$pdo) {
        return [
            'success' => false,
            'code'    => 'db_unavailable',
            'error'   => 'Authentication service is temporarily unavailable. Please verify database connectivity.',
        ];
    }

    try {
        // 1. Primary lookup by permanent Google subject identifier
        $stmt = $pdo->prepare("SELECT * FROM admin_users WHERE google_sub = ? LIMIT 1");
        $stmt->execute([$sub]);
        $user = $stmt->fetch();

        if ($user) {
            if ((int)$user['is_active'] !== 1) {
                return [
                    'success' => false,
                    'code'    => 'inactive',
                    'error'   => 'Your administrator account is inactive. Please contact the primary host administrator.',
                ];
            }

            $upd = $pdo->prepare("UPDATE admin_users SET last_login = NOW() WHERE id = ?");
            $upd->execute([$user['id']]);

            admin_complete_session_login($user, $sub);
            return ['success' => true, 'user' => $user];
        }

        // 2. Initial account linking via explicitly approved verified email address
        $stmt = $pdo->prepare("SELECT * FROM admin_users WHERE LOWER(email) = ? LIMIT 1");
        $stmt->execute([$email]);
        $user = $stmt->fetch();

        if (!$user) {
            return [
                'success' => false,
                'code'    => 'unauthorized',
                'error'   => 'This Google account is not authorized to access The Love Shack admin portal.',
            ];
        }

        if ((int)$user['is_active'] !== 1) {
            return [
                'success' => false,
                'code'    => 'inactive',
                'error'   => 'Your administrator account is inactive. Please contact the primary host administrator.',
            ];
        }

        if (!empty($user['google_sub']) && $user['google_sub'] !== $sub) {
            return [
                'success' => false,
                'code'    => 'unauthorized',
                'error'   => 'This administrator profile is already linked to a different Google account.',
            ];
        }

        $bind = $pdo->prepare(
            "UPDATE admin_users
             SET google_sub = ?, last_login = NOW()
             WHERE id = ? AND (google_sub IS NULL OR google_sub = '')"
        );
        $bind->execute([$sub, $user['id']]);

        if ($bind->rowCount() !== 1) {
            return [
                'success' => false,
                'code'    => 'unauthorized',
                'error'   => 'Unable to link this Google account. Please contact the primary administrator.',
            ];
        }

        $user['google_sub'] = $sub;
        admin_complete_session_login($user, $sub);

        return ['success' => true, 'user' => $user];
    } catch (Exception $e) {
        error_log('Google admin authentication error: ' . $e->getMessage());
        return [
            'success' => false,
            'code'    => 'db_unavailable',
            'error'   => 'Authentication system error. Please try again shortly.',
        ];
    }
}

function admin_logout(): void {
    $_SESSION = [];
    if (!headers_sent() && ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires'  => time() - 42000,
            'path'     => $params['path'] ?: '/',
            'domain'   => $params['domain'] ?: '',
            'secure'   => (bool)($params['secure'] ?? false),
            'httponly' => (bool)($params['httponly'] ?? true),
            'samesite' => $params['samesite'] ?: 'Lax',
        ]);
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_destroy();
    }
}

function get_admin_csrf_token(): string {
    if (empty($_SESSION['admin_csrf_token'])) {
        $_SESSION['admin_csrf_token'] = bin2hex(random_bytes(32));
    }
    return (string)$_SESSION['admin_csrf_token'];
}

function verify_admin_csrf_token(?string $token): bool {
    $sessionToken = (string)($_SESSION['admin_csrf_token'] ?? '');
    return $sessionToken !== '' && is_string($token) && hash_equals($sessionToken, $token);
}
