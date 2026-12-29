<?php
/**
 * Tournament Platform - Landing page
 *
 * Mission (December 2026): OpenELO is a tournament management and tournament
 * direction system. Anyone creates an account, creates tournaments, registers
 * players, launches rounds; standings and pairings are public. The flagship
 * format is the asynchronous tournament, one round per week.
 *
 * End of December 2026: the landing tells the asynchronous dynamic tournament
 * (monthly rounds, open entries, triangle instead of byes, best-N standings).
 * The previous copy (weekly rounds) is still in lang.php under the tour_* keys.
 *
 * Previous landing pages are preserved and still reachable:
 *  - chess school platform (Aug 2026): src/pages/home_school.php (?page=home_school)
 *  - decentralized Elo rating system:  src/pages/home_rating.php (?page=home_rating)
 */

require_once SRC_PATH . '/auth.php';
require_once SRC_PATH . '/tournament_view.php';

// Logged-in organizers go straight to their dashboard
if (isLoggedIn()) {
    header('Location: ?page=dashboard');
    exit;
}

$publicTournaments = getPublicTournaments(6);
?>

<section class="hero">
    <span class="hero-piece hero-piece-1" aria-hidden="true">♞</span>
    <span class="hero-piece hero-piece-2" aria-hidden="true">♜</span>
    <span class="hero-piece hero-piece-3" aria-hidden="true">♟</span>
    <span class="hero-piece hero-piece-4" aria-hidden="true">♛</span>
    <h1><?= __('dyn_hero_title') ?></h1>
    <p><?= __('dyn_hero_subtitle') ?></p>
    <div class="hero-buttons">
        <a href="?page=register" class="btn btn-primary"><?= __('tour_hero_cta') ?></a>
        <a href="?page=login" class="btn btn-secondary"><?= __('tour_hero_secondary') ?></a>
    </div>
</section>

<section class="features">
    <h2><?= __('dyn_features_title') ?></h2>
    <div class="features-grid">
        <div class="feature-card">
            <div class="feature-icon">📅</div>
            <h3><?= __('dyn_feature_1_title') ?></h3>
            <p><?= __('dyn_feature_1_desc') ?></p>
        </div>
        <div class="feature-card">
            <div class="feature-icon">♞</div>
            <h3><?= __('dyn_feature_2_title') ?></h3>
            <p><?= __('dyn_feature_2_desc') ?></p>
        </div>
        <div class="feature-card">
            <div class="feature-icon">△</div>
            <h3><?= __('dyn_feature_3_title') ?></h3>
            <p><?= __('dyn_feature_3_desc') ?></p>
        </div>
        <div class="feature-card">
            <div class="feature-icon">🏆</div>
            <h3><?= __('dyn_feature_4_title') ?></h3>
            <p><?= __('dyn_feature_4_desc') ?></p>
        </div>
    </div>
</section>

<section class="how-it-works">
    <h2><?= __('tour_how_it_works') ?></h2>
    <div class="steps">
        <?php for ($i = 1; $i <= 4; $i++): ?>
        <div class="step">
            <div class="step-number"><?= $i ?></div>
            <span><?= __('dyn_step_' . $i) ?></span>
        </div>
        <?php endfor; ?>
    </div>
</section>

<section class="circuits-section container">
    <div class="section-header">
        <h2><?= __('tour_public_title') ?></h2>
        <?php if (!empty($publicTournaments)): ?>
        <a href="?page=explore" class="btn btn-secondary"><?= __('nav_public_tournaments') ?></a>
        <?php endif; ?>
    </div>
    <?php if (empty($publicTournaments)): ?>
    <p class="empty-state"><?= __('tour_public_none') ?></p>
    <?php else: ?>
    <div class="circuits-grid tour-grid">
        <?php foreach ($publicTournaments as $t): ?>
        <?= tournamentCard($t) ?>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>
</section>

<section class="cta-final">
    <h2><?= __('dyn_cta_title') ?></h2>
    <div class="hero-buttons">
        <a href="?page=register" class="btn btn-primary"><?= __('tour_hero_cta') ?></a>
    </div>
</section>
