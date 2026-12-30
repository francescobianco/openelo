<?php
/**
 * Tournament Platform - JSON API v1
 *
 *   GET|POST ?page=api_v1&action=<action>[&id=<tournament>]
 *   Authorization: Bearer oe_...      (or X-Api-Key: oe_...)
 *   Body: JSON (Content-Type: application/json) or form fields
 *
 * The key is personal (Account page, shown once) and only works while the
 * user has the API switched on. The API acts with that user's permissions:
 * creator / administrator roles apply exactly as in the web interface.
 *
 * Responses: {"ok": true, "data": ...} or {"ok": false, "error": "..."}
 * with 400 / 401 / 403 / 404 / 405 status codes.
 *
 * The legacy rating-system AJAX API (?page=api) is untouched.
 */

require_once SRC_PATH . '/api_keys.php';
require_once SRC_PATH . '/tournament_view.php';
require_once SRC_PATH . '/mail.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function apiRespond(int $status, array $payload): void {
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    exit;
}

function apiOk($data = null, int $status = 200): void {
    apiRespond($status, ['ok' => true, 'data' => $data]);
}

$action = (string)($_GET['action'] ?? '');
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

// Request body: JSON or form-encoded
$input = $_POST;
$raw = file_get_contents('php://input');
if ($raw !== '' && stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== false) {
    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        apiRespond(400, ['ok' => false, 'error' => 'Invalid JSON body']);
    }
    $input = $decoded;
}
$param = fn(string $k, $default = null) => $input[$k] ?? ($_GET[$k] ?? $default);

$reads = ['me', 'tournaments', 'tournament', 'standings', 'pairings', 'admins'];

try {
    $user   = apiAuthenticate(apiKeyFromRequest());
    $userId = (int)$user['id'];

    if (!in_array($action, $reads, true) && $method !== 'POST') {
        throw new Exception("Action '$action' requires POST", 405);
    }

    // Tournament the action works on (owner or administrator only)
    $loadTournament = function () use ($param, $userId): array {
        $id = (int)$param('id', 0);
        $t = $id ? getManagedTournament($id, $userId) : null;
        if (!$t) {
            throw new Exception('Tournament not found or not managed by this account', 404);
        }
        return $t;
    };

    $playerOut = fn(array $p) => [
        'id' => (int)$p['id'], 'first_name' => $p['first_name'], 'last_name' => $p['last_name'],
        'rating' => $p['rating'] !== null ? (int)$p['rating'] : null, 'club' => $p['club'],
        'online_handle' => $p['online_handle'], 'email' => $p['email'],
        'seed' => $p['seed'] !== null ? (int)$p['seed'] : null, 'status' => $p['status'],
        'registered_at' => $p['created_at'],
    ];
    $tournamentOut = fn(array $t) => [
        'id' => (int)$t['id'], 'name' => $t['name'], 'status' => $t['status'], 'system' => $t['system'],
        'mode' => $t['mode'], 'online_platform' => $t['online_platform'], 'location' => $t['location'],
        'time_control' => $t['time_control'], 'description' => $t['description'],
        'round_days' => (int)$t['round_days'], 'rounds_planned' => (int)$t['rounds_planned'],
        'counted_results' => (int)($t['counted_results'] ?? 4), 'start_date' => $t['start_date'],
        'is_public' => (bool)$t['is_public'], 'role' => $t['role'] ?? null,
        'archived_at' => $t['archived_at'] ?? null,
        'public_url' => BASE_URL . '/?page=tournament&id=' . (int)$t['id'],
        'manage_url' => BASE_URL . '/?page=tournament_manage&id=' . (int)$t['id'],
    ];

    switch ($action) {

        // ── Reads ──────────────────────────────────────────────────────────
        case 'me':
            apiOk(['id' => $userId, 'email' => $user['email'], 'first_name' => $user['first_name'],
                   'last_name' => $user['last_name'], 'organization' => $user['school_name']]);

        case 'tournaments':
            if ($param('archived')) {
                // Archived tournaments of this account (owner only)
                $all = array_map(fn($t) => $t + ['role' => 'owner'], getArchivedTournaments($userId));
            } else {
                $own = array_map(fn($t) => $t + ['role' => 'owner'], getOrganizerTournaments($userId));
                $all = array_merge($own, getAdministeredTournaments($userId));
            }
            apiOk(array_map(fn($t) => $tournamentOut($t) + [
                'player_count' => (int)$t['player_count'], 'current_round' => (int)$t['current_round'],
            ], $all));

        case 'tournament':
            $t = $loadTournament();
            $tid = (int)$t['id'];
            $last = getLastRound($tid);
            $next = $last ? (int)$last['number'] + 1 : 1;
            $absentNext = array_keys(getRoundAbsences($tid, $next));
            apiOk($tournamentOut($t) + [
                'players' => array_map($playerOut, getTournamentPlayers($tid)),
                'rounds' => array_map(fn($r) => [
                    'number' => (int)$r['number'], 'status' => $r['status'], 'starts_on' => $r['starts_on'],
                    'deadline' => $r['deadline'], 'games' => (int)$r['pairing_count'], 'pending' => (int)$r['pending_count'],
                ], getTournamentRounds($tid)),
                'next_round' => ['number' => $next, 'unavailable_player_ids' => $absentNext],
            ]);

        case 'standings':
            $t = $loadTournament();
            apiOk(array_map(fn($r) => [
                'rank' => (int)$r['rank'], 'player_id' => (int)$r['id'], 'name' => playerName($r),
                'points' => (float)$r['points'], 'best' => (float)$r['best'], 'games' => count($r['scores']),
                'average' => (float)$r['average'], 'wins' => (int)$r['wins'],
                'buchholz' => (float)$r['buchholz'], 'buchholz_cut1' => (float)$r['buchholz_cut1'],
                'sonneborn' => (float)$r['sonneborn'], 'status' => $r['status'],
                // dynamic system: tie-breaks on the BEST games, and which games they are
                'buchholz_best' => (float)$r['bu_best'], 'progressive' => (float)$r['progressive'],
                'best_games' => array_map(fn($g) => ['round' => $g['round'], 'opponent_id' => $g['opp'], 'score' => $g['score'], 'opponent_best' => $g['opp_best']], $r['best_games']),
            ], computeStandings((int)$t['id'], $t['system'])));

        case 'pairings':
            $t = $loadTournament();
            $rounds = getTournamentRounds((int)$t['id']);
            $number = (int)$param('round', $rounds ? end($rounds)['number'] : 0);
            $round = null;
            foreach ($rounds as $r) if ((int)$r['number'] === $number) $round = $r;
            if (!$round) throw new Exception('Round not found', 404);
            apiOk(['round' => $number, 'deadline' => $round['deadline'], 'status' => $round['status'],
                'pairings' => array_map(fn($g) => [
                    'pairing_id' => (int)$g['id'], 'board' => (int)$g['board'],
                    'white' => ['id' => (int)$g['white_player_id'], 'name' => trim($g['white_last_name'] . ' ' . $g['white_first_name'])],
                    'black' => $g['black_player_id'] === null ? null : ['id' => (int)$g['black_player_id'], 'name' => trim($g['black_last_name'] . ' ' . $g['black_first_name'])],
                    'result' => $g['result'], // 'game_url' => $g['game_url'], (not supported for now)
                ], getRoundPairings((int)$round['id']))]);

        case 'admins':
            $t = $loadTournament();
            apiOk(array_map(fn($a) => [
                'id' => (int)$a['id'], 'email' => $a['email'], 'status' => $a['status'],
                'name' => $a['first_name'] ? trim($a['first_name'] . ' ' . $a['last_name']) : null,
            ], getTournamentAdmins((int)$t['id'])));

        // ── Tournament ─────────────────────────────────────────────────────
        case 'tournament_create':
            $form = tournamentFormFromPost($input + ['is_public' => 1]);
            $id = createTournament($userId, $form);
            apiOk($tournamentOut(getManagedTournament($id, $userId)), 201);

        case 'tournament_update':
            $t = $loadTournament();
            // Partial update: missing fields keep their current value
            $current = tournamentFormDefaults();
            foreach ($current as $k => $_) $current[$k] = (string)($t[$k] ?? '');
            $merged = array_merge($current, array_intersect_key($input, $current));
            $merged['is_public'] = array_key_exists('is_public', $input) ? (int)(bool)$input['is_public'] : (int)$t['is_public'];
            updateTournament($t, tournamentFormFromPost($merged));
            apiOk($tournamentOut(getManagedTournament((int)$t['id'], $userId)));

        case 'tournament_delete':
            // First call: to the archive. On an archived tournament: deleted (soft).
            apiOk(['outcome' => deleteTournament($loadTournament())]);

        case 'tournament_restore':
            restoreTournament($loadTournament());
            apiOk(['restored' => true]);

        case 'tournament_finish':
            finishTournament($loadTournament());
            apiOk(['status' => 'finished']);

        case 'tournament_reopen':
            reopenTournament($loadTournament());
            apiOk(['reopened' => true]);

        // ── Players ────────────────────────────────────────────────────────
        case 'players_add':
            $t = $loadTournament();
            $list = $param('players');
            if (!is_array($list)) {
                $list = [$input]; // single player in the body
            }
            $ids = [];
            foreach ($list as $p) {
                if (!is_array($p)) throw new Exception('Each player must be an object');
                $ids[] = addTournamentPlayer($t, $p);
            }
            apiOk(['added' => count($ids), 'player_ids' => $ids], 201);

        case 'player_update':
            $t = $loadTournament();
            $pid = (int)$param('player_id', 0);
            $p = getTournamentPlayer($pid, (int)$t['id']);
            if (!$p) throw new Exception('Player not found', 404);
            updateTournamentPlayer((int)$t['id'], $pid, array_merge($p, array_intersect_key($input,
                array_flip(['first_name', 'last_name', 'email', 'rating', 'club', 'online_handle']))));
            apiOk($playerOut(getTournamentPlayer($pid, (int)$t['id'])));

        case 'player_remove':
            $t = $loadTournament();
            $outcome = removeTournamentPlayer((int)$t['id'], (int)$param('player_id', 0));
            apiOk(['outcome' => $outcome]);

        case 'player_reinstate':
            $t = $loadTournament();
            reinstateTournamentPlayer((int)$t['id'], (int)$param('player_id', 0));
            apiOk(['reinstated' => true]);

        case 'absence_set':
            $t = $loadTournament();
            if (!tournamentAllowsAbsences($t)) throw new Exception(__('tour_error_repair_not_allowed'));
            $last = getLastRound((int)$t['id']);
            $round = (int)$param('round', $last ? (int)$last['number'] + 1 : 1);
            setPlayerAbsence((int)$t['id'], (int)$param('player_id', 0), $round, (bool)$param('absent', true));
            apiOk(['round' => $round, 'unavailable_player_ids' => array_keys(getRoundAbsences((int)$t['id'], $round))]);

        // ── Rounds & results ───────────────────────────────────────────────
        case 'round_launch':
            $number = launchNextRound($loadTournament());
            apiOk(['round' => $number], 201);

        case 'round_cancel':
            cancelLastRound($loadTournament());
            apiOk(['cancelled' => true]);

        case 'round_regenerate':
            apiOk(regenerateCurrentRound($loadTournament()));

        case 'round_repair':
            $created = repairCurrentRound($loadTournament(), array_map('intval', (array)$param('absent', [])));
            apiOk(['new_games' => $created]);

        case 'results_set':
            $t = $loadTournament();
            $results = $param('results');
            if (!is_array($results)) throw new Exception('results must be a list of {pairing_id, result}');
            foreach ($results as $r) {
                $res = isset($r['result']) && $r['result'] !== '' ? (string)$r['result'] : null;
                // game_url is not supported for now and is ignored
                setPairingResult((int)$t['id'], (int)($r['pairing_id'] ?? 0), $res, null);
            }
            apiOk(['saved' => count($results)]);

        // ── Administrators (owner only) ────────────────────────────────────
        case 'admin_invite':
            $t = $loadTournament();
            $email = (string)$param('email', '');
            $token = inviteTournamentAdmin($t, $userId, $email);
            sendTournamentAdminInvite($email, $t['name'], instructorName($user), $token);
            apiOk(['invited' => strtolower(trim($email))], 201);

        case 'admin_revoke':
            revokeTournamentAdmin($loadTournament(), (int)$param('admin_id', 0));
            apiOk(['revoked' => true]);

        default:
            throw new Exception("Unknown action '$action'", 404);
    }

} catch (Throwable $e) {
    if ($e instanceof PDOException) {
        error_log('[api_v1] ' . $e->getMessage());
        apiRespond(500, ['ok' => false, 'error' => 'Internal error']);
    }
    $code = (int)$e->getCode();
    $status = in_array($code, [400, 401, 403, 404, 405], true) ? $code : 400;
    if (!($e instanceof Exception)) {
        $status = 500;
    }
    apiRespond($status, ['ok' => false, 'error' => $status === 500 ? 'Internal error' : $e->getMessage()]);
}
