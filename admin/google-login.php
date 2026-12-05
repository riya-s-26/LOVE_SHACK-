<?php
/**
 * THE LOVE SHACK — Admin Google OAuth 2.0 Initiation
 * Generates cryptographic state, nonce, and PKCE verifier, then redirects to Google.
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

$cfg = get_google_oauth_config();
if (!is_google_oauth_configured($cfg)) {
    header('Location: login.php?error=oauth_not_configured');
    exit;
}

$state = bin2hex(random_bytes(32));
$nonce = bin2hex(random_bytes(32));
$codeVerifier = base64url_encode(random_bytes(64));
$codeChallenge = base64url_encode(hash('sha256', $codeVerifier, true));

$_SESSION['google_oauth'] = [
    'state'         => $state,
    'nonce'         => $nonce,
    'code_verifier' => $codeVerifier,
    'created_at'    => time(),
];

$authUrl = google_oauth_build_auth_url($cfg, $state, $nonce, $codeChallenge);
header('Location: ' . $authUrl);
exit;
