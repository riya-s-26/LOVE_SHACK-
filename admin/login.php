<?php
/**
 * THE LOVE SHACK — Admin Login Portal (Google OAuth 2.0)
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

$oauthConfigured = is_google_oauth_configured();
$errorCode = trim((string)($_GET['error'] ?? ''));
$loggedOut = ($_GET['logged_out'] ?? '') === '1';

$errorMessages = [
    'oauth_cancelled'      => 'Google sign-in was cancelled. Click Continue with Google whenever you are ready.',
    'invalid_state'        => 'Your sign-in session expired or could not be verified. Please try again.',
    'token_expired'        => 'Your Google authentication token expired. Please sign in again.',
    'invalid_nonce'        => 'Security verification failed during sign-in. Please try again.',
    'token_invalid'        => 'Google identity verification failed. Please try signing in again.',
    'unverified_email'     => 'Your Google account must have a verified email address to access the admin portal.',
    'unauthorized'         => 'Access denied. Your Google account is not authorized as a Love Shack administrator.',
    'inactive'             => 'Your administrator account is currently inactive. Please contact the primary host administrator.',
    'oauth_not_configured' => 'Google OAuth credentials are not configured yet. Add your Client ID and Secret in config/config.php.',
    'oauth_invalid_client' => 'Google OAuth client verification failed. Verify that GOOGLE_CLIENT_ID and GOOGLE_CLIENT_SECRET in config/config.php match your Google Cloud Console Web client.',
    'db_unavailable'       => 'The database connection is currently unavailable. Please verify MySQL is running and configured.',
    'oauth_failed'         => 'Unable to complete Google sign-in right now. Please try again shortly.',
];

$errorMessage = $errorCode !== '' ? ($errorMessages[$errorCode] ?? $errorMessages['oauth_failed']) : '';
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Admin Login | The Love Shack Aruba</title>

  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Bodoni+Moda:wght@700&family=Montserrat:wght@500;600;700&family=Lato:wght@400;700&display=swap" rel="stylesheet">

  <link rel="stylesheet" href="../assets/css/style.css?v=5.3">
  <style>
    body {
      background: linear-gradient(135deg, #0C3E52 0%, #072735 100%);
      min-height: 100vh;
      display: flex;
      align-items: center;
      justify-content: center;
      padding: 24px;
      font-family: var(--font-body);
    }
    .login-card {
      background: var(--color-white);
      max-width: 450px;
      width: 100%;
      border-radius: var(--radius-lg);
      padding: 44px 36px;
      box-shadow: 0 20px 48px rgba(0, 0, 0, 0.28);
      text-align: center;
    }
    .login-card .logo {
      font-size: 2.1rem;
      color: var(--color-primary);
      justify-content: center;
      margin-bottom: 8px;
      display: inline-block;
    }
    .login-badge {
      font-family: var(--font-ui);
      font-size: 0.72rem;
      font-weight: 700;
      letter-spacing: 0.15em;
      text-transform: uppercase;
      color: var(--color-secondary);
      display: block;
      margin-bottom: 22px;
    }
    .login-subtitle {
      font-size: 0.94rem;
      color: var(--color-text-muted);
      line-height: 1.55;
      margin-bottom: 26px;
    }
    .login-alert {
      background: #fee2e2;
      color: #991b1b;
      border-left: 4px solid #dc2626;
      padding: 12px 16px;
      border-radius: var(--radius-sm);
      font-size: 0.86rem;
      line-height: 1.45;
      margin-bottom: 22px;
      text-align: left;
    }
    .login-notice {
      background: #ecfdf5;
      color: #065f46;
      border-left: 4px solid var(--color-secondary);
      padding: 12px 16px;
      border-radius: var(--radius-sm);
      font-size: 0.86rem;
      line-height: 1.45;
      margin-bottom: 22px;
      text-align: left;
    }
    .login-warning {
      background: #fffbeb;
      color: #92400e;
      border-left: 4px solid #d97706;
      padding: 12px 16px;
      border-radius: var(--radius-sm);
      font-size: 0.84rem;
      line-height: 1.45;
      margin-bottom: 22px;
      text-align: left;
    }
    .btn-google-oauth {
      display: inline-flex;
      align-items: center;
      justify-content: center;
      gap: 12px;
      width: 100%;
      padding: 14px 20px;
      border-radius: var(--radius-sm);
      background: #ffffff;
      border: 1.5px solid #cfd8dc;
      color: var(--color-primary);
      font-family: var(--font-ui);
      font-size: 0.88rem;
      font-weight: 600;
      letter-spacing: 0.02em;
      text-decoration: none;
      cursor: pointer;
      transition: background-color 0.2s ease, border-color 0.2s ease, box-shadow 0.2s ease, transform 0.15s ease;
      box-shadow: 0 2px 8px rgba(12, 62, 82, 0.08);
    }
    .btn-google-oauth:hover,
    .btn-google-oauth:focus-visible {
      background: var(--color-aqua-soft);
      border-color: var(--color-secondary);
      box-shadow: 0 6px 18px rgba(13, 139, 153, 0.16);
      transform: translateY(-1px);
      outline: none;
    }
    .btn-google-oauth.disabled {
      opacity: 0.6;
      pointer-events: none;
    }
    .login-footer-note {
      margin-top: 26px;
      padding-top: 18px;
      border-top: 1px solid var(--color-border-light);
      font-size: 0.78rem;
      color: var(--color-text-muted);
      line-height: 1.55;
    }
    .login-footer-note a {
      color: var(--color-secondary);
      font-weight: 600;
      text-decoration: none;
    }
    .login-footer-note a:hover {
      text-decoration: underline;
    }
    @media (max-width: 480px) {
      .login-card {
        padding: 34px 22px;
      }
      .login-card .logo {
        font-size: 1.75rem;
      }
    }
  </style>
</head>
<body>

  <main class="login-card">
    <a class="logo" href="../index.php">The Love Shack Aruba</a>
    <span class="login-badge">CONCIERGE MANAGEMENT PORTAL</span>

    <p class="login-subtitle">
      Sign in with your approved Love Shack Google account to manage bookings, guest enquiries, pricing, and villa content.
    </p>

    <?php if ($loggedOut): ?>
      <div class="login-notice" role="status">
        You have been signed out of The Love Shack admin portal.
      </div>
    <?php endif; ?>

    <?php if ($errorMessage !== ''): ?>
      <div class="login-alert" role="alert">
        <?= htmlspecialchars($errorMessage) ?>
      </div>
    <?php endif; ?>

    <?php if (!$oauthConfigured && $errorCode !== 'oauth_not_configured'): ?>
      <div class="login-warning" role="status">
        Google OAuth is not configured yet. Add your Google Client ID and Client Secret in <code>config/config.php</code> before signing in.
      </div>
    <?php endif; ?>

    <a
      href="google-login.php"
      class="btn-google-oauth<?= !$oauthConfigured ? ' disabled' : '' ?>"
      <?= !$oauthConfigured ? 'aria-disabled="true" tabindex="-1"' : '' ?>
    >
      <svg width="20" height="20" viewBox="0 0 24 24" aria-hidden="true">
        <path fill="#4285F4" d="M23.49 12.27c0-.79-.07-1.54-.19-2.27H12v4.51h6.47a5.54 5.54 0 0 1-2.4 3.63v3.01h3.88c2.27-2.09 3.54-5.17 3.54-8.88z"/>
        <path fill="#34A853" d="M12 24c3.24 0 5.95-1.07 7.94-2.91l-3.88-3.01c-1.07.72-2.45 1.15-4.06 1.15-3.12 0-5.77-2.11-6.72-4.96H1.28v3.11A12 12 0 0 0 12 24z"/>
        <path fill="#FBBC05" d="M5.28 14.27A7.21 7.21 0 0 1 4.9 12c0-.79.14-1.56.38-2.27V6.62H1.28A12 12 0 0 0 0 12c0 1.94.46 3.77 1.28 5.38l4-3.11z"/>
        <path fill="#EA4335" d="M12 4.77c1.76 0 3.34.61 4.58 1.8l3.44-3.44C17.95 1.19 15.24 0 12 0A12 12 0 0 0 1.28 6.62l4 3.11c.95-2.85 3.6-4.96 6.72-4.96z"/>
      </svg>
      <span>Continue with Google</span>
    </a>

    <div class="login-footer-note">
      Restricted to pre-approved Love Shack administrators.<br>
      <a href="../index.php">&larr; Return to Public Website</a>
    </div>
  </main>

</body>
</html>
