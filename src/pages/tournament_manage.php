<?php
/**
 * Tournament Platform - Tournament direction (organizer only)
 *
 * Tabs:
 *   players    register / edit / withdraw players, paste a list, import a school class
 *   rounds     launch rounds, record results and game links, cancel last round, finish
 *   standings  live standings with tie-breaks
 *   settings   edit the tournament, delete it
 */

require_once SRC_PATH . '/auth.php';
require_once SRC_PATH . '/tournament_view.php';
require_once SRC_PATH . '/school.php';
require_once SRC_PATH . '/utils.php';

$organizer   = requireInstructor();
$organizerId = (int)$organizer['id'];

$tournamentId = (int)($_GET['id'] ?? ($_POST['tournament_id'] ?? 0));
$tournament   = $tournamentId ? getOwnedTournament($tournamentId, $organizerId) : null;

if (!$tournament) {
    setFlash('error', __('error_not_found'));
    header('Location: ?page=tournaments');
    exit;
}

$base = '?page=tournament_manage&id=' . $tournamentId;
$tabs = ['players', 'rounds', 'standings', 'settings'];
$tab  = $_GET['tab'] ?? ($tournament['status'] === 'registration' ? 'players' : 'rounds');
if (!in_array($tab, $tabs, true)) $tab = 'players';

$error = null;
$db    = Database::get();

function redirectTo(string $url): void {
    header('Location: ' . $url);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    try {
        checkCsrf();

        switch ($action) {
            // ── Players ────────────────────────────────────────────────
            case 'add_player':
                addTournamentPlayer($tournament, $_POST);
                setFlash('success', __('tour_player_added'));
                redirectTo($base . '&tab=players');

            case 'bulk_add':
                $count = 0;
                foreach (preg_split('/\r\n|\r|\n/', (string)($_POST['list'] ?? '')) as $line) {
                    $line = trim($line);
                    if ($line === '') continue;
                    $parts = array_map('trim', explode(',', $line));
                    $names = preg_split('/\s+/', $parts[0], 2);
                    if (count($names) < 2) continue;
                    addTournamentPlayer($tournament, [
                        'last_name'  => $names[0],
                        'first_name' => $names[1],
                        'rating'     => isset($parts[1]) && ctype_digit($parts[1]) ? $parts[1] : '',
                        'club'       => $parts[2] ?? '',
                    ]);
                    $count++;
                }
                setFlash('success', sprintf(__('tour_bulk_done'), $count));
                redirectTo($base . '&tab=players');

            case 'import_class':
                // Bridge with the (legacy) school area: import a class roster
                $classId = (int)($_POST['class_id'] ?? 0);
                if (!getClass($classId, $organizerId)) {
                    throw new Exception(__('error_not_found'));
                }
                $already = array_filter(array_column(getTournamentPlayers($tournamentId), 'student_id'));
                $count = 0;
                foreach (getClassStudents($classId) as $s) {
                    if (in_array($s['id'], $already)) continue;
                    addTournamentPlayer($tournament, [
                        'first_name' => $s['first_name'], 'last_name' => $s['last_name'],
                        'email' => $s['email'], 'rating' => $s['rating'], 'student_id' => $s['id'],
                    ]);
                    $count++;
                }
                setFlash('success', sprintf(__('tour_import_done'), $count));
                redirectTo($base . '&tab=players');

            case 'update_player':
                updateTournamentPlayer($tournamentId, (int)($_POST['player_id'] ?? 0), $_POST);
                setFlash('success', __('tour_player_updated'));
                redirectTo($base . '&tab=players');

            case 'remove_player':
                $outcome = removeTournamentPlayer($tournamentId, (int)($_POST['player_id'] ?? 0));
                setFlash('success', $outcome === 'deleted' ? __('tour_player_removed') : __('tour_player_withdrawn'));
                redirectTo($base . '&tab=players');

            case 'reinstate_player':
                reinstateTournamentPlayer($tournamentId, (int)($_POST['player_id'] ?? 0));
                setFlash('success', __('tour_player_reinstated'));
                redirectTo($base . '&tab=players');

            // ── Rounds ─────────────────────────────────────────────────
            case 'launch_round':
                $number = launchNextRound($tournament);
                setFlash('success', sprintf(__('tour_round_launched'), $number));
                redirectTo($base . '&tab=rounds&round=' . $number);

            case 'cancel_round':
                cancelLastRound($tournament);
                setFlash('success', __('tour_round_cancelled'));
                redirectTo($base . '&tab=rounds');

            case 'save_results':
                $results = $_POST['result'] ?? [];
                $urls    = $_POST['game_url'] ?? [];
                foreach ($results as $pairingId => $result) {
                    $result = trim((string)$result);
                    setPairingResult(
                        $tournamentId,
                        (int)$pairingId,
                        $result === '' ? null : $result,
                        trim((string)($urls[$pairingId] ?? ''))
                    );
                }
                setFlash('success', __('tour_results_saved'));
                redirectTo($base . '&tab=rounds&round=' . (int)($_POST['round'] ?? 0));

            case 'finish':
                finishTournament($tournament);
                setFlash('success', __('tour_finished_msg'));
                redirectTo($base . '&tab=standings');

            case 'reopen':
                reopenTournament($tournament);
                setFlash('success', __('tour_reopened'));
                redirectTo($base . '&tab=rounds');

            // ── Settings ───────────────────────────────────────────────
            case 'update_tournament':
                $form = tournamentFormFromPost($_POST);
                if ($tournament['status'] !== 'registration') {
                    $form['system'] = $tournament['system']; // locked once started
                }
                $stmt = $db->prepare("
                    UPDATE tournaments SET name = ?, description = ?, location = ?, mode = ?, online_platform = ?,
                        system = ?, rounds_planned = ?, round_days = ?, time_control = ?, start_date = ?, is_public = ?,
                        updated_at = CURRENT_TIMESTAMP
                    WHERE id = ? AND organizer_id = ?
                ");
                $stmt->execute([
                    $form['name'], $form['description'] ?: null, $form['location'] ?: null, $form['mode'],
                    $form['online_platform'] ?: null, $form['system'], (int)$form['rounds_planned'],
                    (int)$form['round_days'], $form['time_control'] ?: null, $form['start_date'] ?: null,
                    (int)$form['is_public'], $tournamentId, $organizerId,
                ]);
                setFlash('success', __('tour_updated'));
                redirectTo($base . '&tab=settings');

            case 'delete_tournament':
                // Soft delete: nothing is ever really removed
                $stmt = $db->prepare("UPDATE tournaments SET deleted_at = CURRENT_TIMESTAMP WHERE id = ? AND organizer_id = ?");
                $stmt->execute([$tournamentId, $organizerId]);
                setFlash('success', __('tour_deleted'));
                redirectTo('?page=tournaments');
        }
    } catch (Exception $e) {
        $error = $e->getMessage();
        $tournament = getOwnedTournament($tournamentId, $organizerId);
    }
}

$players       = getTournamentPlayers($tournamentId);
$activePlayers = array_filter($players, fn($p) => $p['status'] === 'active');
$rounds        = getTournamentRounds($tournamentId);
$lastRound     = $rounds ? end($rounds) : null;
$totalRounds   = tournamentTotalRounds($tournament, $tournament['status'] === 'registration'
                    ? count($activePlayers)
                    : count(array_filter($players, fn($p) => $p['seed'] !== null)));
$canLaunch     = $tournament['status'] !== 'finished'
                    && count($activePlayers) >= 2
                    && (!$lastRound || (int)$lastRound['pending_count'] === 0)
                    && (!$lastRound || (int)$lastRound['number'] < $totalRounds);
$nextNumber    = $lastRound ? (int)$lastRound['number'] + 1 : 1;
$canAddPlayers = $tournament['status'] !== 'finished'
                    && !($tournament['system'] === 'round_robin' && $tournament['status'] === 'running');

$editPlayer = null;
if (!empty($_GET['edit_player'])) {
    $editPlayer = getTournamentPlayer((int)$_GET['edit_player'], $tournamentId);
}

$flash   = getFlash();
$modes   = tournamentModes();
$systems = tournamentSystems();
$publicUrl = '?page=tournament&id=' . $tournamentId;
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
            <h1><?= htmlspecialchars($tournament['name']) ?> <?= tournamentStatusBadge($tournament['status']) ?></h1>
            <div class="circuit-meta" style="margin-top: 0.5rem;">
                <span><?= htmlspecialchars($systems[$tournament['system']] ?? '') ?></span>
                <span><?= htmlspecialchars($modes[$tournament['mode']] ?? '') ?><?= $tournament['online_platform'] ? ' · ' . htmlspecialchars($tournament['online_platform']) : '' ?></span>
                <span><?= count($activePlayers) ?> <?= __('tour_tab_players') ?></span>
                <?php if ($totalRounds > 0): ?>
                <span><?= __('tour_round') ?> <?= $lastRound ? (int)$lastRound['number'] : 0 ?> <?= __('tour_round_of') ?> <?= $totalRounds ?></span>
                <?php endif; ?>
            </div>
        </div>
        <div class="header-actions">
            <a href="?page=tournaments" class="btn btn-secondary btn-sm"><?= __('common_back') ?></a>
            <a href="<?= $publicUrl ?>" class="btn btn-secondary btn-sm" target="_blank"><?= __('tour_view_public') ?> ↗</a>
        </div>
    </div>

    <div class="tabs">
        <a href="<?= $base ?>&tab=players" class="tab <?= $tab === 'players' ? 'active' : '' ?>"><?= __('tour_tab_players') ?> (<?= count($activePlayers) ?>)</a>
        <a href="<?= $base ?>&tab=rounds" class="tab <?= $tab === 'rounds' ? 'active' : '' ?>"><?= __('tour_tab_rounds') ?></a>
        <a href="<?= $base ?>&tab=standings" class="tab <?= $tab === 'standings' ? 'active' : '' ?>"><?= __('tour_tab_standings') ?></a>
        <a href="<?= $base ?>&tab=settings" class="tab <?= $tab === 'settings' ? 'active' : '' ?>"><?= __('tour_tab_settings') ?></a>
    </div>

    <?php // ── Next-step banner: the one action that moves the tournament forward ── ?>
    <?php if ($tab !== 'settings' && $tournament['status'] !== 'finished'): ?>
    <div class="tour-next card">
        <?php if ($canLaunch): ?>
            <div>
                <strong><?= sprintf(__('tour_launch_round'), $nextNumber) ?></strong>
                <div class="tour-muted"><?= __('tour_round_days') ?>: <?= (int)$tournament['round_days'] ?> · <?= __('tour_round_deadline') ?> <?= tournamentDate(date('Y-m-d', strtotime('+' . (int)$tournament['round_days'] . ' days'))) ?></div>
            </div>
            <form method="POST" action="<?= $base ?>" onsubmit="return confirm('<?= htmlspecialchars(__('tour_confirm_launch'), ENT_QUOTES) ?>');">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="launch_round">
                <button type="submit" class="btn btn-primary">▶ <?= sprintf(__('tour_launch_round'), $nextNumber) ?></button>
            </form>
        <?php elseif ($lastRound && (int)$lastRound['pending_count'] > 0): ?>
            <div>
                <strong><?= __('tour_round') ?> <?= (int)$lastRound['number'] ?> · <?= sprintf(__('tour_pending_results'), (int)$lastRound['pending_count']) ?></strong>
                <div class="tour-muted"><?= __('tour_round_deadline') ?>: <?= tournamentDate($lastRound['deadline']) ?></div>
            </div>
            <?php if ($tab !== 'rounds'): ?>
            <a href="<?= $base ?>&tab=rounds" class="btn btn-primary"><?= __('tour_save_results') ?></a>
            <?php endif; ?>
        <?php elseif ($lastRound && (int)$lastRound['number'] >= $totalRounds): ?>
            <div><strong><?= __('tour_all_rounds_done') ?></strong></div>
            <form method="POST" action="<?= $base ?>">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="finish">
                <button type="submit" class="btn btn-primary">🏆 <?= __('tour_finish') ?></button>
            </form>
        <?php else: ?>
            <div class="tour-muted"><?= __('tour_error_few_players') ?></div>
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <?php if ($tab === 'players'): ?>
    <!-- ── Players ──────────────────────────────────────────────────── -->
    <?php if ($editPlayer): ?>
    <div class="create-section">
        <h2><?= __('common_edit') ?>: <?= htmlspecialchars(playerName($editPlayer)) ?></h2>
        <form method="POST" action="<?= $base ?>&tab=players">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="update_player">
            <input type="hidden" name="player_id" value="<?= (int)$editPlayer['id'] ?>">
            <div class="form-row">
                <div class="form-group"><label><?= __('tour_player_last_name') ?> *</label><input type="text" name="last_name" required value="<?= htmlspecialchars($editPlayer['last_name']) ?>"></div>
                <div class="form-group"><label><?= __('tour_player_first_name') ?> *</label><input type="text" name="first_name" required value="<?= htmlspecialchars($editPlayer['first_name']) ?>"></div>
            </div>
            <div class="form-row">
                <div class="form-group"><label><?= __('tour_player_rating') ?></label><input type="number" name="rating" min="0" max="3500" value="<?= htmlspecialchars((string)$editPlayer['rating']) ?>"></div>
                <div class="form-group"><label><?= __('tour_player_club') ?></label><input type="text" name="club" value="<?= htmlspecialchars((string)$editPlayer['club']) ?>"></div>
            </div>
            <div class="form-row">
                <div class="form-group"><label><?= __('tour_player_handle') ?></label><input type="text" name="online_handle" value="<?= htmlspecialchars((string)$editPlayer['online_handle']) ?>"></div>
                <div class="form-group"><label><?= __('tour_player_email') ?></label><input type="email" name="email" value="<?= htmlspecialchars((string)$editPlayer['email']) ?>"></div>
            </div>
            <button type="submit" class="btn btn-primary"><?= __('common_save') ?></button>
            <a href="<?= $base ?>&tab=players" class="btn btn-secondary"><?= __('common_cancel') ?></a>
        </form>
    </div>
    <?php endif; ?>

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
                    <th><?= __('common_actions') ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($players as $i => $p): ?>
                <tr class="<?= $p['status'] !== 'active' ? 'tour-withdrawn' : '' ?>">
                    <td><?= $p['seed'] !== null ? (int)$p['seed'] : $i + 1 ?></td>
                    <td>
                        <strong><?= htmlspecialchars(playerName($p)) ?></strong>
                        <?php if ($p['status'] !== 'active'): ?><small class="tour-muted"> (<?= __('tour_withdrawn') ?>)</small><?php endif; ?>
                        <?php if (!empty($p['email'])): ?><br><small class="tour-muted"><?= htmlspecialchars($p['email']) ?></small><?php endif; ?>
                    </td>
                    <td class="num"><?= $p['rating'] ? (int)$p['rating'] : '' ?></td>
                    <td><?= htmlspecialchars((string)$p['club']) ?></td>
                    <td><?= $p['online_handle'] ? '@' . htmlspecialchars($p['online_handle']) : '' ?></td>
                    <td class="tour-actions">
                        <a href="<?= $base ?>&tab=players&edit_player=<?= (int)$p['id'] ?>" class="btn btn-secondary btn-sm"><?= __('common_edit') ?></a>
                        <form method="POST" action="<?= $base ?>&tab=players" style="display:inline;">
                            <?= csrfField() ?>
                            <input type="hidden" name="player_id" value="<?= (int)$p['id'] ?>">
                            <?php if ($p['status'] === 'active'): ?>
                            <input type="hidden" name="action" value="remove_player">
                            <button type="submit" class="btn btn-secondary btn-sm"><?= playerHasPairings($tournamentId, (int)$p['id']) ? __('tour_player_withdraw') : __('tour_player_remove') ?></button>
                            <?php else: ?>
                            <input type="hidden" name="action" value="reinstate_player">
                            <button type="submit" class="btn btn-secondary btn-sm"><?= __('tour_player_reinstate') ?></button>
                            <?php endif; ?>
                        </form>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>

    <?php if ($canAddPlayers): ?>
    <div class="create-grid-2">
        <div class="create-section">
            <h2><?= __('tour_player_add') ?></h2>
            <form method="POST" action="<?= $base ?>&tab=players">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="add_player">
                <div class="form-row">
                    <div class="form-group"><label for="last_name"><?= __('tour_player_last_name') ?> *</label><input type="text" id="last_name" name="last_name" required autofocus></div>
                    <div class="form-group"><label for="first_name"><?= __('tour_player_first_name') ?> *</label><input type="text" id="first_name" name="first_name" required></div>
                </div>
                <div class="form-row">
                    <div class="form-group"><label for="rating"><?= __('tour_player_rating') ?> <small>(<?= __('common_optional') ?>)</small></label><input type="number" id="rating" name="rating" min="0" max="3500"></div>
                    <div class="form-group"><label for="club"><?= __('tour_player_club') ?> <small>(<?= __('common_optional') ?>)</small></label><input type="text" id="club" name="club"></div>
                </div>
                <div class="form-row">
                    <div class="form-group"><label for="online_handle"><?= __('tour_player_handle') ?> <small>(<?= __('common_optional') ?>)</small></label><input type="text" id="online_handle" name="online_handle"></div>
                    <div class="form-group"><label for="email"><?= __('tour_player_email') ?> <small>(<?= __('common_optional') ?>)</small></label><input type="email" id="email" name="email"></div>
                </div>
                <button type="submit" class="btn btn-primary"><?= __('tour_player_add') ?></button>
            </form>
        </div>

        <div class="create-section">
            <h2><?= __('tour_bulk_add') ?></h2>
            <form method="POST" action="<?= $base ?>&tab=players">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="bulk_add">
                <div class="form-group">
                    <label for="list"><?= __('tour_bulk_hint') ?></label>
                    <textarea id="list" name="list" rows="7" placeholder="Rossi Mario, 1650, Scacchi Roma&#10;Bianchi Anna, 1820&#10;Verdi Luca"></textarea>
                </div>
                <button type="submit" class="btn btn-primary"><?= __('tour_bulk_add') ?></button>
            </form>

            <?php $schoolClasses = getClasses($organizerId, 'active'); ?>
            <?php if (!empty($schoolClasses)): ?>
            <form method="POST" action="<?= $base ?>&tab=players" style="margin-top: 1.5rem;">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="import_class">
                <div class="form-group">
                    <label for="class_id"><?= __('tour_import_class') ?></label>
                    <select id="class_id" name="class_id" required>
                        <option value=""><?= __('form_select') ?></option>
                        <?php foreach ($schoolClasses as $c): ?>
                        <option value="<?= (int)$c['id'] ?>"><?= htmlspecialchars($c['name']) ?> (<?= (int)$c['student_count'] ?>)</option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <button type="submit" class="btn btn-secondary"><?= __('tour_import_class') ?></button>
            </form>
            <?php endif; ?>
        </div>
    </div>
    <?php endif; ?>
    <?php endif; ?>

    <?php if ($tab === 'rounds'): ?>
    <!-- ── Rounds ───────────────────────────────────────────────────── -->
    <?php if (empty($rounds)): ?>
    <p class="empty-state"><?= __('tour_rounds_none') ?></p>
    <?php else:
        $selected = (int)($_GET['round'] ?? $lastRound['number']);
        $round = null;
        foreach ($rounds as $r) if ((int)$r['number'] === $selected) $round = $r;
        if (!$round) $round = $lastRound;
        $pairings = getRoundPairings((int)$round['id']);
        $resultOptions = tournamentResults();
    ?>
    <div class="tour-round-picker">
        <?php foreach ($rounds as $r): ?>
        <a href="<?= $base ?>&tab=rounds&round=<?= (int)$r['number'] ?>"
           class="tour-round-chip <?= (int)$r['id'] === (int)$round['id'] ? 'active' : '' ?> <?= (int)$r['pending_count'] > 0 ? 'pending' : 'done' ?>">
            <?= __('tour_round') ?> <?= (int)$r['number'] ?>
        </a>
        <?php endforeach; ?>
    </div>

    <div class="card">
        <div class="section-header">
            <h2><?= __('tour_round') ?> <?= (int)$round['number'] ?>
                <span class="badge <?= $round['status'] === 'open' ? 'badge-success' : 'badge-warning' ?>"><?= $round['status'] === 'open' ? __('tour_round_open') : __('tour_round_closed') ?></span>
            </h2>
            <div class="tour-muted"><?= tournamentDate($round['starts_on']) ?> → <strong><?= tournamentDate($round['deadline']) ?></strong></div>
        </div>

        <form method="POST" action="<?= $base ?>&tab=rounds&round=<?= (int)$round['number'] ?>">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="save_results">
            <input type="hidden" name="round" value="<?= (int)$round['number'] ?>">
            <div class="table-container">
                <table class="tour-table tour-pairings">
                    <thead>
                        <tr>
                            <th><?= __('tour_board') ?></th>
                            <th><?= __('tour_white') ?></th>
                            <th class="center"><?= __('tour_result') ?></th>
                            <th><?= __('tour_black') ?></th>
                            <th><?= __('tour_game_url') ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($pairings as $g): ?>
                        <tr class="<?= $g['result'] === null ? 'tour-pending' : '' ?>">
                            <td><?= $g['black_player_id'] === null ? '' : (int)$g['board'] ?></td>
                            <td><?= pairingPlayerCell($g, 'white') ?></td>
                            <td class="center">
                                <?php if ($g['black_player_id'] === null): ?>
                                    <span class="badge badge-pending"><?= __('tour_bye') ?> · 1</span>
                                <?php else: ?>
                                <select name="result[<?= (int)$g['id'] ?>]" class="tour-result-select">
                                    <option value="">— <?= __('tour_to_play') ?> —</option>
                                    <?php foreach ($resultOptions as $value => $label): ?>
                                    <option value="<?= htmlspecialchars($value) ?>" <?= $g['result'] === $value ? 'selected' : '' ?>><?= htmlspecialchars($label) ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <?php endif; ?>
                            </td>
                            <td><?= pairingPlayerCell($g, 'black') ?></td>
                            <td>
                                <?php if ($g['black_player_id'] !== null): ?>
                                <input type="url" name="game_url[<?= (int)$g['id'] ?>]" value="<?= htmlspecialchars((string)$g['game_url']) ?>" placeholder="https://lichess.org/..." class="tour-url-input">
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <button type="submit" class="btn btn-primary"><?= __('tour_save_results') ?></button>
        </form>
    </div>

    <div class="danger-zone">
        <?php if ((int)$round['id'] === (int)$lastRound['id'] && $tournament['status'] !== 'finished'): ?>
        <form method="POST" action="<?= $base ?>" style="display:inline;" onsubmit="return confirm('<?= htmlspecialchars(__('tour_confirm_cancel_round'), ENT_QUOTES) ?>');">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="cancel_round">
            <button type="submit" class="btn btn-secondary btn-sm">↶ <?= __('tour_round_cancel') ?></button>
        </form>
        <?php endif; ?>
        <?php if ($tournament['status'] === 'finished'): ?>
        <form method="POST" action="<?= $base ?>" style="display:inline;">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="reopen">
            <button type="submit" class="btn btn-secondary btn-sm"><?= __('tour_reopen') ?></button>
        </form>
        <?php elseif ((int)$lastRound['pending_count'] === 0): ?>
        <form method="POST" action="<?= $base ?>" style="display:inline;">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="finish">
            <button type="submit" class="btn btn-secondary btn-sm"><?= __('tour_finish') ?></button>
        </form>
        <?php endif; ?>
    </div>
    <?php endif; ?>
    <?php endif; ?>

    <?php if ($tab === 'standings'): ?>
    <!-- ── Standings ────────────────────────────────────────────────── -->
    <?php if (empty($rounds)): ?>
    <p class="empty-state"><?= __('tour_standings_none') ?></p>
    <?php else: ?>
    <?= standingsTable(computeStandings($tournamentId, $tournament['system']), $tournament, $rounds, playerRoundGrid($tournamentId)) ?>
    <?php endif; ?>
    <?php endif; ?>

    <?php if ($tab === 'settings'): ?>
    <!-- ── Settings ─────────────────────────────────────────────────── -->
    <div class="create-section">
        <h2><?= __('tour_edit') ?></h2>
        <form method="POST" action="<?= $base ?>&tab=settings">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="update_tournament">
            <?php
            $form = tournamentFormDefaults();
            foreach ($form as $k => $_) $form[$k] = (string)($tournament[$k] ?? '');
            ?>
            <?= tournamentFormFields($form, $tournament['status'] !== 'registration') ?>
            <button type="submit" class="btn btn-primary"><?= __('common_save') ?></button>
        </form>

        <div class="danger-zone">
            <form method="POST" action="<?= $base ?>" style="display:inline;" onsubmit="return confirm('<?= htmlspecialchars(__('common_confirm_delete'), ENT_QUOTES) ?>');">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="delete_tournament">
                <button type="submit" class="btn btn-danger btn-sm"><?= __('common_delete') ?></button>
            </form>
        </div>
    </div>
    <?php endif; ?>
</div>
