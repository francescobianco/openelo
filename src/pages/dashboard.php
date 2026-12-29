<?php
/**
 * Tournament Platform - Organizer dashboard
 *
 * Counters, quick actions and the organizer's tournaments.
 * The previous (chess school) dashboard lives on in dashboard_school.php.
 */

require_once SRC_PATH . '/auth.php';
require_once SRC_PATH . '/tournament_view.php';
require_once SRC_PATH . '/utils.php';

$organizer   = requireInstructor();
$organizerId = (int)$organizer['id'];

$stats       = getOrganizerStats($organizerId);
$tournaments = array_merge(getOrganizerTournaments($organizerId), getAdministeredTournaments($organizerId));
$invites     = getPendingInvitesFor($organizer);
$flash       = getFlash();
?>

<div class="container">
    <?php if ($flash): ?>
    <div class="alert alert-<?= htmlspecialchars($flash['type']) ?>"><?= htmlspecialchars($flash['message']) ?></div>
    <?php endif; ?>

    <?php if (!$organizer['email_verified']): ?>
    <div class="alert alert-warning">
        <?= __('auth_verify_banner') ?>
        <a href="?page=verify&resend=1"><?= __('auth_verify_resend') ?></a>
    </div>
    <?php endif; ?>

    <div class="page-header">
        <div>
            <h1><?= __('dash_welcome') ?>, <?= htmlspecialchars($organizer['first_name']) ?></h1>
            <?php if (!empty($organizer['school_name'])): ?>
            <div class="circuit-meta" style="margin-top: 0.5rem;">
                <span><?= htmlspecialchars($organizer['school_name']) ?></span>
            </div>
            <?php endif; ?>
        </div>
        <div class="header-actions">
            <a href="?page=tournaments&action=new" class="btn btn-primary"><?= __('tour_new') ?></a>
        </div>
    </div>

    <?php foreach ($invites as $inv): ?>
    <div class="tour-next card">
        <div>
            <strong>🛡 <?= sprintf(__('tadm_invite_banner'), htmlspecialchars(trim($inv['inviter_first_name'] . ' ' . $inv['inviter_last_name'])), htmlspecialchars($inv['tournament_name'])) ?></strong>
            <div class="tour-muted"><?= __('tadm_desc') ?></div>
        </div>
        <form method="POST" action="?page=admin_invite">
            <?= csrfField() ?>
            <input type="hidden" name="token" value="<?= htmlspecialchars($inv['token']) ?>">
            <button type="submit" class="btn btn-primary"><?= __('tadm_accept') ?></button>
        </form>
    </div>
    <?php endforeach; ?>

    <section class="stats">
        <div class="stat-card">
            <div class="number"><?= $stats['running'] ?></div>
            <div class="label"><?= __('tour_dash_running') ?></div>
        </div>
        <a href="?page=tournaments" class="stat-card" style="text-decoration: none;">
            <div class="number"><?= $stats['total'] ?></div>
            <div class="label"><?= __('tour_dash_total') ?></div>
        </a>
        <div class="stat-card">
            <div class="number"><?= $stats['players'] ?></div>
            <div class="label"><?= __('tour_dash_players') ?></div>
        </div>
        <div class="stat-card">
            <div class="number"><?= $stats['pending'] ?></div>
            <div class="label"><?= __('tour_dash_pending') ?></div>
        </div>
    </section>

    <?php if (empty($tournaments)): ?>
    <div class="empty-state">
        <div class="feature-icon">🏆</div>
        <h2><?= __('tour_dash_empty_title') ?></h2>
        <p><?= __('tour_dash_empty_desc') ?></p>
        <a href="?page=tournaments&action=new" class="btn btn-primary"><?= __('tour_create') ?></a>
    </div>
    <?php else: ?>
    <section class="circuits-section">
        <div class="section-header">
            <h2><?= __('tour_list_title') ?></h2>
            <a href="?page=tournaments" class="btn btn-secondary"><?= __('nav_tournaments') ?></a>
        </div>
        <div class="circuits-grid tour-grid">
            <?php foreach (array_slice($tournaments, 0, 6) as $t): ?>
            <?= tournamentCard($t, true) ?>
            <?php endforeach; ?>
        </div>
    </section>
    <?php endif; ?>
</div>
