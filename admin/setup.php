<?php
/**
 * THE LOVE SHACK — Approved Google Administrator Provisioning
 * Restricted exclusively to authenticated primary administrators (`role = 'admin'`).
 * Legacy unauthenticated password-based setup has been disabled.
 */

declare(strict_types=1);

$adminPage = 'setup';
$adminTitle = 'Approved Administrators';
require_once __DIR__ . '/includes/admin_header.php';

$pdo = get_db_connection();
$notice = '';
$error = '';
$currentAdminId = (int)($_SESSION['admin_user_id'] ?? 0);
$currentAdminRole = (string)($_SESSION['admin_role'] ?? '');
$canManageAdmins = ($currentAdminRole === 'admin');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$canManageAdmins) {
        $error = 'Only primary administrators can manage approved Google admin accounts.';
    } elseif (!verify_admin_csrf_token($_POST['csrf_token'] ?? null)) {
        $error = 'Invalid security token. Please refresh the page and try again.';
    } elseif (!$pdo) {
        $error = 'Database connection unavailable.';
    } else {
        $action = (string)($_POST['action'] ?? '');

        if ($action === 'provision_admin') {
            $username = preg_replace('/[^a-zA-Z0-9._-]/', '', trim((string)($_POST['username'] ?? '')));
            $fullName = trim((string)($_POST['full_name'] ?? ''));
            $email = strtolower(trim((string)($_POST['email'] ?? '')));
            $role = in_array($_POST['role'] ?? '', ['admin', 'concierge'], true) ? (string)$_POST['role'] : 'admin';

            if (strlen($username) < 3 || strlen($username) > 64) {
                $error = 'Username must be 3–64 characters (letters, numbers, dot, underscore, hyphen).';
            } elseif ($fullName === '') {
                $error = 'Please enter the administrator full name.';
            } elseif (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                $error = 'Please provide a valid Google account email address.';
            } else {
                try {
                    $check = $pdo->prepare("SELECT id, google_sub FROM admin_users WHERE LOWER(email) = ? OR username = ? LIMIT 1");
                    $check->execute([$email, $username]);
                    $existing = $check->fetch();

                    if ($existing) {
                        $error = 'An administrator with that username or email already exists.';
                    } else {
                        $ins = $pdo->prepare(
                            "INSERT INTO admin_users (username, email, google_sub, password_hash, full_name, role, is_active)
                             VALUES (?, ?, NULL, NULL, ?, ?, 1)"
                        );
                        $ins->execute([$username, $email, $fullName, $role]);
                        $notice = "Approved Google administrator '{$email}' provisioned. Their Google account will bind automatically on first verified sign-in.";
                    }
                } catch (Exception $e) {
                    error_log('Provision admin error: ' . $e->getMessage());
                    $error = 'Unable to provision administrator account.';
                }
            }
        } elseif ($action === 'toggle_active') {
            $targetId = (int)($_POST['admin_id'] ?? 0);
            $newStatus = (int)($_POST['new_status'] ?? 0) === 1 ? 1 : 0;

            if ($targetId === $currentAdminId && $newStatus === 0) {
                $error = 'You cannot deactivate your own active administrator account.';
            } elseif ($targetId > 0) {
                try {
                    $upd = $pdo->prepare("UPDATE admin_users SET is_active = ? WHERE id = ?");
                    $upd->execute([$newStatus, $targetId]);
                    $notice = $newStatus === 1 ? 'Administrator account activated.' : 'Administrator account deactivated.';
                } catch (Exception $e) {
                    error_log('Toggle admin status error: ' . $e->getMessage());
                    $error = 'Unable to update administrator status.';
                }
            }
        }
    }
}

$admins = [];
if ($pdo) {
    try {
        $stmt = $pdo->query(
            "SELECT id, username, email, google_sub, full_name, role, is_active, last_login, created_at
             FROM admin_users
             ORDER BY id ASC"
        );
        $admins = $stmt->fetchAll();
    } catch (Exception $e) {
        error_log('Fetch admin_users error: ' . $e->getMessage());
    }
}

$csrfToken = get_admin_csrf_token();
?>

<div class="admin-header-row">
  <div>
    <h1>Approved Google Administrators</h1>
    <p>Manage authorized Google accounts for The Love Shack admin portal. Password-based login and public registration are disabled.</p>
  </div>
</div>

<?php if ($notice !== ''): ?>
  <div style="background: #ecfdf5; border-left: 4px solid var(--color-secondary); color: #065f46; padding: 14px 18px; border-radius: var(--radius-sm); margin-bottom: 24px;">
    <?= htmlspecialchars($notice) ?>
  </div>
<?php endif; ?>

<?php if ($error !== ''): ?>
  <div style="background: #fef2f2; border-left: 4px solid #ef4444; color: #991b1b; padding: 14px 18px; border-radius: var(--radius-sm); margin-bottom: 24px;">
    <?= htmlspecialchars($error) ?>
  </div>
<?php endif; ?>

<?php if ($canManageAdmins): ?>
  <div class="admin-card">
    <div class="admin-card-header">
      <h2>Authorize a New Google Administrator</h2>
    </div>

    <form method="POST" action="setup.php">
      <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
      <input type="hidden" name="action" value="provision_admin">

      <div class="admin-grid-2">
        <div class="admin-form-group">
          <label for="username">Username</label>
          <input type="text" id="username" name="username" placeholder="e.g. alexandra" required minlength="3" maxlength="64">
        </div>

        <div class="admin-form-group">
          <label for="full_name">Full Name</label>
          <input type="text" id="full_name" name="full_name" placeholder="e.g. Alexandra Host Concierge" required>
        </div>
      </div>

      <div class="admin-grid-2">
        <div class="admin-form-group">
          <label for="email">Approved Google Email</label>
          <input type="email" id="email" name="email" placeholder="name@gmail.com" required>
        </div>

        <div class="admin-form-group">
          <label for="role">Role</label>
          <select id="role" name="role">
            <option value="admin">admin (Full Access)</option>
            <option value="concierge">concierge (Operations)</option>
          </select>
        </div>
      </div>

      <div style="display: flex; justify-content: flex-end;">
        <button type="submit" class="btn btn-teal" style="padding: 10px 24px; font-size: 0.78rem;">
          Approve Google Administrator
        </button>
      </div>
    </form>
  </div>
<?php endif; ?>

<div class="admin-card">
  <div class="admin-card-header">
    <h2>Authorized Administrators (<?= count($admins) ?>)</h2>
  </div>

  <?php if (empty($admins)): ?>
    <p style="color: var(--color-text-muted); padding: 12px 0;">No administrator records found.</p>
  <?php else: ?>
    <div class="admin-table-wrap">
      <table class="admin-table">
        <thead>
          <tr>
            <th>Username</th>
            <th>Full Name</th>
            <th>Approved Email</th>
            <th>Role</th>
            <th>Google Link</th>
            <th>Status</th>
            <th>Last Login</th>
            <?php if ($canManageAdmins): ?><th>Action</th><?php endif; ?>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($admins as $adm): ?>
            <tr>
              <td><strong><?= htmlspecialchars($adm['username']) ?></strong></td>
              <td><?= htmlspecialchars($adm['full_name']) ?></td>
              <td><?= htmlspecialchars($adm['email']) ?></td>
              <td><?= htmlspecialchars($adm['role']) ?></td>
              <td>
                <?php if (!empty($adm['google_sub'])): ?>
                  <span class="badge badge-confirmed">Linked</span>
                <?php else: ?>
                  <span class="badge badge-pending">Pending First Sign-In</span>
                <?php endif; ?>
              </td>
              <td>
                <?php if ((int)$adm['is_active'] === 1): ?>
                  <span class="badge badge-confirmed">Active</span>
                <?php else: ?>
                  <span class="badge badge-declined">Inactive</span>
                <?php endif; ?>
              </td>
              <td><?= !empty($adm['last_login']) ? htmlspecialchars((string)$adm['last_login']) : 'Never' ?></td>
              <?php if ($canManageAdmins): ?>
                <td>
                  <?php if ((int)$adm['id'] !== $currentAdminId): ?>
                    <form method="POST" action="setup.php" style="display:inline;">
                      <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                      <input type="hidden" name="action" value="toggle_active">
                      <input type="hidden" name="admin_id" value="<?= (int)$adm['id'] ?>">
                      <input type="hidden" name="new_status" value="<?= (int)$adm['is_active'] === 1 ? '0' : '1' ?>">
                      <button type="submit" class="btn btn-outline" style="padding: 4px 10px; font-size: 0.72rem;">
                        <?= (int)$adm['is_active'] === 1 ? 'Deactivate' : 'Activate' ?>
                      </button>
                    </form>
                  <?php else: ?>
                    <span style="font-size: 0.75rem; color: var(--color-text-muted);">Current Session</span>
                  <?php endif; ?>
                </td>
              <?php endif; ?>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</div>

<?php require_once __DIR__ . '/includes/admin_footer.php'; ?>
