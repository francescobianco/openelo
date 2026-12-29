<?php
/**
 * Tournament Platform - My tournaments + create
 *
 * ?page=tournaments              → list
 * ?page=tournaments&action=new   → create form
 */

require_once SRC_PATH . '/auth.php';
require_once SRC_PATH . '/tournament_view.php';
require_once SRC_PATH . '/utils.php';

$organizer   = requireInstructor();
$organizerId = (int)$organizer['id'];

$showForm = ($_GET['action'] ?? '') === 'new';
$error    = null;
$form     = tournamentFormDefaults();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'create_tournament') {
    $showForm = true;
    try {
        checkCsrf();
        $form = tournamentFormFromPost($_POST);

        $db = Database::get();
        $stmt = $db->prepare("
            INSERT INTO tournaments (organizer_id, name, description, location, mode, online_platform, system,
                rounds_planned, round_days, time_control, start_date, status, is_public, counted_results, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'registration', ?, ?, CURRENT_TIMESTAMP)
        ");
        $stmt->execute([
            $organizerId,
            $form['name'],
            $form['description'] ?: null,
            $form['location'] ?: null,
            $form['mode'],
            $form['online_platform'] ?: null,
            $form['system'],
            (int)$form['rounds_planned'],
            (int)$form['round_days'],
            $form['time_control'] ?: null,
            $form['start_date'] ?: null,
            (int)$form['is_public'],
            (int)$form['counted_results'],
        ]);
        $tournamentId = (int)$db->lastInsertId();

        setFlash('success', __('tour_created'));
        header('Location: ?page=tournament_manage&id=' . $tournamentId . '&tab=players');
        exit;
    } catch (Exception $e) {
        // Keep what the user typed
        foreach ($form as $key => $_) {
            if (isset($_POST[$key])) $form[$key] = trim((string)$_POST[$key]);
        }
        $error = $e->getMessage();
    }
}

$tournaments = array_merge(getOrganizerTournaments($organizerId), getAdministeredTournaments($organizerId));
$flash       = getFlash();
?>

<div class="container">
    <?php if ($flash): ?>
    <div class="alert alert-<?= htmlspecialchars($flash['type']) ?>"><?= htmlspecialchars($flash['message']) ?></div>
    <?php endif; ?>

    <div class="page-header">
        <h1><?= __('tour_list_title') ?></h1>
        <div class="header-actions">
            <?php if (!$showForm): ?>
            <a href="?page=tournaments&action=new" class="btn btn-primary"><?= __('tour_new') ?></a>
            <?php else: ?>
            <a href="?page=tournaments" class="btn btn-secondary"><?= __('common_cancel') ?></a>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($showForm): ?>
    <div class="create-section">
        <h2><?= __('tour_create') ?></h2>
        <?php if ($error): ?>
        <div class="alert alert-error"><?= htmlspecialchars($error) ?></div>
        <?php endif; ?>
        <form method="POST" action="?page=tournaments">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="create_tournament">
            <?= tournamentFormFields($form) ?>
            <button type="submit" class="btn btn-primary"><?= __('tour_create') ?></button>
        </form>
    </div>
    <?php endif; ?>

    <?php if (empty($tournaments)): ?>
        <?php if (!$showForm): ?>
        <div class="empty-state">
            <div class="feature-icon">🏆</div>
            <p><?= __('tour_none') ?></p>
            <a href="?page=tournaments&action=new" class="btn btn-primary"><?= __('tour_create') ?></a>
        </div>
        <?php endif; ?>
    <?php else: ?>
    <div class="circuits-grid">
        <?php foreach ($tournaments as $t): ?>
        <?= tournamentCard($t, true) ?>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>
</div>
