<?php
/**
 * Tournament Platform - Public tournament page
 *
 * No login needed: standings, pairings round by round, players.
 * Private tournaments (is_public = 0) are visible to their organizer only.
 */

require_once SRC_PATH . '/auth.php';
require_once SRC_PATH . '/tournament_view.php';

$tournamentId = (int)($_GET['id'] ?? 0);
$tournament   = $tournamentId ? getTournament($tournamentId) : null;
// Owner or administrator: can see private tournaments and gets the "Manage" button
$isOwner      = $tournament && tournamentRole($tournament, currentInstructorId()) !== null;

if (!$tournament || !empty($tournament['archived_at']) || (!(int)$tournament['is_public'] && !$isOwner)) {
    http_response_code(404);
    ?>
    <div class="container">
        <div class="empty-state">
            <div class="feature-icon">♟</div>
            <p><?= __('error_not_found') ?></p>
            <a href="?page=explore" class="btn btn-primary"><?= __('nav_public_tournaments') ?></a>
        </div>
    </div>
    <?php
    return;
}

$base   = '?page=tournament&id=' . $tournamentId;
$rounds = getTournamentRounds($tournamentId);
$last   = $rounds ? end($rounds) : null;

$tab = $_GET['tab'] ?? ($last ? 'pairings' : 'players');
if (!in_array($tab, ['standings', 'pairings', 'players'], true)) $tab = 'standings';

$players = getTournamentPlayers($tournamentId);
$active  = array_filter($players, fn($p) => $p['status'] === 'active');
$total   = tournamentTotalRounds($tournament, $tournament['status'] === 'registration'
              ? count($active) : count(array_filter($players, fn($p) => $p['seed'] !== null)));
$modes   = tournamentModes();
$systems = tournamentSystems();
$organizer = trim($tournament['organizer_first_name'] . ' ' . $tournament['organizer_last_name']);
?>

<div class="container">
    <?php if (!(int)$tournament['is_public']): ?>
    <div class="alert alert-warning"><?= __('tour_private_notice') ?></div>
    <?php endif; ?>

    <div class="tour-hero">
        <div>
            <h1><?= htmlspecialchars($tournament['name']) ?> <?= tournamentStatusBadge($tournament['status']) ?></h1>
            <div class="circuit-meta" style="margin-top: 0.5rem;">
                <span><?= htmlspecialchars($systems[$tournament['system']] ?? '') ?></span>
                <span><?= htmlspecialchars($modes[$tournament['mode']] ?? '') ?><?= $tournament['online_platform'] ? ' · ' . htmlspecialchars($tournament['online_platform']) : '' ?></span>
                <?php if ($tournament['time_control']): ?><span>⏱ <?= htmlspecialchars($tournament['time_control']) ?></span><?php endif; ?>
                <?php if ($tournament['location']): ?><span>📍 <?= htmlspecialchars($tournament['location']) ?></span><?php endif; ?>
                <span><?= count($active) ?> <?= __('tour_tab_players') ?></span>
            </div>
            <div class="tour-muted" style="margin-top: 0.5rem;">
                <?= __('tour_organized_by') ?> <strong><?= htmlspecialchars($organizer) ?></strong><?= $tournament['organizer_school'] ? ' · ' . htmlspecialchars($tournament['organizer_school']) : '' ?>
            </div>
        </div>
        <div class="header-actions">
            <?php if ($isOwner): ?>
            <a href="?page=tournament_manage&id=<?= $tournamentId ?>" class="btn btn-primary btn-sm"><?= __('tour_manage') ?></a>
            <?php endif; ?>
            <button type="button" class="btn btn-secondary btn-sm" onclick="shareCurrentPage()"><?= __('tour_share') ?></button>
        </div>
    </div>

    <?php if ($last && $tournament['status'] === 'running'): ?>
    <div class="tour-next card">
        <div>
            <strong><?= __('tour_round') ?> <?= (int)$last['number'] ?><?= $total ? ' ' . __('tour_round_of') . ' ' . $total : ' · ' . __('tour_open_ended') ?></strong>
            <div class="tour-muted"><?= __('tour_play_by') ?> <strong><?= tournamentDate($last['deadline']) ?></strong></div>
        </div>
        <?php if ($total): ?>
        <div class="tour-progress tour-progress-lg">
            <div class="tour-progress-bar" style="width: <?= min(100, (int)round($last['number'] / $total * 100)) ?>%"></div>
        </div>
        <?php elseif ($tournament['system'] === 'dynamic'): ?>
        <div class="tour-muted"><?= sprintf(__('tour_best_n_title'), (int)$tournament['counted_results']) ?> · <?= __('tour_entries_open') ?></div>
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <?php if (!empty($tournament['description'])): ?>
    <div class="card"><p><?= nl2br(htmlspecialchars($tournament['description'])) ?></p></div>
    <?php endif; ?>

    <div class="tabs">
        <a href="<?= $base ?>&tab=standings" class="tab <?= $tab === 'standings' ? 'active' : '' ?>"><?= __('tour_tab_standings') ?></a>
        <a href="<?= $base ?>&tab=pairings" class="tab <?= $tab === 'pairings' ? 'active' : '' ?>"><?= __('tour_tab_pairings') ?></a>
        <a href="<?= $base ?>&tab=players" class="tab <?= $tab === 'players' ? 'active' : '' ?>"><?= __('tour_tab_players') ?> (<?= count($active) ?>)</a>
    </div>

    <?php if ($tab === 'standings'): ?>
        <?php if (empty($rounds)): ?>
        <p class="empty-state"><?= __('tour_standings_none') ?></p>
        <?php else: ?>
        <?= standingsTable(computeStandings($tournamentId, $tournament['system']), $tournament, $rounds, playerRoundGrid($tournamentId), getAllAbsences($tournamentId)) ?>
        <?php endif; ?>
    <?php endif; ?>

    <?php if ($tab === 'pairings'): ?>
        <?php if (empty($rounds)): ?>
        <p class="empty-state"><?= __('tour_rounds_none') ?></p>
        <?php else:
            $selected = (int)($_GET['round'] ?? $last['number']);
            $round = $last;
            foreach ($rounds as $r) if ((int)$r['number'] === $selected) $round = $r;
            $pairings = getRoundPairings((int)$round['id']);
        ?>
        <div class="tour-round-picker">
            <?php foreach ($rounds as $r): ?>
            <a href="<?= $base ?>&tab=pairings&round=<?= (int)$r['number'] ?>"
               class="tour-round-chip <?= (int)$r['id'] === (int)$round['id'] ? 'active' : '' ?> <?= (int)$r['pending_count'] > 0 ? 'pending' : 'done' ?>">
                <?= __('tour_round') ?> <?= (int)$r['number'] ?>
            </a>
            <?php endforeach; ?>
        </div>
        <p class="tour-muted"><?= tournamentDate($round['starts_on']) ?> → <?= __('tour_play_by') ?> <strong><?= tournamentDate($round['deadline']) ?></strong></p>
        <div class="table-container">
            <table class="tour-table tour-pairings">
                <thead>
                    <tr>
                        <th><?= __('tour_board') ?></th>
                        <th><?= __('tour_white') ?></th>
                        <th class="center"><?= __('tour_result') ?></th>
                        <th><?= __('tour_black') ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($pairings as $g): ?>
                    <tr class="<?= $g['result'] === null ? 'tour-pending' : '' ?>">
                        <td><?= $g['black_player_id'] === null ? '' : (int)$g['board'] ?></td>
                        <td><?= pairingPlayerCell($g, 'white') ?></td>
                        <td class="center">
                            <?php if ($g['result'] === null): ?>
                                <span class="tour-muted"><?= __('tour_to_play') ?></span>
                            <?php else: ?>
                                <strong class="tour-score"><?= htmlspecialchars(resultLabel($g['result'])) ?></strong>
                            <?php endif; ?>
                            <?php if (false && !empty($g['game_url'])): // game links not supported for now ?>
                                <br><a href="<?= htmlspecialchars($g['game_url']) ?>" target="_blank" rel="noopener nofollow" class="tour-game-link">♟ <?= __('tour_game_url') ?></a>
                            <?php endif; ?>
                        </td>
                        <td><?= pairingPlayerCell($g, 'black') ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php
            $absentHere = getRoundAbsences($tournamentId, (int)$round['number']);
            $absentNames = [];
            foreach ($players as $p) if (isset($absentHere[(int)$p['id']])) $absentNames[] = playerName($p);
        ?>
        <?php if ($absentNames): ?>
        <p class="tour-muted tour-note"><?= __('tour_absent_this_round') ?>: <?= htmlspecialchars(implode(', ', $absentNames)) ?></p>
        <?php endif; ?>
        <?php endif; ?>
    <?php endif; ?>

    <?php if ($tab === 'players'): ?>
        <?php if (empty($players)): ?>
        <p class="empty-state"><?= __('tour_players_none') ?></p>
        <?php else: ?>
        <div class="table-container">
            <table class="tour-table">
                <thead>
                    <tr>
                        <th><?= __('tour_player_seed') ?></th>
                        <th><?= __('tour_player') ?></th>
                        <th class="num"><?= __('tour_player_rating') ?></th>
                        <th><?= __('tour_player_club') ?></th>
                        <th><?= __('tour_player_handle') ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($players as $i => $p): ?>
                    <tr class="<?= $p['status'] !== 'active' ? 'tour-withdrawn' : '' ?>">
                        <td><?= $p['seed'] !== null ? (int)$p['seed'] : $i + 1 ?></td>
                        <td><strong><?= htmlspecialchars(playerName($p)) ?></strong><?php if ($p['status'] !== 'active'): ?> <small class="tour-muted">(<?= __('tour_withdrawn') ?>)</small><?php endif; ?></td>
                        <td class="num"><?= $p['rating'] ? (int)$p['rating'] : '' ?></td>
                        <td><?= htmlspecialchars((string)$p['club']) ?></td>
                        <td><?= $p['online_handle'] ? '@' . htmlspecialchars($p['online_handle']) : '' ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    <?php endif; ?>
</div>
