<?php
/**
 * Tournament Platform - Accept an invitation to administer a tournament
 *
 * GET  ?page=admin_invite&token=...  → explains the invitation
 * POST token                          → accepts it (logged-in account with the invited email)
 */

require_once SRC_PATH . '/auth.php';
require_once SRC_PATH . '/tournament.php';
require_once SRC_PATH . '/utils.php';

$token = trim((string)($_POST['token'] ?? ($_GET['token'] ?? '')));
$user  = currentInstructor();
$error = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $user) {
    try {
        checkCsrf();
        $tournamentId = acceptTournamentAdminInvite($token, $user);
        setFlash('success', __('tadm_accepted'));
        header('Location: ?page=tournament_manage&id=' . $tournamentId);
        exit;
    } catch (Exception $e) {
        $error = $e->getMessage();
    }
}

$db = Database::get();
$stmt = $db->prepare("
    SELECT a.*, t.name AS tournament_name, i.first_name AS inviter_first_name, i.last_name AS inviter_last_name
    FROM tournament_admins a
    JOIN tournaments t ON t.id = a.tournament_id AND t.deleted_at IS NULL AND t.archived_at IS NULL
    JOIN instructors i ON i.id = a.invited_by
    WHERE a.token = ? AND a.status = 'pending'
");
$stmt->execute([$token]);
$invite = $token !== '' ? $stmt->fetch() : null;

if (!$user && $invite) {
    // Come back here after logging in
    $_SESSION['redirect_after_login'] = '?page=admin_invite&token=' . urlencode($token);
}
?>

<div class="container auth-container">
    <div class="auth-card">
        <?php if (!$invite): ?>
            <h1>🛡 <?= __('tadm_tab') ?></h1>
            <div class="alert alert-error"><?= __('tadm_error_invalid_invite') ?></div>
            <a href="./" class="btn btn-secondary"><?= __('common_back') ?></a>
        <?php else: ?>
            <h1>🛡 <?= htmlspecialchars($invite['tournament_name']) ?></h1>
            <p class="auth-subtitle"><?= sprintf(__('tadm_invite_banner'), htmlspecialchars(trim($invite['inviter_first_name'] . ' ' . $invite['inviter_last_name'])), htmlspecialchars($invite['tournament_name'])) ?></p>
            <p class="tour-muted"><?= __('tadm_desc') ?></p>

            <?php if ($error): ?>
            <div class="alert alert-error"><?= htmlspecialchars($error) ?></div>
            <?php endif; ?>

            <?php if ($user): ?>
            <form method="POST" action="?page=admin_invite">
                <?= csrfField() ?>
                <input type="hidden" name="token" value="<?= htmlspecialchars($token) ?>">
                <button type="submit" class="btn btn-primary"><?= __('tadm_accept') ?></button>
            </form>
            <?php else: ?>
            <p><?= sprintf(__('tadm_login_needed'), '<strong>' . htmlspecialchars($invite['email']) . '</strong>') ?></p>
            <div class="hero-buttons" style="justify-content: flex-start;">
                <a href="?page=login" class="btn btn-primary"><?= __('nav_login') ?></a>
                <a href="?page=register" class="btn btn-secondary"><?= __('nav_register') ?></a>
            </div>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</div>
