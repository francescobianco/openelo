<?php
/**
 * Tournament Platform - Public listing of tournaments
 */

require_once SRC_PATH . '/tournament_view.php';

$filter = $_GET['status'] ?? '';
if (!in_array($filter, ['', 'running', 'registration', 'finished'], true)) {
    $filter = '';
}
$tournaments = getPublicTournaments(100, $filter !== '' ? $filter : null);
?>

<div class="container">
    <div class="page-header">
        <h1><?= __('tour_public_title') ?></h1>
    </div>

    <div class="tabs">
        <a href="?page=explore" class="tab <?= $filter === '' ? 'active' : '' ?>"><?= __('nav_tournaments') ?></a>
        <a href="?page=explore&status=running" class="tab <?= $filter === 'running' ? 'active' : '' ?>"><?= __('tour_status_running') ?></a>
        <a href="?page=explore&status=registration" class="tab <?= $filter === 'registration' ? 'active' : '' ?>"><?= __('tour_status_registration') ?></a>
        <a href="?page=explore&status=finished" class="tab <?= $filter === 'finished' ? 'active' : '' ?>"><?= __('tour_status_finished') ?></a>
    </div>

    <?php if (empty($tournaments)): ?>
    <div class="empty-state">
        <div class="feature-icon">🏆</div>
        <p><?= __('tour_public_none') ?></p>
        <a href="?page=register" class="btn btn-primary"><?= __('tour_hero_cta') ?></a>
    </div>
    <?php else: ?>
    <div class="circuits-grid tour-grid">
        <?php foreach ($tournaments as $t): ?>
        <?= tournamentCard($t) ?>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>
</div>
