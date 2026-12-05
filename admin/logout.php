<?php
/**
 * THE LOVE SHACK — Admin Logout Action
 * Clears only the local admin session without signing out of the user's Google account.
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';

admin_logout();
header('Location: login.php?logged_out=1');
exit;
