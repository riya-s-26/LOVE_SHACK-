<?php
/**
 * THE LOVE SHACK — Admin Google OAuth 2.0 Callback Handler
 * Validates state, exchanges code with PKCE, verifies RS256 ID token & nonce,
 * and authorizes approved administrators against `admin_users`.
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/google_oauth.php';

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

if (is_admin_logged_in()) {
    header('Location: dashboard.php');
    exit;
}

$redirectWithError = static function (string $code): never {
    header('Location: login.php?error=' . rawurlencode($code));
    exit;
};

// Handle user cancellation or provider errors
if (!empty($_GET['error'])) {
    unset($_SESSION['google_oauth']);
    $providerErr = (string)$_GET['error'];
    error_log('Google OAuth provider returned error: ' . $providerErr);
    $redirectWithError($providerErr === 'access_denied' ? 'oauth_cancelled' : 'oauth_failed');
}

$code = trim((string)($_GET['code'] ?? ''));
$state = trim((string)($_GET['state'] ?? ''));

$oauthSession = $_SESSION['google_oauth'] ?? null;
// One-time use: clear temporary OAuth state immediately to prevent replay
unset($_SESSION['google_oauth']);

if (
    $code === ''
    || $state === ''
    || !is_array($oauthSession)
    || empty($oauthSession['state'])
    || empty($oauthSession['nonce'])
    || empty($oauthSession['code_verifier'])
    || empty($oauthSession['created_at'])
    || (time() - (int)$oauthSession['created_at']) > 600
    || !hash_equals((string)$oauthSession['state'], $state)
) {
    error_log('Google OAuth callback rejected: invalid, missing, or expired state/session.');
    $redirectWithError('invalid_state');
}

$cfg = get_google_oauth_config();
if (!is_google_oauth_configured($cfg)) {
    error_log('Google OAuth callback rejected: OAuth credentials are not configured.');
    $redirectWithError('oauth_not_configured');
}

$tokenResult = google_oauth_exchange_code($code, (string)$oauthSession['code_verifier'], $cfg);
if (!$tokenResult['success']) {
    $redirectWithError((string)($tokenResult['code'] ?? 'oauth_failed'));
}

$idVerification = verify_google_id_token(
    (string)$tokenResult['id_token'],
    $cfg['client_id'],
    (string)$oauthSession['nonce']
);

if (!$idVerification['success']) {
    error_log('Google OAuth ID token validation failed: ' . (string)($idVerification['code'] ?? 'token_invalid'));
    $redirectWithError((string)($idVerification['code'] ?? 'token_invalid'));
}

$authResult = admin_authenticate_google($idVerification['claims']);
if (!$authResult['success']) {
    error_log('Google OAuth admin authorization failed: ' . (string)($authResult['code'] ?? 'unauthorized'));
    $redirectWithError((string)($authResult['code'] ?? 'unauthorized'));
}

header('Location: dashboard.php');
exit;
