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
// 'player' = a player's report card (hidden tab, opened from the standings)
if (!in_array($tab, ['standings', 'pairings', 'players', 'player'], true)) $tab = 'standings';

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

    <?php // Round status bar and description: hidden from the public page (kept in code) ?>
    <?php if (false && $tab !== 'player' && $last && $tournament['status'] === 'running'): ?>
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

    <?php if (false && $tab !== 'player' && !empty($tournament['description'])): ?>
    <div class="card"><p><?= nl2br(htmlspecialchars($tournament['description'])) ?></p></div>
    <?php endif; ?>

    <div class="tabs">
        <a href="<?= $base ?>&tab=standings" class="tab <?= in_array($tab, ['standings', 'player'], true) ? 'active' : '' ?>"><?= __('tour_tab_standings') ?></a>
        <a href="<?= $base ?>&tab=pairings" class="tab <?= $tab === 'pairings' ? 'active' : '' ?>"><?= __('tour_tab_pairings') ?></a>
        <a href="<?= $base ?>&tab=players" class="tab <?= $tab === 'players' ? 'active' : '' ?>"><?= __('tour_tab_players') ?> (<?= count($active) ?>)</a>
    </div>

    <?php if ($tab === 'standings'): ?>
        <?php if (empty($rounds)): ?>
        <p class="empty-state"><?= __('tour_standings_none') ?></p>
        <?php else: ?>
        <?= standingsTable(computeStandings($tournamentId, $tournament['system']), $tournament, [], [], [], $base . '&tab=player&player=') ?>
        <?php endif; ?>
    <?php endif; ?>

    <?php if ($tab === 'player'):
        // ── Player report card: every game of one player in this tournament ──
        $standings = computeStandings($tournamentId, $tournament['system']);
        $byId = [];
        foreach ($standings as $row) $byId[(int)$row['id']] = $row;
        $pid = (int)($_GET['player'] ?? 0);
        $me  = $byId[$pid] ?? null;
    ?>
        <p><a href="<?= $base ?>&tab=standings" class="tour-back">← <?= __('tour_tab_standings') ?></a></p>
        <?php if (!$me): ?>
        <p class="empty-state"><?= __('error_not_found') ?></p>
        <?php else:
            $isDynamic = $tournament['system'] === 'dynamic';
            $counted   = max(1, (int)($tournament['counted_results'] ?? 4));
            $absences  = getAllAbsences($tournamentId)[$pid] ?? [];
            $grid      = playerRoundGrid($tournamentId)[$pid] ?? [];
            // games in round order, with an index to flag the best N (dynamic)
            $games = [];
            foreach ($grid as $rn => $cells) foreach ($cells as $cell) $games[] = $cell + ['round' => (int)$rn];
            // The games that make up BEST (chosen by computeStandings), keyed round:opponent
            $countedIdx = [];
            if ($isDynamic) {
                $chosenKeys = [];
                foreach ($me['best_games'] as $bg) $chosenKeys[$bg['round'] . ':' . $bg['opp']] = true;
                foreach ($games as $i => $g) {
                    if ($g['opp'] !== null && isset($chosenKeys[$g['round'] . ':' . $g['opp']])) $countedIdx[$i] = true;
                }
            }
            $mainPoints = $isDynamic ? (float)$me['best'] : (float)$me['points'];
        ?>
        <div class="card tour-report">
            <div class="tour-report-head">
                <span class="tour-rank tour-report-rank"><?= (int)$me['rank'] ?></span>
                <div>
                    <h2><?= htmlspecialchars(playerName($me)) ?></h2>
                    <div class="tour-muted">
                        <?= $me['rating'] ? __('tour_player_rating') . ' ' . (int)$me['rating'] : '' ?>
                        <?= !empty($me['club']) ? ($me['rating'] ? ' · ' : '') . htmlspecialchars($me['club']) : '' ?>
                        <?= !empty($me['online_handle']) ? ' · @' . htmlspecialchars($me['online_handle']) : '' ?>
                    </div>
                </div>
                <div class="tour-report-points">
                    <strong><?= formatPoints($mainPoints) ?></strong>
                    <span class="tour-muted"><?= $isDynamic ? sprintf(__('tour_best_n'), $counted) : __('tour_points') ?></span>
                </div>
            </div>

            <div class="tour-report-stats">
                <span><strong><?= count($me['scores']) ?></strong> <?= __('tour_report_games') ?></span>
                <span><strong><?= (int)$me['wins'] ?></strong> <?= __('tour_report_wins') ?></span>
                <span><strong><?= (int)$me['draws'] ?></strong> <?= mb_strtolower(__('tour_draws')) ?></span>
                <span><strong><?= (int)$me['losses'] ?></strong> <?= mb_strtolower(__('tour_losses')) ?></span>
                <?php if ($isDynamic): ?>
                <span><?= __('tour_total') ?> <strong><?= formatPoints((float)$me['points']) ?></strong></span>
                <?php endif; ?>
            </div>

            <?php if ($isDynamic && !empty($me['best_games'])):
                // How BEST and the tie-breaks are made up, game by game
                $bg = $me['best_games'];
                $running = 0.0; $steps = [];
                foreach ($bg as $g) { $running += $g['score']; $steps[] = formatPoints($running); }
            ?>
            <div class="tour-breakdown">
                <div class="tour-breakdown-row">
                    <span class="tour-breakdown-label">★ <?= __('tour_best_col') ?></span>
                    <span class="tour-breakdown-calc">
                        <?php foreach ($bg as $i => $g): ?><?= $i ? ' + ' : '' ?><span title="<?= __('tour_round') ?> <?= $g['round'] ?> · <?= htmlspecialchars(playerName($byId[$g['opp']])) ?>"><?= formatPoints($g['score']) ?></span><?php endforeach; ?>
                        = <strong><?= formatPoints((float)$me['best']) ?></strong>
                    </span>
                    <span class="tour-muted tour-breakdown-hint"><?= __('tour_round') ?> <?= implode(', ', array_map(fn($g) => $g['round'], $bg)) ?></span>
                </div>
                <div class="tour-breakdown-row">
                    <span class="tour-breakdown-label"><?= __('tour_buchholz') ?></span>
                    <span class="tour-breakdown-calc">
                        <?php foreach ($bg as $i => $g): ?><?= $i ? ' + ' : '' ?><span title="<?= htmlspecialchars(playerName($byId[$g['opp']])) ?>"><?= formatPoints($g['opp_best']) ?></span><?php endforeach; ?>
                        = <strong><?= formatPoints((float)$me['bu_best']) ?></strong>
                    </span>
                    <span class="tour-muted tour-breakdown-hint"><?= __('tour_bu_best_title') ?></span>
                </div>
                <div class="tour-breakdown-row">
                    <span class="tour-breakdown-label"><?= __('tour_progressive') ?></span>
                    <span class="tour-breakdown-calc"><?= implode(' + ', $steps) ?> = <strong><?= formatPoints((float)$me['progressive']) ?></strong></span>
                    <span class="tour-muted tour-breakdown-hint"><?= __('tour_progressive_title') ?></span>
                </div>
            </div>
            <?php endif; ?>

            <?php if (empty($games) && empty($absences)): ?>
            <p class="empty-state"><?= __('tour_report_no_games') ?></p>
            <?php else: ?>
            <div class="table-container">
                <table class="tour-table">
                    <thead>
                        <tr>
                            <th><?= __('tour_round') ?></th>
                            <th><?= __('tour_colour') ?></th>
                            <th><?= __('tour_opponent') ?></th>
                            <th class="num"><?= __('tour_player_rating') ?></th>
                            <?php if ($isDynamic): ?><th class="num" title="<?= htmlspecialchars(__('tour_opp_best_title')) ?>"><?= __('tour_best_col') ?></th><?php endif; ?>
                            <th class="center"><?= __('tour_result') ?></th>
                            <th class="num"><?= __('tour_points') ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php
                        // merge games and absences in round order
                        $lines = [];
                        foreach ($games as $i => $g) $lines[] = ['round' => $g['round'], 'i' => $i, 'g' => $g];
                        foreach ($absences as $rn => $_) if (empty($grid[$rn])) $lines[] = ['round' => (int)$rn, 'i' => null, 'g' => null];
                        usort($lines, fn($a, $b) => $a['round'] <=> $b['round']);
                        foreach ($lines as $line): $g = $line['g']; ?>
                        <?php if ($g === null): ?>
                        <tr class="tour-report-absent">
                            <td><?= $line['round'] ?></td>
                            <td colspan="<?= $isDynamic ? 6 : 5 ?>" class="tour-muted"><?= __('tour_absent') ?></td>
                        </tr>
                        <?php elseif ($g['opp'] === null): ?>
                        <tr>
                            <td><?= $line['round'] ?></td>
                            <td></td>
                            <td class="tour-muted"><?= __('tour_bye') ?></td>
                            <td></td><td></td><?php if ($isDynamic): ?><td></td><?php endif; ?>
                            <td class="num"><?= $g['score'] !== null ? formatPoints((float)$g['score']) : '' ?></td>
                        </tr>
                        <?php else: $opp = $byId[$g['opp']] ?? null;
                            $outcome = $g['score'] === null ? 'pending' : ($g['score'] == 1 ? 'win' : ($g['score'] == 0.5 ? 'draw' : 'loss')); ?>
                        <?php $isDouble = count($grid[$line['round']] ?? []) > 1; // two games in this round (triangle) ?>
                        <tr class="<?= isset($countedIdx[$line['i']]) ? 'tour-report-counted' : '' ?><?= $isDouble ? ' tour-double-row' : '' ?>"<?= $isDouble ? ' title="' . htmlspecialchars(__('tour_double_title')) . '"' : '' ?>>
                            <td><?= $line['round'] ?><?= $isDouble ? ' <span class="tour-double-tag">×2</span>' : '' ?></td>
                            <td><span class="tour-colour tour-colour-<?= $g['colour'] === 'W' ? 'w' : 'b' ?>" title="<?= $g['colour'] === 'W' ? __('tour_white') : __('tour_black') ?>"></span></td>
                            <td>
                                <?php if ($opp): ?>
                                <a href="<?= $base ?>&tab=player&player=<?= (int)$opp['id'] ?>" class="tour-player-link"><?= htmlspecialchars(playerName($opp)) ?></a>
                                <small class="tour-muted">· <?= (int)$opp['rank'] ?>°</small>
                                <?php endif; ?>
                            </td>
                            <td class="num"><?= $opp && $opp['rating'] ? (int)$opp['rating'] : '' ?></td>
                            <?php if ($isDynamic): ?><td class="num"><?= $opp ? formatPoints((float)$opp['best']) : '' ?></td><?php endif; ?>
                            <td class="center"><span class="tour-outcome tour-outcome-<?= $outcome ?>"><?= $g['result'] === null ? __('tour_to_play') : htmlspecialchars(tournamentResults()[$g['result']] ?? $g['result']) ?></span></td>
                            <td class="num"><?= $g['score'] !== null ? formatPoints((float)$g['score']) : '' ?><?= isset($countedIdx[$line['i']]) ? ' <span class="tour-counted-mark" title="' . htmlspecialchars(sprintf(__('tour_best_n_title'), $counted)) . '">★</span>' : '' ?></td>
                        </tr>
                        <?php endif; ?>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php if ($countedIdx): ?>
            <p class="tour-muted tour-note">★ <?= sprintf(__('tour_best_rule'), $counted) ?></p>
            <?php endif; ?>
            <?php endif; ?>
        </div>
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
            $doubles  = doubleRoundPlayers($pairings); // triangle: highlighted rows, player in bold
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
                    <?php
                        $wDouble = isset($doubles[(int)$g['white_player_id']]);
                        $bDouble = $g['black_player_id'] !== null && isset($doubles[(int)$g['black_player_id']]);
                    ?>
                    <tr class="<?= $wDouble || $bDouble ? 'tour-double-row ' : '' ?><?= $g['result'] === null ? 'tour-pending' : '' ?>">
                        <td><?= $g['black_player_id'] === null ? '' : (int)$g['board'] ?></td>
                        <td<?= $wDouble ? ' class="tour-double-player" title="' . htmlspecialchars(__('tour_double_title')) . '"' : '' ?>><?= pairingPlayerCell($g, 'white') ?></td>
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
                        <td<?= $bDouble ? ' class="tour-double-player" title="' . htmlspecialchars(__('tour_double_title')) . '"' : '' ?>><?= pairingPlayerCell($g, 'black') ?></td>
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
