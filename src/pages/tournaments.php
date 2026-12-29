<?php
/**
 * Tournament Platform - My tournaments + create
 *
 * ?page=tournaments              → list
 * ?page=tournaments&action=new   → create form
 * ?page=tournaments&view=archive → archived tournaments (restore / delete for good)
 */

require_once SRC_PATH . '/auth.php';
require_once SRC_PATH . '/tournament_view.php';
require_once SRC_PATH . '/utils.php';

$organizer   = requireInstructor();
$organizerId = (int)$organizer['id'];

$showForm = ($_GET['action'] ?? '') === 'new';
$view     = ($_GET['view'] ?? '') === 'archive' ? 'archive' : 'active';

// Archive actions (owner only, enforced by the domain functions)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['action'] ?? '', ['restore_tournament', 'delete_tournament'], true)) {
    try {
        checkCsrf();
        $t = getManagedTournament((int)($_POST['tournament_id'] ?? 0), $organizerId);
        if (!$t) throw new Exception(__('error_not_found'));
        if ($_POST['action'] === 'restore_tournament') {
            restoreTournament($t);
            setFlash('success', __('tour_restored_msg'));
        } else {
            setFlash('success', deleteTournament($t) === 'archived' ? __('tour_archived_msg') : __('tour_deleted_final'));
        }
    } catch (Exception $e) {
        setFlash('error', $e->getMessage());
    }
    header('Location: ?page=tournaments&view=archive');
    exit;
}
$error    = null;
$form     = tournamentFormDefaults();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'create_tournament') {
    $showForm = true;
    try {
        checkCsrf();
        $form = tournamentFormFromPost($_POST);

        $tournamentId = createTournament($organizerId, $form);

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
$archived    = getArchivedTournaments($organizerId);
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

    <?php if (!$showForm): ?>
    <div class="tabs">
        <a href="?page=tournaments" class="tab <?= $view === 'active' ? 'active' : '' ?>"><?= __('tour_tab_active') ?> (<?= count($tournaments) ?>)</a>
        <a href="?page=tournaments&view=archive" class="tab <?= $view === 'archive' ? 'active' : '' ?>">🗄 <?= __('tour_archive') ?> (<?= count($archived) ?>)</a>
    </div>
    <?php endif; ?>

    <?php if (!$showForm && $view === 'archive'): ?>
    <p class="tour-muted"><?= __('tour_archive_desc') ?></p>
    <?php if (empty($archived)): ?>
    <p class="empty-state"><?= __('tour_archive_none') ?></p>
    <?php else: ?>
    <div class="circuits-grid tour-grid">
        <?php foreach ($archived as $t): $t['role'] = 'owner'; ?>
        <div class="tour-archived-card">
            <?= tournamentCard($t, true) ?>
            <div class="tour-archived-actions">
                <span class="tour-muted"><?= __('tour_archived_on') ?> <?= tournamentDate($t['archived_at']) ?></span>
                <form method="POST" action="?page=tournaments&view=archive" style="display:inline;">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="restore_tournament">
                    <input type="hidden" name="tournament_id" value="<?= (int)$t['id'] ?>">
                    <button type="submit" class="btn btn-secondary btn-sm"><?= __('tour_restore') ?></button>
                </form>
                <form method="POST" action="?page=tournaments&view=archive" style="display:inline;" onsubmit="return confirm('<?= htmlspecialchars(__('tour_delete_final_confirm'), ENT_QUOTES) ?>');">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="delete_tournament">
                    <input type="hidden" name="tournament_id" value="<?= (int)$t['id'] ?>">
                    <button type="submit" class="btn btn-danger btn-sm"><?= __('tour_delete_final') ?></button>
                </form>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>
    <?php endif; ?>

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

    <?php if ($view === 'archive' && !$showForm): ?>
        <?php /* archive view rendered above */ ?>
    <?php elseif (empty($tournaments)): ?>
        <?php if (!$showForm): ?>
        <div class="empty-state">
            <div class="feature-icon">🏆</div>
            <p><?= __('tour_none') ?></p>
            <a href="?page=tournaments&action=new" class="btn btn-primary"><?= __('tour_create') ?></a>
        </div>
        <?php endif; ?>
    <?php else: ?>
    <div class="circuits-grid tour-grid">
        <?php foreach ($tournaments as $t): ?>
        <?= tournamentCard($t, true) ?>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>
</div>
