<?php
/**
 * Account settings, one tab per section: profile, password, API access.
 */

require_once SRC_PATH . '/auth.php';
require_once SRC_PATH . '/school.php';
require_once SRC_PATH . '/api_keys.php';
require_once SRC_PATH . '/utils.php';

$instructor   = requireInstructor();
$instructorId = (int)$instructor['id'];

$error = null;
$db    = Database::get();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    try {
        checkCsrf();

        switch ($action) {

            case 'update_profile':
                $firstName = trim($_POST['first_name'] ?? '');
                $lastName  = trim($_POST['last_name'] ?? '');
                if ($firstName === '' || $lastName === '') {
                    throw new Exception(__('error_required'));
                }

                $stmt = $db->prepare("
                    UPDATE instructors
                    SET first_name = ?, last_name = ?, school_name = ?, city = ?, phone = ?, bio = ?, updated_at = CURRENT_TIMESTAMP
                    WHERE id = ?
                ");
                $stmt->execute([
                    $firstName,
                    $lastName,
                    trim($_POST['school_name'] ?? '') ?: null,
                    trim($_POST['city'] ?? '') ?: null,
                    trim($_POST['phone'] ?? '') ?: null,
                    trim($_POST['bio'] ?? '') ?: null,
                    $instructorId,
                ]);

                setFlash('success', __('auth_profile_saved'));
                header('Location: ?page=account');
                exit;

            // ── API access ─────────────────────────────────────────────
            case 'api_toggle':
                setApiEnabled($instructorId, !empty($_POST['enabled']));
                setFlash('success', !empty($_POST['enabled']) ? __('api_enabled_msg') : __('api_disabled_msg'));
                header('Location: ?page=account&tab=api');
                exit;

            case 'api_create_key':
                // The key is shown once, right after the redirect, then forgotten
                $_SESSION['new_api_key'] = createApiKey($instructorId, (string)($_POST['name'] ?? ''));
                header('Location: ?page=account&tab=api');
                exit;

            case 'api_revoke_key':
                revokeApiKey($instructorId, (int)($_POST['key_id'] ?? 0));
                setFlash('success', __('api_key_revoked'));
                header('Location: ?page=account&tab=api');
                exit;

            case 'change_password':
                $current = (string)($_POST['current_password'] ?? '');
                $new     = (string)($_POST['new_password'] ?? '');
                $confirm = (string)($_POST['password_confirm'] ?? '');

                if (!password_verify($current, $instructor['password_hash'])) {
                    throw new Exception(__('auth_error_current_password'));
                }
                if ($new !== $confirm) {
                    throw new Exception(__('auth_error_password_mismatch'));
                }

                setInstructorPassword($instructorId, $new);

                setFlash('success', __('auth_password_changed'));
                header('Location: ?page=account&tab=password');
                exit;
        }

    } catch (Exception $e) {
        $error = $e->getMessage();
    }
}

// $stats = getSchoolStats($instructorId); // LEGACY (school mission) counters, see below
$flash = getFlash();
$tab   = $_GET['tab'] ?? 'profile';
if (!in_array($tab, ['profile', 'password', 'api'], true)) $tab = 'profile';
// A failed form keeps its own tab open
if ($error !== null) {
    $tab = ['change_password' => 'password', 'api_toggle' => 'api', 'api_create_key' => 'api', 'api_revoke_key' => 'api'][$_POST['action'] ?? ''] ?? $tab;
}
$apiKeys   = getApiKeys($instructorId);
$newApiKey = $_SESSION['new_api_key'] ?? null;
unset($_SESSION['new_api_key']);
?>

<div class="container">
    <?php if ($flash): ?>
    <div class="alert alert-<?= htmlspecialchars($flash['type']) ?>"><?= htmlspecialchars($flash['message']) ?></div>
    <?php endif; ?>
    <?php if ($error): ?>
    <div class="alert alert-error"><?= htmlspecialchars($error) ?></div>
    <?php endif; ?>

    <div class="page-header">
        <div>
            <h1><?= __('auth_account_title') ?></h1>
            <div class="circuit-meta" style="margin-top: 0.5rem;">
                <span><?= htmlspecialchars($instructor['email']) ?></span>
                <?php if ($instructor['email_verified']): ?>
                <span class="badge badge-success">✓</span>
                <?php else: ?>
                <span class="badge badge-pending"><a href="?page=verify&resend=1"><?= __('auth_verify_resend') ?></a></span>
                <?php endif; ?>
            </div>
        </div>
        <div class="header-actions">
            <a href="?page=logout" class="btn btn-secondary btn-sm"><?= __('nav_logout') ?></a>
        </div>
    </div>

    <div class="tabs">
        <a href="?page=account&tab=profile" class="tab <?= $tab === 'profile' ? 'active' : '' ?>">👤 <?= __('auth_profile') ?></a>
        <a href="?page=account&tab=password" class="tab <?= $tab === 'password' ? 'active' : '' ?>">🔒 <?= __('auth_change_password') ?></a>
        <a href="?page=account&tab=api" class="tab <?= $tab === 'api' ? 'active' : '' ?>">🔑 <?= __('api_title') ?></a>
    </div>

    <div class="account-panel">
    <?php if ($tab === 'profile'): ?>
    <div class="create-section">
        <h2><?= __('auth_profile') ?></h2>
        <form method="POST" action="?page=account">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="update_profile">

            <div class="form-row">
                <div class="form-group">
                    <label for="first_name"><?= __('auth_first_name') ?> *</label>
                    <input type="text" id="first_name" name="first_name" required value="<?= htmlspecialchars($instructor['first_name']) ?>">
                </div>
                <div class="form-group">
                    <label for="last_name"><?= __('auth_last_name') ?> *</label>
                    <input type="text" id="last_name" name="last_name" required value="<?= htmlspecialchars($instructor['last_name']) ?>">
                </div>
            </div>

            <div class="form-group">
                <label for="school_name"><?= __('auth_school_name') ?></label>
                <input type="text" id="school_name" name="school_name" value="<?= htmlspecialchars((string)$instructor['school_name']) ?>">
            </div>

            <div class="form-row">
                <div class="form-group">
                    <label for="city"><?= __('auth_city') ?></label>
                    <input type="text" id="city" name="city" value="<?= htmlspecialchars((string)$instructor['city']) ?>">
                </div>
                <div class="form-group">
                    <label for="phone"><?= __('auth_phone') ?></label>
                    <input type="tel" id="phone" name="phone" value="<?= htmlspecialchars((string)$instructor['phone']) ?>">
                </div>
            </div>

            <div class="form-group">
                <label for="bio">Bio <small>(<?= __('common_optional') ?>)</small></label>
                <textarea id="bio" name="bio" rows="3"><?= htmlspecialchars((string)$instructor['bio']) ?></textarea>
            </div>

            <button type="submit" class="btn btn-primary"><?= __('common_save') ?></button>
        </form>
    </div>

    <?php endif; ?>

    <?php if ($tab === 'password'): ?>
    <div class="create-section">
        <h2><?= __('auth_change_password') ?></h2>
        <form method="POST" action="?page=account">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="change_password">

            <div class="form-group">
                <label for="current_password"><?= __('auth_current_password') ?></label>
                <input type="password" id="current_password" name="current_password" required>
            </div>

            <div class="form-group">
                <label for="new_password"><?= __('auth_new_password') ?></label>
                <input type="password" id="new_password" name="new_password" required minlength="8">
                <small class="form-hint"><?= __('auth_password_hint') ?></small>
            </div>

            <div class="form-group">
                <label for="password_confirm"><?= __('auth_password_confirm') ?></label>
                <input type="password" id="password_confirm" name="password_confirm" required minlength="8">
            </div>

            <button type="submit" class="btn btn-primary"><?= __('auth_change_password') ?></button>
        </form>
    </div>
    <?php endif; ?>

    <?php /* LEGACY (school mission) counters, no longer meaningful on the account page:
        <div class="stats" style="margin-top: 2rem;">
            <div class="stat-card">
                <div class="number"><?= $stats['classes'] ?></div>
                <div class="label"><?= __('dash_active_classes') ?></div>
            </div>
            <div class="stat-card">
                <div class="number"><?= $stats['students'] ?></div>
                <div class="label"><?= __('dash_total_students') ?></div>
            </div>
        </div>
    */ ?>

    <?php if ($tab === 'api'): ?>
    <section class="create-section" id="api">
        <div class="section-header">
            <h2>🔑 <?= __('api_title') ?></h2>
            <form method="POST" action="?page=account">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="api_toggle">
                <input type="hidden" name="enabled" value="<?= apiEnabledFor($instructor) ? '' : '1' ?>">
                <button type="submit" class="tour-avail <?= apiEnabledFor($instructor) ? 'on' : 'off' ?>">
                    <?= apiEnabledFor($instructor) ? '✓ ' . __('api_on') : '✕ ' . __('api_off') ?>
                </button>
            </form>
        </div>
        <p class="tour-muted"><?= __('api_desc') ?></p>

        <?php if ($newApiKey): ?>
        <div class="alert alert-warning api-new-key">
            <strong><?= __('api_key_created') ?></strong>
            <code id="new-api-key"><?= htmlspecialchars($newApiKey) ?></code>
            <button type="button" class="btn btn-secondary btn-sm" onclick="navigator.clipboard.writeText(document.getElementById('new-api-key').textContent)"><?= __('api_copy') ?></button>
        </div>
        <?php endif; ?>

        <?php if (!apiEnabledFor($instructor)): ?>
        <p class="tour-muted"><?= __('api_off_note') ?></p>
        <?php endif; ?>

        <?php if (!empty($apiKeys)): ?>
        <div class="table-container">
            <table class="tour-table">
                <thead>
                    <tr>
                        <th><?= __('api_key_name') ?></th>
                        <th><?= __('api_key') ?></th>
                        <th><?= __('api_created') ?></th>
                        <th><?= __('api_last_used') ?></th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($apiKeys as $k): ?>
                    <tr>
                        <td><strong><?= htmlspecialchars($k['name']) ?></strong></td>
                        <td><code><?= htmlspecialchars($k['key_prefix']) ?>…</code></td>
                        <td><?= htmlspecialchars((string)$k['created_at']) ?></td>
                        <td><?= $k['last_used_at'] ? htmlspecialchars($k['last_used_at']) : '—' ?></td>
                        <td>
                            <form method="POST" action="?page=account" onsubmit="return confirm('<?= htmlspecialchars(__('api_revoke_confirm'), ENT_QUOTES) ?>');">
                                <?= csrfField() ?>
                                <input type="hidden" name="action" value="api_revoke_key">
                                <input type="hidden" name="key_id" value="<?= (int)$k['id'] ?>">
                                <button type="submit" class="btn btn-secondary btn-sm"><?= __('api_revoke') ?></button>
                            </form>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>

        <form method="POST" action="?page=account" class="api-create-form">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="api_create_key">
            <div class="form-group">
                <label for="api_key_name"><?= __('api_key_name') ?></label>
                <input type="text" id="api_key_name" name="name" maxlength="100" placeholder="<?= htmlspecialchars(__('api_key_name_ph')) ?>">
            </div>
            <button type="submit" class="btn btn-primary"><?= __('api_create') ?></button>
        </form>

        <p class="tour-muted tour-note"><?= __('api_usage') ?><br><code>curl -H "X-Api-Key: oe_…" "<?= htmlspecialchars(BASE_URL) ?>/?page=api_v1&amp;action=tournaments"</code></p>
    </section>
    <?php endif; ?>
    </div>

</div>
