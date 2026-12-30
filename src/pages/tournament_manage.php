<?php
/**
 * Tournament Platform - Tournament direction (organizer only)
 *
 * Tabs:
 *   players    register / edit / withdraw players, paste a list, import a school class
 *   rounds     launch rounds, record results and game links, cancel last round, finish
 *   standings  live standings with tie-breaks
 *   settings   edit the tournament, delete it (delete: owner only)
 *   admins     administrators: the owner invites / removes them, admins see the list
 *
 * Access: the owner and the active administrators of the tournament.
 * Administrators can do everything except deleting the tournament and
 * managing the administrators.
 */

require_once SRC_PATH . '/auth.php';
require_once SRC_PATH . '/tournament_view.php';
require_once SRC_PATH . '/school.php';
require_once SRC_PATH . '/mail.php';
require_once SRC_PATH . '/utils.php';

$organizer   = requireInstructor();
$organizerId = (int)$organizer['id'];

$tournamentId = (int)($_GET['id'] ?? ($_POST['tournament_id'] ?? 0));
$tournament   = $tournamentId ? getManagedTournament($tournamentId, $organizerId) : null;

if (!$tournament) {
    setFlash('error', __('error_not_found'));
    header('Location: ?page=tournaments');
    exit;
}

$base = '?page=tournament_manage&id=' . $tournamentId;
$tabs = ['players', 'add', 'bulk', 'rounds', 'standings', 'settings', 'admins'];
$isOwner = $tournament['role'] === 'owner';
$tab  = $_GET['tab'] ?? ($tournament['status'] === 'registration' ? 'players' : 'rounds');
if (!in_array($tab, $tabs, true)) $tab = 'players';

$error = null;
$launchBlocked = false; // a launch was refused: show why and highlight the missing results
$db    = Database::get();

function redirectTo(string $url): void {
    header('Location: ' . $url);
    exit;
}

// AJAX saves (one result at a time) get JSON instead of a redirect
$isAjax = ($_POST['ajax'] ?? '') === '1';
function manageJson(array $data, int $status = 200): void {
    while (ob_get_level() > 0) ob_end_clean();
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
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
                redirectTo($base . '&tab=add');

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

            case 'toggle_absence':
                // Availability for the next round to be launched
                if (!tournamentAllowsAbsences($tournament)) {
                    throw new Exception(__('tour_error_repair_not_allowed'));
                }
                $last = getLastRound($tournamentId);
                $next = $last ? (int)$last['number'] + 1 : 1;
                setPlayerAbsence($tournamentId, (int)($_POST['player_id'] ?? 0), $next, !empty($_POST['absent']));
                if ($isAjax) {
                    $absentNow = getRoundAbsences($tournamentId, $next);
                    manageJson([
                        'ok' => true,
                        'absent' => !empty($_POST['absent']),
                        'message' => !empty($_POST['absent']) ? sprintf(__('tour_absence_set'), $next) : sprintf(__('tour_absence_cleared'), $next),
                        'label_on' => '✓ ' . __('tour_available_one'),
                        'label_off' => '✕ ' . __('tour_absent'),
                        'absent_count' => count($absentNow),
                    ]);
                }
                setFlash('success', !empty($_POST['absent']) ? sprintf(__('tour_absence_set'), $next) : sprintf(__('tour_absence_cleared'), $next));
                redirectTo($base . '&tab=players');

            // ── Rounds ─────────────────────────────────────────────────
            case 'regenerate_round':
                $r = regenerateCurrentRound($tournament);
                setFlash('success', sprintf(__('tour_regenerated'), $r['kept'], $r['removed'], $r['created'])
                    . ($r['rematches'] ? ' ' . sprintf(__('tour_regenerated_rematches'), $r['rematches']) : ''));
                redirectTo($base . '&tab=rounds');

            case 'repair_round':
                $created = repairCurrentRound($tournament, array_map('intval', (array)($_POST['absent'] ?? [])));
                setFlash('success', sprintf(__('tour_repaired'), $created));
                redirectTo($base . '&tab=rounds');

            case 'launch_round':
                try {
                    $number = launchNextRound($tournament);
                } catch (Exception $e) {
                    $launchBlocked = true;
                    $tab = 'rounds';
                    unset($_GET['round']); // show the last round, where the missing results are
                    throw $e;
                }
                setFlash('success', sprintf(__('tour_round_launched'), $number));
                redirectTo($base . '&tab=rounds&round=' . $number);

            case 'cancel_round':
                cancelLastRound($tournament);
                setFlash('success', __('tour_round_cancelled'));
                redirectTo($base . '&tab=rounds');

            case 'save_results':
                $results = $_POST['result'] ?? [];
                // Game links are not supported for now: only the result is saved
                // $urls = $_POST['game_url'] ?? [];
                // Results are saved one at a time: the row's "Save" button sends its id in 'only'
                $only = (int)($_POST['only'] ?? 0);
                if ($only > 0) {
                    $results = array_key_exists($only, $results) ? [$only => $results[$only]] : [];
                }
                foreach ($results as $pairingId => $result) {
                    $result = trim((string)$result);
                    setPairingResult(
                        $tournamentId,
                        (int)$pairingId,
                        $result === '' ? null : $result,
                        null // trim((string)($urls[$pairingId] ?? ''))
                    );
                }
                if ($isAjax) {
                    $roundNumber = (int)($_POST['round'] ?? 0);
                    $pending = null;
                    foreach (getTournamentRounds($tournamentId) as $rr) {
                        if ((int)$rr['number'] === $roundNumber) $pending = (int)$rr['pending_count'];
                    }
                    manageJson(['ok' => true, 'message' => __('tour_result_saved'), 'round' => $roundNumber, 'pending' => $pending]);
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
                updateTournament($tournament, tournamentFormFromPost($_POST));
                setFlash('success', __('tour_updated'));
                redirectTo($base . '&tab=settings');

            // ── Administrators (owner only) ────────────────────────────
            case 'invite_admin':
                $email = trim((string)($_POST['email'] ?? ''));
                $token = inviteTournamentAdmin($tournament, $organizerId, $email);
                sendTournamentAdminInvite($email, $tournament['name'], instructorName($organizer), $token);
                setFlash('success', sprintf(__('tadm_invited'), $email));
                redirectTo($base . '&tab=admins');

            case 'revoke_admin':
                revokeTournamentAdmin($tournament, (int)($_POST['admin_id'] ?? 0));
                setFlash('success', __('tadm_revoked'));
                redirectTo($base . '&tab=admins');

            case 'delete_tournament':
                $outcome = deleteTournament($tournament);
                setFlash('success', $outcome === 'archived' ? __('tour_archived_msg') : __('tour_deleted_final'));
                redirectTo('?page=tournaments&view=archive');

            case 'restore_tournament':
                restoreTournament($tournament);
                setFlash('success', __('tour_restored_msg'));
                redirectTo($base);
        }
    } catch (Exception $e) {
        if ($isAjax) manageJson(['ok' => false, 'error' => $e->getMessage()], 400);
        $error = $e->getMessage();
        $tournament = getManagedTournament($tournamentId, $organizerId);
    }
}

$players       = getTournamentPlayers($tournamentId);
$activePlayers = array_filter($players, fn($p) => $p['status'] === 'active');
$rounds        = getTournamentRounds($tournamentId);
$lastRound     = $rounds ? end($rounds) : null;
$totalRounds   = tournamentTotalRounds($tournament, $tournament['status'] === 'registration'
                    ? count($activePlayers)
                    : count(array_filter($players, fn($p) => $p['seed'] !== null)));
$nextNumber    = $lastRound ? (int)$lastRound['number'] + 1 : 1;
$openEnded     = $totalRounds === 0 && $tournament['system'] === 'dynamic';
$allowsAbsence = tournamentAllowsAbsences($tournament);
$nextAbsent    = $allowsAbsence ? getRoundAbsences($tournamentId, $nextNumber) : [];
$availableNext = array_filter($activePlayers, fn($p) => !isset($nextAbsent[(int)$p['id']]));
$roundsLeft    = $openEnded || !$lastRound || (int)$lastRound['number'] < $totalRounds;
$canLaunch     = $tournament['status'] !== 'finished'
                    && count($availableNext) >= 2
                    && (!$lastRound || (int)$lastRound['pending_count'] === 0)
                    && $roundsLeft;
$allAbsences   = getAllAbsences($tournamentId);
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

    <?php if (!empty($tournament['archived_at'])): ?>
    <div class="tour-next card tour-archived-banner">
        <div>
            <strong>🗄 <?= __('tour_archive_banner') ?></strong>
            <div class="tour-muted"><?= __('tour_archive_desc') ?></div>
        </div>
        <div class="header-actions">
            <form method="POST" action="<?= $base ?>" style="display:inline;">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="restore_tournament">
                <button type="submit" class="btn btn-primary btn-sm"><?= __('tour_restore') ?></button>
            </form>
            <form method="POST" action="<?= $base ?>" style="display:inline;" onsubmit="return confirm('<?= htmlspecialchars(__('tour_delete_final_confirm'), ENT_QUOTES) ?>');">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="delete_tournament">
                <button type="submit" class="btn btn-danger btn-sm"><?= __('tour_delete_final') ?></button>
            </form>
        </div>
    </div>
    <?php endif; ?>

    <div class="page-header">
        <div>
            <h1><?= htmlspecialchars($tournament['name']) ?> <?= tournamentStatusBadge($tournament['status']) ?>
                <?php if (!$isOwner): ?><span class="badge badge-pending"><?= __('tadm_role_admin') ?></span><?php endif; ?>
            </h1>
            <div class="circuit-meta" style="margin-top: 0.5rem;">
                <span><?= htmlspecialchars($systems[$tournament['system']] ?? '') ?></span>
                <span><?= htmlspecialchars($modes[$tournament['mode']] ?? '') ?><?= $tournament['online_platform'] ? ' · ' . htmlspecialchars($tournament['online_platform']) : '' ?></span>
                <span><?= count($activePlayers) ?> <?= __('tour_tab_players') ?></span>
                <?php if ($totalRounds > 0): ?>
                <span><?= __('tour_round') ?> <?= $lastRound ? (int)$lastRound['number'] : 0 ?> <?= __('tour_round_of') ?> <?= $totalRounds ?></span>
                <?php elseif ($openEnded): ?>
                <span><?= __('tour_round') ?> <?= $lastRound ? (int)$lastRound['number'] : 0 ?> · <?= __('tour_open_ended') ?></span>
                <span><?= sprintf(__('tour_best_n_title'), (int)$tournament['counted_results']) ?></span>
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
        <?php if ($canAddPlayers): ?>
        <?php // "Iscrizioni": the add form, plus hidden sub-pages (bulk list, ...) reached from its link menu ?>
        <a href="<?= $base ?>&tab=add" class="tab <?= in_array($tab, ['add', 'bulk'], true) ? 'active' : '' ?>"><?= __('tour_tab_entries') ?></a>
        <?php endif; ?>
        <a href="<?= $base ?>&tab=rounds" class="tab <?= $tab === 'rounds' ? 'active' : '' ?>"><?= __('tour_tab_rounds_manage') ?></a>
        <a href="<?= $base ?>&tab=standings" class="tab <?= $tab === 'standings' ? 'active' : '' ?>"><?= __('tour_tab_standings') ?></a>
        <a href="<?= $base ?>&tab=settings" class="tab <?= $tab === 'settings' ? 'active' : '' ?>"><?= __('tour_tab_settings') ?></a>
        <a href="<?= $base ?>&tab=admins" class="tab <?= $tab === 'admins' ? 'active' : '' ?>"><?= __('tadm_tab') ?></a>
    </div>

    <?php // ── Next-step bar, only in the "Manage rounds" tab and only when there is an action to take (launch a round,
          //    finish the tournament). Pure notices (results still missing, too few
          //    players) are not shown: they distracted more than they helped. ──
    $bannerFinish = $lastRound && !$openEnded && (int)$lastRound['number'] >= $totalRounds
                    && (int)$lastRound['pending_count'] === 0;
    ?>
    <?php if ($tab === 'rounds' && $tournament['status'] !== 'finished' && $bannerFinish): ?>
    <div class="tour-next card">
        <?php if (false): // launching moved to the round picker ("Genera turno N") ?>
            <div>
                <strong><?= sprintf(__('tour_launch_round'), $nextNumber) ?></strong>
                <div class="tour-muted"><?= count($availableNext) ?> <?= __('tour_available') ?><?= count($nextAbsent) ? ' · ' . count($nextAbsent) . ' ' . __('tour_absent_plural') : '' ?> · <?= __('tour_round_deadline') ?> <?= tournamentDate(date('Y-m-d', strtotime('+' . (int)$tournament['round_days'] . ' days'))) ?></div>
                <?php if ($tournament['system'] === 'dynamic' && count($availableNext) % 2 === 1): ?>
                <div class="tour-muted">△ <?= __('tour_triangle_notice') ?></div>
                <?php endif; ?>
            </div>
            <form method="POST" action="<?= $base ?>" onsubmit="return confirm('<?= htmlspecialchars(__('tour_confirm_launch'), ENT_QUOTES) ?>');">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="launch_round">
                <button type="submit" class="btn btn-primary">▶ <?= sprintf(__('tour_launch_round'), $nextNumber) ?></button>
            </form>
        <?php /* Notice removed from the bar (pending results):
        <?php elseif ($lastRound && (int)$lastRound['pending_count'] > 0): ?>
            <div>
                <strong><?= __('tour_round') ?> <?= (int)$lastRound['number'] ?> · <?= sprintf(__('tour_pending_results'), (int)$lastRound['pending_count']) ?></strong>
                <div class="tour-muted"><?= __('tour_round_deadline') ?>: <?= tournamentDate($lastRound['deadline']) ?></div>
            </div>
            <?php if ($tab !== 'rounds'): ?>
            <a href="<?= $base ?>&tab=rounds" class="btn btn-primary"><?= __('tour_save_results') ?></a>
            <?php endif; ?>
        */ ?>
        <?php elseif ($bannerFinish): ?>
            <div><strong><?= __('tour_all_rounds_done') ?></strong></div>
            <form method="POST" action="<?= $base ?>">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="finish">
                <button type="submit" class="btn btn-primary">🏆 <?= __('tour_finish') ?></button>
            </form>
        <?php /* Notice removed from the bar (too few players):
        <?php else: ?>
            <div class="tour-muted"><?= __('tour_error_few_players') ?></div>
        */ ?>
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
                    <?php if ($allowsAbsence && $tournament['status'] !== 'finished'): ?>
                    <th><?= sprintf(__('tour_available_round'), $nextNumber) ?></th>
                    <?php endif; ?>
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
                    <?php if ($allowsAbsence && $tournament['status'] !== 'finished'): ?>
                    <td>
                        <?php if ($p['status'] === 'active'):
                            $isAbsent = isset($nextAbsent[(int)$p['id']]); ?>
                        <form method="POST" action="<?= $base ?>&tab=players" style="display:inline;">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="toggle_absence">
                            <input type="hidden" name="player_id" value="<?= (int)$p['id'] ?>">
                            <input type="hidden" name="absent" value="<?= $isAbsent ? '' : '1' ?>">
                            <button type="submit" class="tour-avail <?= $isAbsent ? 'off' : 'on' ?>" title="<?= __('tour_toggle_availability') ?>" onclick="return tourToggleAbsence(event, this)">
                                <?= $isAbsent ? '✕ ' . __('tour_absent') : '✓ ' . __('tour_available_one') ?>
                            </button>
                        </form>
                        <?php endif; ?>
                    </td>
                    <?php endif; ?>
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

    <script>
    // Present / absent without reloading the page. Absence is sticky: it lasts until marked present.
    function tourToggleAbsence(ev, btn) {
        if (!window.fetch || !window.FormData) return true;
        ev.preventDefault();
        var form = btn.form, data = new FormData(form);
        data.append('ajax', '1');
        btn.disabled = true;
        fetch(form.getAttribute('action'), { method: 'POST', body: data, credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (res) {
                btn.disabled = false;
                if (!res.ok) { tourToast(res.error || 'Errore', true); return; }
                btn.classList.toggle('off', res.absent);
                btn.classList.toggle('on', !res.absent);
                btn.textContent = res.absent ? res.label_off : res.label_on;
                form.querySelector('[name=absent]').value = res.absent ? '' : '1';
                tourToast(res.message, false);
            })
            .catch(function () { btn.disabled = false; tourToast('<?= htmlspecialchars(__('tour_save_failed'), ENT_QUOTES) ?>', true); });
        return false;
    }
    if (typeof tourToast !== 'function') {
        window.tourToast = function (msg, isError) {
            var t = document.getElementById('tour-toast');
            if (!t) { t = document.createElement('div'); t.id = 'tour-toast'; document.body.appendChild(t); }
            t.textContent = msg;
            t.className = 'tour-toast show' + (isError ? ' error' : '');
            clearTimeout(t._h);
            t._h = setTimeout(function () { t.className = 'tour-toast' + (isError ? ' error' : ''); }, 2200);
        };
    }
    </script>
    <?php endif; /* end players tab */ ?>

    <?php if ($tab === 'add' && $canAddPlayers): ?>
    <!-- ── Add one player ───────────────────────────────────────────── -->
        <div class="create-section">
            <h2><?= __('tour_player_add') ?></h2>
            <form method="POST" action="<?= $base ?>&tab=add">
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

        <?php // Special entry tools: hidden pages reachable only from here (more will come) ?>
        <nav class="tour-subnav">
            <span class="tour-subnav-title"><?= __('tour_entries_more') ?></span>
            <a href="<?= $base ?>&tab=bulk">📋 <?= __('tour_bulk_add') ?></a>
        </nav>
    <?php endif; ?>

    <?php if ($tab === 'bulk' && $canAddPlayers): ?>
    <!-- ── Paste a list (hidden page, linked from Iscrizioni) ─────────── -->
        <p><a href="<?= $base ?>&tab=add" class="tour-back">← <?= __('tour_tab_entries') ?></a></p>
        <div class="create-section">
            <h2><?= __('tour_bulk_add') ?></h2>
            <form method="POST" action="<?= $base ?>&tab=bulk">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="bulk_add">
                <div class="form-group">
                    <label for="list"><?= __('tour_bulk_hint') ?></label>
                    <textarea id="list" name="list" rows="7" placeholder="Rossi Mario, 1650, Scacchi Roma&#10;Bianchi Anna, 1820&#10;Verdi Luca"></textarea>
                </div>
                <button type="submit" class="btn btn-primary"><?= __('tour_bulk_add') ?></button>
            </form>

            <?php /* LEGACY (school mission): import a school class as tournament players.
                    Hidden from the UI; the 'import_class' action is still handled above.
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
            */ ?>
        </div>
    <?php endif; ?>

    <?php if ($tab === 'rounds'): ?>
    <!-- ── Rounds ───────────────────────────────────────────────────── -->
    <?php
        $shownRound = (int)($_GET['round'] ?? ($lastRound['number'] ?? 0));
        $showGenerate = $tournament['status'] !== 'finished' && $roundsLeft;
    ?>
    <div class="tour-round-picker">
        <?php foreach ($rounds as $r): ?>
        <a href="<?= $base ?>&tab=rounds&round=<?= (int)$r['number'] ?>" data-round="<?= (int)$r['number'] ?>"
           class="tour-round-chip <?= (int)$r['number'] === $shownRound ? 'active' : '' ?> <?= (int)$r['pending_count'] > 0 ? 'pending' : 'done' ?>">
            <?= __('tour_round') ?> <?= (int)$r['number'] ?>
        </a>
        <?php endforeach; ?>
        <?php if ($showGenerate): ?>
        <?php // Always offered: if the round cannot start yet, the page explains why ?>
        <form method="POST" action="<?= $base ?>&tab=rounds" class="tour-generate-form"
              <?php if ($canLaunch): ?>onsubmit="return confirm('<?= htmlspecialchars(__('tour_confirm_launch'), ENT_QUOTES) ?>');"<?php endif; ?>>
            <?= csrfField() ?>
            <input type="hidden" name="action" value="launch_round">
            <button type="submit" class="tour-round-chip tour-generate">▶ <?= sprintf(__('tour_generate_round'), $nextNumber) ?></button>
        </form>
        <?php endif; ?>
    </div>
    <?php if ($showGenerate && $canLaunch): ?>
    <p class="tour-muted tour-generate-info">
        <?= count($availableNext) ?> <?= __('tour_available') ?><?= count($nextAbsent) ? ' · ' . count($nextAbsent) . ' ' . __('tour_absent_plural') : '' ?> · <?= __('tour_round_deadline') ?> <?= tournamentDate(date('Y-m-d', strtotime('+' . (int)$tournament['round_days'] . ' days'))) ?>
        <?php if ($tournament['system'] === 'dynamic' && count($availableNext) % 2 === 1): ?><br>△ <?= __('tour_triangle_notice') ?><?php endif; ?>
    </p>
    <?php endif; ?>

    <?php if (empty($rounds)): ?>
    <p class="empty-state"><?= __('tour_rounds_none') ?></p>
    <?php else:
        $selected = (int)($_GET['round'] ?? $lastRound['number']);
        $round = null;
        foreach ($rounds as $r) if ((int)$r['number'] === $selected) $round = $r;
        if (!$round) $round = $lastRound;
        $pairings = getRoundPairings((int)$round['id']);
        // Players with two games in this round (triangle): highlighted
        $gamesInRound = [];
        foreach ($pairings as $pg) {
            foreach (['white_player_id', 'black_player_id'] as $col) {
                if ($pg[$col] !== null) $gamesInRound[(int)$pg[$col]] = ($gamesInRound[(int)$pg[$col]] ?? 0) + 1;
            }
        }
        $doubleCell = function (array $g, string $side) use ($gamesInRound): string {
            $pid = $g[$side . '_player_id'];
            $cell = pairingPlayerCell($g, $side);
            if ($pid === null || ($gamesInRound[(int)$pid] ?? 0) < 2) return '<td>' . $cell . '</td>';
            // the double-round player is in bold (the whole row is tinted, see tour-double-row)
            return '<td class="tour-double-player" title="' . htmlspecialchars(__('tour_double_title')) . '">' . $cell . '</td>';
        };
        $isDoubleRow = fn(array $g) => ($gamesInRound[(int)$g['white_player_id']] ?? 0) > 1
            || ($g['black_player_id'] !== null && ($gamesInRound[(int)$g['black_player_id']] ?? 0) > 1);
        $resultOptions = tournamentResults();
    ?>
    <?php /* round picker moved above, together with the "Genera turno" button */ ?>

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
                            <th><?= __('tour_black') ?></th>
                            <th class="center"><?= __('tour_result') ?></th>
                            <?php /* Game link: not supported for now
                            <th><?= __('tour_game_url') ?></th>
                            */ ?>
                            <th class="tour-row-actions"></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($pairings as $g): ?>
                        <tr class="<?= $isDoubleRow($g) ? 'tour-double-row ' : '' ?><?= $g['result'] === null ? 'tour-pending' : '' ?><?= $g['result'] === null && $launchBlocked && $g['black_player_id'] !== null ? ' tour-missing' : '' ?>">
                            <td><?= $g['black_player_id'] === null ? '' : (int)$g['board'] ?></td>
                            <?= $doubleCell($g, 'white') ?>
                            <?= $doubleCell($g, 'black') ?>
                            <td class="center">
                                <?php if ($g['black_player_id'] === null): ?>
                                    <span class="badge badge-pending"><?= __('tour_bye') ?> · 1</span>
                                <?php else: ?>
                                <select name="result[<?= (int)$g['id'] ?>]" class="tour-result-select<?= $g['result'] ? ' is-set' : '' ?>" data-original="<?= htmlspecialchars((string)$g['result']) ?>" onchange="tourResultChanged(this)">
                                    <option value="">— <?= __('tour_to_play') ?> —</option>
                                    <?php foreach ($resultOptions as $value => $label): ?>
                                    <option value="<?= htmlspecialchars($value) ?>" <?= $g['result'] === $value ? 'selected' : '' ?>><?= htmlspecialchars($label) ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <?php endif; ?>
                            </td>
                            <?php /* Game link: not supported for now
                            <td>
                                <?php if ($g['black_player_id'] !== null): ?>
                                <input type="url" name="game_url[<?= (int)$g['id'] ?>]" value="<?= htmlspecialchars((string)$g['game_url']) ?>" placeholder="https://lichess.org/..." class="tour-url-input">
                                <?php endif; ?>
                            </td>
                            */ ?>
                            <td class="tour-row-actions">
                                <?php if ($g['black_player_id'] !== null): ?>
                                <span class="tour-row-confirm" hidden>
                                    <button type="submit" name="only" value="<?= (int)$g['id'] ?>" class="btn btn-primary btn-sm" onclick="return tourResultSave(event, this)">✓ <?= __('common_save') ?></button>
                                    <button type="button" class="btn btn-secondary btn-sm" onclick="tourResultReset(this)"><?= __('common_cancel') ?></button>
                                </span>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php /* One-shot save of all results: replaced by the per-row Save / Cancel
            <button type="submit" class="btn btn-primary"><?= __('tour_save_results') ?></button>
            */ ?>
        </form>
        <script>
        // Changing a result shows Save / Cancel on its row; Cancel restores the saved value
        function tourResultChanged(sel) {
            sel.classList.toggle('is-set', sel.value !== '');
            var box = sel.closest('tr').querySelector('.tour-row-confirm');
            if (box) box.hidden = (sel.value === sel.dataset.original);
        }
        // Save one result without reloading the page, so a run of results can be entered in a row
        function tourResultSave(ev, btn) {
            if (!window.fetch || !window.FormData) return true; // fallback: normal submit
            ev.preventDefault();
            var form = btn.form, row = btn.closest('tr');
            var sel  = row.querySelector('.tour-result-select');
            var data = new FormData();
            data.append('csrf_token', form.querySelector('[name=csrf_token]').value);
            data.append('action', 'save_results');
            data.append('round', form.querySelector('[name=round]').value);
            data.append('only', btn.value);
            data.append(sel.name, sel.value);
            data.append('ajax', '1');
            btn.disabled = true;
            fetch(form.getAttribute('action'), { method: 'POST', body: data, credentials: 'same-origin' })
                .then(function (r) { return r.json(); })
                .then(function (res) {
                    btn.disabled = false;
                    if (!res.ok) { tourToast(res.error || 'Errore', true); return; }
                    sel.dataset.original = sel.value;
                    tourResultChanged(sel);
                    row.classList.toggle('tour-pending', sel.value === '');
                    row.classList.remove('tour-missing');
                    row.classList.add('tour-saved-flash');
                    setTimeout(function () { row.classList.remove('tour-saved-flash'); }, 900);
                    if (res.pending !== null) {
                        var chip = document.querySelector('.tour-round-chip[data-round="' + res.round + '"]');
                        if (chip) { chip.classList.toggle('pending', res.pending > 0); chip.classList.toggle('done', res.pending === 0); }
                    }
                    tourToast(res.message, false);
                    // jump to the next result still to enter
                    var next = document.querySelector('.tour-pairings tr.tour-pending .tour-result-select');
                    if (next) next.focus();
                })
                .catch(function () { btn.disabled = false; tourToast('<?= htmlspecialchars(__('tour_save_failed'), ENT_QUOTES) ?>', true); });
            return false;
        }
        function tourToast(msg, isError) {
            var t = document.getElementById('tour-toast');
            if (!t) { t = document.createElement('div'); t.id = 'tour-toast'; document.body.appendChild(t); }
            t.textContent = msg;
            t.className = 'tour-toast show' + (isError ? ' error' : '');
            clearTimeout(t._h);
            t._h = setTimeout(function () { t.className = 'tour-toast' + (isError ? ' error' : ''); }, 1800);
        }
        function tourResultReset(btn) {
            var sel = btn.closest('tr').querySelector('.tour-result-select');
            sel.value = sel.dataset.original;
            tourResultChanged(sel);
        }
        </script>
    </div>

    <div class="danger-zone">
        <?php if ((int)$round['id'] === (int)$lastRound['id'] && $tournament['status'] !== 'finished'): ?>
        <form method="POST" action="<?= $base ?>" style="display:inline;" onsubmit="return confirm('<?= htmlspecialchars(__('tour_confirm_cancel_round'), ENT_QUOTES) ?>');">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="cancel_round">
            <button type="submit" class="btn btn-secondary btn-sm">↶ <?= __('tour_round_cancel') ?></button>
        </form>
        <?php if ($round['status'] === 'open' && $allowsAbsence && $tournament['status'] === 'running'): ?>
        <form method="POST" action="<?= $base ?>&tab=rounds" style="display:inline;" onsubmit="return confirm('<?= htmlspecialchars(__('tour_confirm_regenerate'), ENT_QUOTES) ?>');">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="regenerate_round">
            <button type="submit" class="btn btn-secondary btn-sm">⟳ <?= __('tour_round_regenerate') ?></button>
        </form>
        <?php endif; ?>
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

    <?php // Hidden for now: "Riorganizza il turno" will get its own page, reachable from a link menu under Gestione turni
    if (false && $tab === 'rounds' && $lastRound && $lastRound['status'] === 'open' && $allowsAbsence && $tournament['status'] === 'running'):
        $curAbsent = getRoundAbsences($tournamentId, (int)$lastRound['number']); ?>
    <!-- ── Re-pair the round in progress ────────────────────────────── -->
    <details class="create-section tour-repair">
        <summary><strong>⟲ <?= sprintf(__('tour_repair_title'), (int)$lastRound['number']) ?></strong></summary>
        <p class="tour-muted"><?= __('tour_repair_desc') ?></p>
        <form method="POST" action="<?= $base ?>&tab=rounds" onsubmit="return confirm('<?= htmlspecialchars(__('tour_repair_confirm'), ENT_QUOTES) ?>');">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="repair_round">
            <div class="tour-absent-grid">
                <?php foreach ($activePlayers as $p): ?>
                <label class="tour-absent-item">
                    <input type="checkbox" name="absent[]" value="<?= (int)$p['id'] ?>" <?= isset($curAbsent[(int)$p['id']]) ? 'checked' : '' ?>>
                    <?= htmlspecialchars(playerName($p)) ?>
                </label>
                <?php endforeach; ?>
            </div>
            <button type="submit" class="btn btn-secondary"><?= __('tour_repair_submit') ?></button>
        </form>
    </details>
    <?php endif; ?>

    <?php if ($tab === 'standings'): ?>
    <!-- ── Standings ────────────────────────────────────────────────── -->
    <?php if (empty($rounds)): ?>
    <p class="empty-state"><?= __('tour_standings_none') ?></p>
    <?php else: ?>
    <?= standingsTable(computeStandings($tournamentId, $tournament['system']), $tournament, [], [], [], '?page=tournament&id=' . $tournamentId . '&tab=player&player=') ?>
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

        <?php if ($isOwner && empty($tournament['archived_at'])): ?>
        <div class="danger-zone">
            <form method="POST" action="<?= $base ?>" style="display:inline;" onsubmit="return confirm('<?= htmlspecialchars(__('tour_archive_confirm'), ENT_QUOTES) ?>');">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="delete_tournament">
                <button type="submit" class="btn btn-danger btn-sm"><?= __('common_delete') ?></button>
            </form>
            <small class="tour-muted"><?= __('tour_archive_hint') ?></small>
        </div>
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <?php if ($tab === 'admins'):
        $admins = getTournamentAdmins($tournamentId);
        $owner  = getTournament($tournamentId); ?>
    <!-- ── Administrators ───────────────────────────────────────────── -->
    <div class="card">
        <h2><?= __('tadm_tab') ?></h2>
        <p class="tour-muted"><?= __('tadm_desc') ?></p>
        <div class="table-container">
            <table class="tour-table">
                <thead>
                    <tr>
                        <th><?= __('form_name') ?></th>
                        <th><?= __('tour_player_email') ?></th>
                        <th><?= __('tadm_role') ?></th>
                        <?php if ($isOwner): ?><th><?= __('common_actions') ?></th><?php endif; ?>
                    </tr>
                </thead>
                <tbody>
                    <tr>
                        <td><strong><?= htmlspecialchars(trim($owner['organizer_first_name'] . ' ' . $owner['organizer_last_name'])) ?></strong></td>
                        <td></td>
                        <td><span class="badge badge-success"><?= __('tadm_role_owner') ?></span></td>
                        <?php if ($isOwner): ?><td></td><?php endif; ?>
                    </tr>
                    <?php foreach ($admins as $a): ?>
                    <tr>
                        <td><?= $a['first_name'] ? '<strong>' . htmlspecialchars(trim($a['first_name'] . ' ' . $a['last_name'])) . '</strong>' : '<span class="tour-muted">—</span>' ?></td>
                        <td><?= htmlspecialchars($a['email']) ?></td>
                        <td>
                            <?php if ($a['status'] === 'active'): ?>
                            <span class="badge badge-pending"><?= __('tadm_role_admin') ?></span>
                            <?php else: ?>
                            <span class="badge badge-warning"><?= __('tadm_status_pending') ?></span>
                            <?php endif; ?>
                        </td>
                        <?php if ($isOwner): ?>
                        <td>
                            <form method="POST" action="<?= $base ?>&tab=admins" style="display:inline;" onsubmit="return confirm('<?= htmlspecialchars(__('tadm_revoke_confirm'), ENT_QUOTES) ?>');">
                                <?= csrfField() ?>
                                <input type="hidden" name="action" value="revoke_admin">
                                <input type="hidden" name="admin_id" value="<?= (int)$a['id'] ?>">
                                <button type="submit" class="btn btn-secondary btn-sm"><?= $a['status'] === 'active' ? __('tadm_revoke') : __('tadm_cancel_invite') ?></button>
                            </form>
                        </td>
                        <?php endif; ?>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>

    <?php if ($isOwner): ?>
        <div class="tadm-invite">
        <h3><?= __('tadm_invite') ?></h3>
        <form method="POST" action="<?= $base ?>&tab=admins">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="invite_admin">
            <div class="form-group">
                <label for="admin_email"><?= __('tour_player_email') ?> *</label>
                <input type="email" id="admin_email" name="email" required placeholder="nome@esempio.it">
                <small class="tour-muted"><?= __('tadm_invite_hint') ?></small>
            </div>
            <button type="submit" class="btn btn-primary"><?= __('tadm_invite_submit') ?></button>
        </form>
        </div>
    <?php else: ?>
        <p class="tour-muted tadm-invite"><?= __('tadm_admin_note') ?></p>
    <?php endif; ?>
    </div>
    <?php endif; ?>
</div>
