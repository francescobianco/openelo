<?php
/**
 * Tournament Platform - Domain logic
 *
 * Tournaments, players, rounds, pairings and standings.
 *
 * Main use case: the asynchronous tournament, one round per week. The
 * organizer launches a round, the pairings become public with a deadline
 * (launch date + round_days), players play offline or online on whatever
 * platform they like, the organizer records the results and launches the
 * next round.
 *
 * Write operations are always scoped to the organizer that owns the
 * tournament. Read operations used by the public pages only need the
 * tournament to be public.
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/tournament_admins.php';

// ── Vocabularies ─────────────────────────────────────────────────────────────

function tournamentSystems(): array {
    return [
        'dynamic'     => __('tour_system_dynamic'),
        'swiss'       => __('tour_system_swiss'),
        'round_robin' => __('tour_system_round_robin'),
    ];
}

function tournamentModes(): array {
    return [
        'offline' => __('tour_mode_offline'),
        'online'  => __('tour_mode_online'),
        'hybrid'  => __('tour_mode_hybrid'),
    ];
}

function tournamentStatusLabel(string $status): string {
    return __('tour_status_' . $status);
}

/**
 * Results the organizer can record, with their label.
 */
function tournamentResults(): array {
    return [
        '1-0'     => '1 - 0',
        '0-1'     => '0 - 1',
        '1/2-1/2' => '½ - ½',
        '+-'      => '+ - ' . __('tour_result_forfeit_short'),
        '-+'      => '- + ' . __('tour_result_forfeit_short'),
        '0-0'     => '0 - 0 ' . __('tour_result_forfeit_short'),
    ];
}

function resultLabel(?string $result): string {
    if ($result === null || $result === '') return '';
    if ($result === 'bye') return __('tour_bye');
    $labels = [
        '1-0' => '1 - 0', '0-1' => '0 - 1', '1/2-1/2' => '½ - ½',
        '+-' => '+ / -', '-+' => '- / +', '0-0' => '- / -',
    ];
    return $labels[$result] ?? $result;
}

/**
 * Points earned by [white, black] for a result, or null if not played yet.
 * A bye is worth one point (black is null).
 */
function resultScores(?string $result): ?array {
    switch ($result) {
        case '1-0':     case '+-': return [1.0, 0.0];
        case '0-1':     case '-+': return [0.0, 1.0];
        case '1/2-1/2':            return [0.5, 0.5];
        case '0-0':                return [0.0, 0.0];
        case 'bye':                return [1.0, null];
        default:                   return null;
    }
}

function formatPoints(float $points): string {
    $whole = floor($points);
    $half  = ($points - $whole) >= 0.5;
    if ($whole == 0 && $half) return '½';
    return ((int)$whole) . ($half ? '½' : '');
}

function playerName(array $player): string {
    return trim($player['last_name'] . ' ' . $player['first_name']);
}

function tournamentDate(?string $value): string {
    if (empty($value)) return __('common_not_set');
    $ts = strtotime($value);
    if (!$ts) return __('common_not_set');
    return date(getCurrentLang() === 'it' ? 'd/m/Y' : 'M j, Y', $ts);
}

// ── Tournaments ──────────────────────────────────────────────────────────────

function getOrganizerTournaments(int $organizerId): array {
    $db = Database::get();
    $stmt = $db->prepare("
        SELECT t.*,
            (SELECT COUNT(*) FROM tournament_players p WHERE p.tournament_id = t.id AND p.status = 'active') AS player_count,
            (SELECT MAX(number) FROM tournament_rounds r WHERE r.tournament_id = t.id) AS current_round
        FROM tournaments t
        WHERE t.organizer_id = ? AND t.deleted_at IS NULL AND t.archived_at IS NULL
        ORDER BY CASE t.status WHEN 'running' THEN 0 WHEN 'registration' THEN 1 ELSE 2 END, t.created_at DESC
    ");
    $stmt->execute([$organizerId]);
    return $stmt->fetchAll();
}

/**
 * Public tournaments for the landing page and the public listing.
 */
function getPublicTournaments(int $limit = 12, ?string $status = null): array {
    $db = Database::get();
    $sql = "
        SELECT t.*, i.first_name AS organizer_first_name, i.last_name AS organizer_last_name, i.school_name AS organizer_school,
            (SELECT COUNT(*) FROM tournament_players p WHERE p.tournament_id = t.id AND p.status = 'active') AS player_count,
            (SELECT MAX(number) FROM tournament_rounds r WHERE r.tournament_id = t.id) AS current_round
        FROM tournaments t
        JOIN instructors i ON i.id = t.organizer_id
        WHERE t.deleted_at IS NULL AND t.archived_at IS NULL AND t.is_public = 1
    ";
    $params = [];
    if ($status !== null) {
        $sql .= " AND t.status = ?";
        $params[] = $status;
    }
    $sql .= " ORDER BY CASE t.status WHEN 'running' THEN 0 WHEN 'registration' THEN 1 ELSE 2 END, t.created_at DESC LIMIT " . (int)$limit;
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll();
}

function getTournament(int $tournamentId): ?array {
    $db = Database::get();
    $stmt = $db->prepare("
        SELECT t.*, i.first_name AS organizer_first_name, i.last_name AS organizer_last_name, i.school_name AS organizer_school
        FROM tournaments t
        JOIN instructors i ON i.id = t.organizer_id
        WHERE t.id = ? AND t.deleted_at IS NULL
    ");
    $stmt->execute([$tournamentId]);
    return $stmt->fetch() ?: null;
}

/**
 * A tournament, only if it belongs to the given organizer.
 */
function getOwnedTournament(int $tournamentId, int $organizerId): ?array {
    $t = getTournament($tournamentId);
    return ($t && (int)$t['organizer_id'] === $organizerId) ? $t : null;
}

function getOrganizerStats(int $organizerId): array {
    $db = Database::get();
    $count = function (string $sql) use ($db, $organizerId) {
        $stmt = $db->prepare($sql);
        $stmt->execute([$organizerId]);
        return (int)$stmt->fetchColumn();
    };
    return [
        'running'  => $count("SELECT COUNT(*) FROM tournaments WHERE organizer_id = ? AND deleted_at IS NULL AND archived_at IS NULL AND status = 'running'"),
        'total'    => $count("SELECT COUNT(*) FROM tournaments WHERE organizer_id = ? AND deleted_at IS NULL AND archived_at IS NULL"),
        'players'  => $count("SELECT COUNT(*) FROM tournament_players p JOIN tournaments t ON t.id = p.tournament_id WHERE t.organizer_id = ? AND t.deleted_at IS NULL AND t.archived_at IS NULL AND p.status = 'active'"),
        'pending'  => $count("
            SELECT COUNT(*) FROM tournament_pairings g
            JOIN tournament_rounds r ON r.id = g.round_id
            JOIN tournaments t ON t.id = g.tournament_id
            WHERE t.organizer_id = ? AND t.deleted_at IS NULL AND t.archived_at IS NULL AND t.status = 'running'
              AND r.status = 'open' AND g.result IS NULL"),
    ];
}

/**
 * Number of rounds of the tournament: planned for a Swiss, implied by the
 * number of players for a round robin.
 */
function tournamentTotalRounds(array $tournament, ?int $playerCount = null): int {
    if ($tournament['system'] === 'round_robin') {
        if ($playerCount === null) {
            $playerCount = count(getTournamentPlayers((int)$tournament['id'], false));
        }
        if ($playerCount < 2) return 0;
        return $playerCount % 2 === 0 ? $playerCount - 1 : $playerCount;
    }
    if (($tournament['system'] ?? '') === 'dynamic') {
        return 0; // open-ended: the organizer finishes the tournament when they want
    }
    return max(1, (int)$tournament['rounds_planned']);
}

/**
 * Does the system support "sitting out" a round (absences)?
 * A round robin has a fixed schedule, so it does not.
 */
function tournamentAllowsAbsences(array $tournament): bool {
    return $tournament['system'] !== 'round_robin';
}

// ── Absences (a player sits out one round without leaving) ──────────────────

/**
 * Player ids absent from a given round.
 * @return array<int, true>
 */
function getRoundAbsences(int $tournamentId, int $roundNumber): array {
    $db = Database::get();
    $stmt = $db->prepare("SELECT player_id FROM tournament_absences WHERE tournament_id = ? AND round_number = ?");
    $stmt->execute([$tournamentId, $roundNumber]);
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) $out[(int)$id] = true;
    return $out;
}

/**
 * All absences of a tournament: [playerId][roundNumber] = true
 */
function getAllAbsences(int $tournamentId): array {
    $db = Database::get();
    $stmt = $db->prepare("SELECT player_id, round_number FROM tournament_absences WHERE tournament_id = ?");
    $stmt->execute([$tournamentId]);
    $out = [];
    foreach ($stmt->fetchAll() as $row) $out[(int)$row['player_id']][(int)$row['round_number']] = true;
    return $out;
}

function setPlayerAbsence(int $tournamentId, int $playerId, int $roundNumber, bool $absent): void {
    $db = Database::get();
    $db->prepare("DELETE FROM tournament_absences WHERE tournament_id = ? AND player_id = ? AND round_number = ?")
       ->execute([$tournamentId, $playerId, $roundNumber]);
    if ($absent) {
        $db->prepare("INSERT INTO tournament_absences (tournament_id, player_id, round_number, created_at) VALUES (?, ?, ?, CURRENT_TIMESTAMP)")
           ->execute([$tournamentId, $playerId, $roundNumber]);
    }
}

/**
 * Active players available for a round (not absent).
 */
function getAvailablePlayers(int $tournamentId, int $roundNumber): array {
    $absent = getRoundAbsences($tournamentId, $roundNumber);
    return array_values(array_filter(
        getTournamentPlayers($tournamentId, false),
        fn($p) => !isset($absent[(int)$p['id']])
    ));
}

/**
 * Create a tournament from a validated form (see tournamentFormFromPost()).
 */
function createTournament(int $organizerId, array $form): int {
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
    return (int)$db->lastInsertId();
}

/**
 * Update a tournament from a validated form. The system is locked once the
 * tournament has started.
 */
function updateTournament(array $tournament, array $form): void {
    if ($tournament['status'] !== 'registration') {
        $form['system'] = $tournament['system'];
    }
    $db = Database::get();
    $stmt = $db->prepare("
        UPDATE tournaments SET name = ?, description = ?, location = ?, mode = ?, online_platform = ?,
            system = ?, rounds_planned = ?, round_days = ?, time_control = ?, start_date = ?, is_public = ?,
            counted_results = ?, updated_at = CURRENT_TIMESTAMP
        WHERE id = ?
    ");
    $stmt->execute([
        $form['name'], $form['description'] ?: null, $form['location'] ?: null, $form['mode'],
        $form['online_platform'] ?: null, $form['system'], (int)$form['rounds_planned'],
        (int)$form['round_days'], $form['time_control'] ?: null, $form['start_date'] ?: null,
        (int)$form['is_public'], (int)$form['counted_results'], (int)$tournament['id'],
    ]);
}

/**
 * Delete (owner only), in two soft steps:
 *  - an active tournament goes to the archive (archived_at), returns 'archived'
 *  - an archived tournament is deleted (deleted_at), returns 'deleted'
 * Nothing is ever really removed from the database.
 */
function deleteTournament(array $tournament): string {
    if (($tournament['role'] ?? null) !== 'owner') {
        throw new Exception(__('tadm_error_owner_only'), 403);
    }
    $db = Database::get();
    if (empty($tournament['archived_at'])) {
        $db->prepare("UPDATE tournaments SET archived_at = CURRENT_TIMESTAMP WHERE id = ?")->execute([(int)$tournament['id']]);
        return 'archived';
    }
    $db->prepare("UPDATE tournaments SET deleted_at = CURRENT_TIMESTAMP WHERE id = ?")->execute([(int)$tournament['id']]);
    return 'deleted';
}

/**
 * Bring a tournament back from the archive (owner only).
 */
function restoreTournament(array $tournament): void {
    if (($tournament['role'] ?? null) !== 'owner') {
        throw new Exception(__('tadm_error_owner_only'), 403);
    }
    $db = Database::get();
    $db->prepare("UPDATE tournaments SET archived_at = NULL WHERE id = ?")->execute([(int)$tournament['id']]);
}

/**
 * Archived tournaments of an owner.
 */
function getArchivedTournaments(int $organizerId): array {
    $db = Database::get();
    $stmt = $db->prepare("
        SELECT t.*,
            (SELECT COUNT(*) FROM tournament_players p WHERE p.tournament_id = t.id AND p.status = 'active') AS player_count,
            (SELECT MAX(number) FROM tournament_rounds r WHERE r.tournament_id = t.id) AS current_round
        FROM tournaments t
        WHERE t.organizer_id = ? AND t.deleted_at IS NULL AND t.archived_at IS NOT NULL
        ORDER BY t.archived_at DESC
    ");
    $stmt->execute([$organizerId]);
    return $stmt->fetchAll();
}

// ── Players ──────────────────────────────────────────────────────────────────

function getTournamentPlayers(int $tournamentId, bool $includeWithdrawn = true): array {
    $db = Database::get();
    $sql = "SELECT * FROM tournament_players WHERE tournament_id = ?";
    if (!$includeWithdrawn) {
        $sql .= " AND status = 'active'";
    }
    $sql .= " ORDER BY CASE WHEN seed IS NULL THEN 1 ELSE 0 END, seed, COALESCE(rating, 0) DESC, last_name, first_name";
    $stmt = $db->prepare($sql);
    $stmt->execute([$tournamentId]);
    return $stmt->fetchAll();
}

function getTournamentPlayer(int $playerId, int $tournamentId): ?array {
    $db = Database::get();
    $stmt = $db->prepare("SELECT * FROM tournament_players WHERE id = ? AND tournament_id = ?");
    $stmt->execute([$playerId, $tournamentId]);
    return $stmt->fetch() ?: null;
}

function addTournamentPlayer(array $tournament, array $data): int {
    if ($tournament['status'] === 'finished') {
        throw new Exception(__('tour_error_finished'));
    }
    if ($tournament['system'] === 'round_robin' && $tournament['status'] === 'running') {
        throw new Exception(__('tour_error_rr_started'));
    }
    $first = trim($data['first_name'] ?? '');
    $last  = trim($data['last_name'] ?? '');
    if ($first === '' || $last === '') {
        throw new Exception(__('error_required'));
    }
    $rating = trim((string)($data['rating'] ?? ''));

    $db = Database::get();
    $stmt = $db->prepare("
        INSERT INTO tournament_players (tournament_id, first_name, last_name, email, rating, club, online_handle, student_id, status, created_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'active', CURRENT_TIMESTAMP)
    ");
    $stmt->execute([
        (int)$tournament['id'],
        $first,
        $last,
        trim($data['email'] ?? '') ?: null,
        $rating !== '' ? (int)$rating : null,
        trim($data['club'] ?? '') ?: null,
        trim($data['online_handle'] ?? '') ?: null,
        !empty($data['student_id']) ? (int)$data['student_id'] : null,
    ]);
    return (int)$db->lastInsertId();
}

function updateTournamentPlayer(int $tournamentId, int $playerId, array $data): void {
    $first = trim($data['first_name'] ?? '');
    $last  = trim($data['last_name'] ?? '');
    if ($first === '' || $last === '') {
        throw new Exception(__('error_required'));
    }
    $rating = trim((string)($data['rating'] ?? ''));
    $db = Database::get();
    $stmt = $db->prepare("
        UPDATE tournament_players
        SET first_name = ?, last_name = ?, email = ?, rating = ?, club = ?, online_handle = ?
        WHERE id = ? AND tournament_id = ?
    ");
    $stmt->execute([
        $first, $last,
        trim($data['email'] ?? '') ?: null,
        $rating !== '' ? (int)$rating : null,
        trim($data['club'] ?? '') ?: null,
        trim($data['online_handle'] ?? '') ?: null,
        $playerId, $tournamentId,
    ]);
}

function playerHasPairings(int $tournamentId, int $playerId): bool {
    $db = Database::get();
    $stmt = $db->prepare("SELECT COUNT(*) FROM tournament_pairings WHERE tournament_id = ? AND (white_player_id = ? OR black_player_id = ?)");
    $stmt->execute([$tournamentId, $playerId, $playerId]);
    return (int)$stmt->fetchColumn() > 0;
}

/**
 * Remove a player: hard delete if they never played (a typo in the entry
 * list), otherwise withdraw them so the history stays consistent.
 */
function removeTournamentPlayer(int $tournamentId, int $playerId): string {
    $db = Database::get();
    if (!playerHasPairings($tournamentId, $playerId)) {
        $stmt = $db->prepare("DELETE FROM tournament_players WHERE id = ? AND tournament_id = ?");
        $stmt->execute([$playerId, $tournamentId]);
        return 'deleted';
    }
    $stmt = $db->prepare("UPDATE tournament_players SET status = 'withdrawn', withdrawn_at = CURRENT_TIMESTAMP WHERE id = ? AND tournament_id = ?");
    $stmt->execute([$playerId, $tournamentId]);
    return 'withdrawn';
}

function reinstateTournamentPlayer(int $tournamentId, int $playerId): void {
    $db = Database::get();
    $stmt = $db->prepare("UPDATE tournament_players SET status = 'active', withdrawn_at = NULL WHERE id = ? AND tournament_id = ?");
    $stmt->execute([$playerId, $tournamentId]);
}

// ── Rounds & pairings ────────────────────────────────────────────────────────

function getTournamentRounds(int $tournamentId): array {
    $db = Database::get();
    $stmt = $db->prepare("
        SELECT r.*,
            (SELECT COUNT(*) FROM tournament_pairings g WHERE g.round_id = r.id) AS pairing_count,
            (SELECT COUNT(*) FROM tournament_pairings g WHERE g.round_id = r.id AND g.result IS NULL) AS pending_count
        FROM tournament_rounds r
        WHERE r.tournament_id = ?
        ORDER BY r.number
    ");
    $stmt->execute([$tournamentId]);
    return $stmt->fetchAll();
}

function getLastRound(int $tournamentId): ?array {
    $rounds = getTournamentRounds($tournamentId);
    return $rounds ? end($rounds) : null;
}

/**
 * Pairings of a round, with player names joined in.
 */
function getRoundPairings(int $roundId): array {
    $db = Database::get();
    $stmt = $db->prepare("
        SELECT g.*,
            w.first_name AS white_first_name, w.last_name AS white_last_name, w.rating AS white_rating, w.online_handle AS white_handle,
            b.first_name AS black_first_name, b.last_name AS black_last_name, b.rating AS black_rating, b.online_handle AS black_handle
        FROM tournament_pairings g
        JOIN tournament_players w ON w.id = g.white_player_id
        LEFT JOIN tournament_players b ON b.id = g.black_player_id
        WHERE g.round_id = ?
        ORDER BY CASE WHEN g.black_player_id IS NULL THEN 1 ELSE 0 END, g.board
    ");
    $stmt->execute([$roundId]);
    return $stmt->fetchAll();
}

function getAllPairings(int $tournamentId): array {
    $db = Database::get();
    $stmt = $db->prepare("
        SELECT g.*, r.number AS round_number
        FROM tournament_pairings g
        JOIN tournament_rounds r ON r.id = g.round_id
        WHERE g.tournament_id = ?
        ORDER BY r.number, g.board
    ");
    $stmt->execute([$tournamentId]);
    return $stmt->fetchAll();
}

function setPairingResult(int $tournamentId, int $pairingId, ?string $result, ?string $gameUrl): void {
    $db = Database::get();
    $stmt = $db->prepare("
        SELECT g.*, r.status AS round_status FROM tournament_pairings g
        JOIN tournament_rounds r ON r.id = g.round_id
        WHERE g.id = ? AND g.tournament_id = ?
    ");
    $stmt->execute([$pairingId, $tournamentId]);
    $pairing = $stmt->fetch();
    if (!$pairing) {
        throw new Exception(__('error_not_found'));
    }
    if ($pairing['black_player_id'] === null) {
        return; // a bye has nothing to record
    }
    if ($result !== null && !array_key_exists($result, tournamentResults())) {
        throw new Exception(__('tour_error_bad_result'));
    }
    if ($gameUrl !== null && $gameUrl !== '' && !preg_match('#^https?://#i', $gameUrl)) {
        throw new Exception(__('tour_error_bad_url'));
    }

    // $gameUrl === null leaves the stored link untouched (the link field is not offered for now)
    if ($gameUrl === null) {
        $stmt = $db->prepare("UPDATE tournament_pairings SET result = ?, result_at = ? WHERE id = ?");
        $stmt->execute([$result, $result !== null ? date('Y-m-d H:i:s') : null, $pairingId]);
        return;
    }
    $stmt = $db->prepare("UPDATE tournament_pairings SET result = ?, game_url = ?, result_at = ? WHERE id = ?");
    $stmt->execute([
        $result,
        $gameUrl === '' ? null : $gameUrl,
        $result !== null ? date('Y-m-d H:i:s') : null,
        $pairingId,
    ]);
}

/**
 * Launch the next round: checks, pairing, persistence.
 * Returns the new round number.
 */
function launchNextRound(array $tournament): int {
    $tournamentId = (int)$tournament['id'];

    if ($tournament['status'] === 'finished') {
        throw new Exception(__('tour_error_finished'));
    }

    $last = getLastRound($tournamentId);
    if ($last && (int)$last['pending_count'] > 0) {
        throw new Exception(__('tour_error_round_incomplete'));
    }

    $nextNumber = $last ? (int)$last['number'] + 1 : 1;

    $players = tournamentAllowsAbsences($tournament)
        ? getAvailablePlayers($tournamentId, $nextNumber)
        : getTournamentPlayers($tournamentId, false);
    if (count($players) < 2) {
        throw new Exception(__('tour_error_few_players'));
    }

    $db = Database::get();
    $db->beginTransaction();
    try {
        // Seeds are frozen when the first round is launched (rating, then entry order)
        if ($nextNumber === 1) {
            assignSeeds($tournamentId);
            $players = tournamentAllowsAbsences($tournament)
                ? getAvailablePlayers($tournamentId, $nextNumber)
                : getTournamentPlayers($tournamentId, false);
        }

        if ($tournament['system'] === 'round_robin') {
            $allPlayers = getTournamentPlayers($tournamentId, true);
            $seeded = array_values(array_filter($allPlayers, fn($p) => $p['seed'] !== null));
            $total  = tournamentTotalRounds($tournament, count($seeded));
            if ($nextNumber > $total) {
                throw new Exception(__('tour_error_no_more_rounds'));
            }
            $pairs = pairRoundRobin($seeded, $nextNumber);
        } elseif ($tournament['system'] === 'dynamic') {
            $pairs = pairDynamic($tournamentId, $players, $nextNumber);
        } else {
            $total = tournamentTotalRounds($tournament);
            if ($nextNumber > $total) {
                throw new Exception(__('tour_error_no_more_rounds'));
            }
            $pairs = pairSwiss($tournamentId, $players, $nextNumber);
        }

        // Close the previous round
        if ($last) {
            $stmt = $db->prepare("UPDATE tournament_rounds SET status = 'closed', closed_at = CURRENT_TIMESTAMP WHERE id = ?");
            $stmt->execute([(int)$last['id']]);
        }

        $days = max(1, (int)($tournament['round_days'] ?: 7));
        $startsOn = date('Y-m-d');
        $deadline = date('Y-m-d', strtotime("+{$days} days"));

        $stmt = $db->prepare("SELECT MAX(id) FROM tournament_players WHERE tournament_id = ?");
        $stmt->execute([$tournamentId]);
        $maxPlayerId = (int)$stmt->fetchColumn();

        $stmt = $db->prepare("INSERT INTO tournament_rounds (tournament_id, number, status, starts_on, deadline, max_player_id, created_at) VALUES (?, ?, 'open', ?, ?, ?, CURRENT_TIMESTAMP)");
        $stmt->execute([$tournamentId, $nextNumber, $startsOn, $deadline, $maxPlayerId]);
        $roundId = (int)$db->lastInsertId();

        // Absence is sticky: whoever is absent for this round stays absent for the
        // next one too, until marked present again
        $db->prepare("
            INSERT INTO tournament_absences (tournament_id, player_id, round_number, created_at)
            SELECT a.tournament_id, a.player_id, ?, CURRENT_TIMESTAMP
            FROM tournament_absences a
            WHERE a.tournament_id = ? AND a.round_number = ?
              AND NOT EXISTS (SELECT 1 FROM tournament_absences b
                              WHERE b.tournament_id = a.tournament_id AND b.player_id = a.player_id AND b.round_number = ?)
        ")->execute([$nextNumber + 1, $tournamentId, $nextNumber, $nextNumber + 1]);

        $insert = $db->prepare("
            INSERT INTO tournament_pairings (tournament_id, round_id, board, white_player_id, black_player_id, result, result_at, notes)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $board = 1;
        foreach ($pairs as $pair) {
            [$white, $black, $autoResult] = $pair + [null, null, null];
            $insert->execute([
                $tournamentId, $roundId, $board++, $white, $black, $autoResult,
                $autoResult !== null ? date('Y-m-d H:i:s') : null,
                $autoResult !== null ? 'auto' : null,
            ]);
        }

        $stmt = $db->prepare("UPDATE tournaments SET status = 'running', updated_at = CURRENT_TIMESTAMP WHERE id = ?");
        $stmt->execute([$tournamentId]);

        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }

    return $nextNumber;
}

/**
 * Undo the last round (only while no real result has been recorded):
 * useful after a late entry or a pairing mistake.
 */
function cancelLastRound(array $tournament): void {
    $tournamentId = (int)$tournament['id'];
    $last = getLastRound($tournamentId);
    if (!$last) {
        throw new Exception(__('error_not_found'));
    }
    $db = Database::get();
    $stmt = $db->prepare("SELECT COUNT(*) FROM tournament_pairings WHERE round_id = ? AND result IS NOT NULL AND black_player_id IS NOT NULL AND (notes IS NULL OR notes <> 'auto')");
    $stmt->execute([(int)$last['id']]);
    // Automatic forfeits against withdrawn players carry notes = 'auto' and do not block the undo
    if ((int)$stmt->fetchColumn() > 0) {
        throw new Exception(__('tour_error_round_has_results'));
    }

    $db->beginTransaction();
    try {
        $db->prepare("DELETE FROM tournament_pairings WHERE round_id = ?")->execute([(int)$last['id']]);
        $db->prepare("DELETE FROM tournament_rounds WHERE id = ?")->execute([(int)$last['id']]);

        // The cancelled round becomes the "next" one again: it takes the current
        // (sticky) absences, which were carried to the round after it
        $n = (int)$last['number'];
        $db->prepare("DELETE FROM tournament_absences WHERE tournament_id = ? AND round_number = ?")->execute([$tournamentId, $n]);
        $db->prepare("UPDATE tournament_absences SET round_number = ? WHERE tournament_id = ? AND round_number = ?")->execute([$n, $tournamentId, $n + 1]);

        // Re-open the previous round, or go back to registration
        $prev = getLastRound($tournamentId);
        if ($prev) {
            $db->prepare("UPDATE tournament_rounds SET status = 'open', closed_at = NULL WHERE id = ?")->execute([(int)$prev['id']]);
        } else {
            $db->prepare("UPDATE tournaments SET status = 'registration' WHERE id = ?")->execute([$tournamentId]);
            $db->prepare("UPDATE tournament_players SET seed = NULL WHERE tournament_id = ?")->execute([$tournamentId]);
        }
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
}

function finishTournament(array $tournament): void {
    $tournamentId = (int)$tournament['id'];
    $last = getLastRound($tournamentId);
    if (!$last) {
        throw new Exception(__('tour_error_no_rounds'));
    }
    if ((int)$last['pending_count'] > 0) {
        throw new Exception(__('tour_error_round_incomplete'));
    }
    $db = Database::get();
    $db->prepare("UPDATE tournament_rounds SET status = 'closed', closed_at = CURRENT_TIMESTAMP WHERE id = ? AND status = 'open'")->execute([(int)$last['id']]);
    $db->prepare("UPDATE tournaments SET status = 'finished', updated_at = CURRENT_TIMESTAMP WHERE id = ?")->execute([$tournamentId]);
}

function reopenTournament(array $tournament): void {
    $tournamentId = (int)$tournament['id'];
    $db = Database::get();
    $last = getLastRound($tournamentId);
    if ($last) {
        $db->prepare("UPDATE tournament_rounds SET status = 'open', closed_at = NULL WHERE id = ?")->execute([(int)$last['id']]);
    }
    $db->prepare("UPDATE tournaments SET status = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?")
       ->execute([$last ? 'running' : 'registration', $tournamentId]);
}

function assignSeeds(int $tournamentId): void {
    $db = Database::get();
    $stmt = $db->prepare("
        SELECT id FROM tournament_players
        WHERE tournament_id = ? AND status = 'active'
        ORDER BY COALESCE(rating, 0) DESC, created_at, id
    ");
    $stmt->execute([$tournamentId]);
    $update = $db->prepare("UPDATE tournament_players SET seed = ? WHERE id = ?");
    $seed = 1;
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $update->execute([$seed++, (int)$id]);
    }
}

// ── Pairing: round robin (Berger, circle method) ─────────────────────────────

/**
 * Pairings of round $round (1-based) for a round robin.
 * $players must be ordered by seed; the schedule depends only on seeds, so
 * each round can be generated on its own, week after week.
 * Games against a withdrawn player are recorded right away as forfeits.
 *
 * @return array<int, array{0:int,1:?int,2:?string}>
 */
function pairRoundRobin(array $players, int $round): array {
    $ids = array_map(fn($p) => (int)$p['id'], $players);
    $withdrawn = [];
    foreach ($players as $p) {
        if ($p['status'] !== 'active') $withdrawn[(int)$p['id']] = true;
    }
    if (count($ids) % 2 === 1) {
        $ids[] = null; // dummy: whoever meets it has the bye
    }
    $n = count($ids);
    $fixed = $ids[$n - 1];
    $rotating = array_slice($ids, 0, $n - 1);

    // Rotate the circle (round - 1) steps
    for ($i = 1; $i < $round; $i++) {
        array_unshift($rotating, array_pop($rotating));
    }

    $pairs = [];
    // Fixed player alternates colours round after round
    $pairs[] = ($round % 2 === 1) ? [$rotating[0], $fixed] : [$fixed, $rotating[0]];
    for ($i = 1; $i < $n / 2; $i++) {
        $a = $rotating[$i];
        $b = $rotating[$n - 1 - $i];
        $pairs[] = ($i % 2 === 1) ? [$b, $a] : [$a, $b];
    }

    $result = [];
    $byes = [];
    foreach ($pairs as [$white, $black]) {
        if ($white === null || $black === null) {
            $player = $white ?? $black;
            if (isset($withdrawn[$player])) continue; // nobody to give the bye to
            $byes[] = [$player, null, 'bye'];
            continue;
        }
        $auto = null;
        $wOut = isset($withdrawn[$white]);
        $bOut = isset($withdrawn[$black]);
        if ($wOut && $bOut) $auto = '0-0';
        elseif ($wOut)      $auto = '-+';
        elseif ($bOut)      $auto = '+-';
        $result[] = [$white, $black, $auto];
    }
    return array_merge($result, $byes);
}

// ── Pairing: Swiss ───────────────────────────────────────────────────────────

/**
 * Swiss pairing, Dutch flavour, kept deliberately readable:
 *  1. players are ranked by points, then rating, then seed;
 *  2. an odd player out gets the bye: the lowest ranked who has not had one;
 *  3. each player meets, in order of preference, the player sitting half a
 *     score group below them (top half vs bottom half), then the rest of the
 *     group, then lower groups (floaters);
 *  4. rematches are avoided with backtracking; only if that is impossible
 *     (tiny tournaments, many rounds) rematches are allowed;
 *  5. colours: the player with the larger colour imbalance gets the colour
 *     they need, then the alternation from the previous round.
 *
 * @return array<int, array{0:int,1:?int,2:?string}>
 */
function pairSwiss(int $tournamentId, array $players, int $roundNumber): array {
    $history = swissHistory($tournamentId);
    $standings = [];
    foreach (computeStandings($tournamentId) as $row) {
        $standings[(int)$row['id']] = (float)$row['points'];
    }

    $ranked = [];
    foreach ($players as $p) {
        $id = (int)$p['id'];
        $ranked[] = [
            'id'     => $id,
            'points' => $standings[$id] ?? 0.0,
            'rating' => (int)($p['rating'] ?? 0),
            'seed'   => (int)($p['seed'] ?? PHP_INT_MAX),
        ];
    }
    usort($ranked, function ($a, $b) {
        return [$b['points'], $b['rating'], $a['seed'], $a['id']] <=> [$a['points'], $a['rating'], $b['seed'], $b['id']];
    });

    // Bye candidates: from the bottom, those who never had a bye first
    $byeCandidates = [null];
    if (count($ranked) % 2 === 1) {
        $byeCandidates = [];
        $reversed = array_reverse($ranked);
        foreach ($reversed as $r) if (empty($history[$r['id']]['bye'])) $byeCandidates[] = $r['id'];
        foreach ($reversed as $r) if (!empty($history[$r['id']]['bye'])) $byeCandidates[] = $r['id'];
    }

    foreach ([false, true] as $allowRematch) {
        foreach ($byeCandidates as $byeId) {
            $pool = array_values(array_filter($ranked, fn($r) => $r['id'] !== $byeId));
            $budget = 200000;
            $pairs = swissPairPool($pool, $history, $allowRematch, $budget);
            if ($pairs !== null) {
                $out = [];
                foreach ($pairs as [$a, $b]) {
                    $out[] = swissColours($a, $b, $history, $roundNumber, count($out));
                }
                if ($byeId !== null) {
                    $out[] = [$byeId, null, 'bye'];
                }
                return $out;
            }
        }
    }
    throw new Exception(__('tour_error_pairing_failed'));
}

/**
 * Recursive pairing of an ordered pool. Returns list of [rankedA, rankedB]
 * (A ranked higher), or null if no valid pairing exists.
 */
function swissPairPool(array $pool, array $history, bool $allowRematch, int &$budget): ?array {
    if (empty($pool)) return [];
    if (--$budget <= 0) return null;

    $top = $pool[0];
    $rest = array_slice($pool, 1);

    // Size of top's score group within the pool, to find "half a group below"
    $groupSize = 0;
    foreach ($pool as $r) if ($r['points'] == $top['points']) $groupSize++;
    $offset = intdiv($groupSize, 2) - 1; // index in $rest of the ideal opponent

    $order = [];
    $groupCount = $groupSize - 1;
    if ($groupCount > 0) {
        $offset = max(0, min($offset, $groupCount - 1));
        for ($i = $offset; $i < $groupCount; $i++) $order[] = $i;
        for ($i = $offset - 1; $i >= 0; $i--) $order[] = $i;
    }
    for ($i = $groupCount; $i < count($rest); $i++) $order[] = $i;

    foreach ($order as $idx) {
        $opp = $rest[$idx];
        if (!$allowRematch && isset($history[$top['id']]['opponents'][$opp['id']])) continue;
        $remaining = $rest;
        array_splice($remaining, $idx, 1);
        $sub = swissPairPool($remaining, $history, $allowRematch, $budget);
        if ($sub !== null) {
            array_unshift($sub, [$top, $opp]);
            return $sub;
        }
        if ($budget <= 0) return null;
    }
    return null;
}

function swissColours(array $a, array $b, array $history, int $roundNumber, int $boardIndex): array {
    $ha = $history[$a['id']] ?? ['colours' => []];
    $hb = $history[$b['id']] ?? ['colours' => []];
    $diff = fn($h) => count(array_filter($h['colours'], fn($c) => $c === 'W')) - count(array_filter($h['colours'], fn($c) => $c === 'B'));
    $lastA = end($ha['colours']) ?: null;
    $lastB = end($hb['colours']) ?: null;
    $da = $diff($ha);
    $db = $diff($hb);

    if ($da !== $db) {
        $aWhite = $da < $db;
    } elseif ($lastA !== $lastB && $lastA !== null && $lastB !== null) {
        $aWhite = $lastA === 'B';
    } elseif ($lastA !== null) {
        $aWhite = $lastA === 'B';
    } else {
        // First round: alternate down the boards, top seed white on board 1
        $aWhite = $boardIndex % 2 === 0;
    }
    return $aWhite ? [$a['id'], $b['id'], null] : [$b['id'], $a['id'], null];
}

/**
 * Per player: opponents met, colour sequence, whether they had a bye.
 */
function swissHistory(int $tournamentId): array {
    $history = [];
    foreach (getAllPairings($tournamentId) as $g) {
        $w = (int)$g['white_player_id'];
        $history[$w] = $history[$w] ?? ['opponents' => [], 'colours' => [], 'bye' => false];
        if ($g['black_player_id'] === null) {
            $history[$w]['bye'] = true;
            continue;
        }
        $b = (int)$g['black_player_id'];
        $history[$b] = $history[$b] ?? ['opponents' => [], 'colours' => [], 'bye' => false];
        $history[$w]['opponents'][$b] = true;
        $history[$b]['opponents'][$w] = true;
        // Forfeits are not real games: they do not count for colours
        if (!in_array($g['result'], ['+-', '-+', '0-0'], true)) {
            $history[$w]['colours'][] = 'W';
            $history[$b]['colours'][] = 'B';
        }
    }
    return $history;
}

/**
 * Re-pair the round in progress, keeping every game that already has a
 * result. Useful when someone becomes unavailable mid-month.
 *
 * $absentIds: players to leave out of this round (stored as absences).
 * Players registered after the round was launched are not pulled in: new
 * entries start from the next round.
 */
function repairCurrentRound(array $tournament, array $absentIds): int {
    $tournamentId = (int)$tournament['id'];
    if ($tournament['status'] !== 'running' || !tournamentAllowsAbsences($tournament)) {
        throw new Exception(__('tour_error_repair_not_allowed'));
    }
    $round = getLastRound($tournamentId);
    if (!$round || $round['status'] !== 'open') {
        throw new Exception(__('tour_error_no_rounds'));
    }
    $roundId = (int)$round['id'];
    $number  = (int)$round['number'];

    $db = Database::get();
    $db->beginTransaction();
    try {
        // Absences of this round = exactly the ones ticked
        $db->prepare("DELETE FROM tournament_absences WHERE tournament_id = ? AND round_number = ?")->execute([$tournamentId, $number]);
        foreach (array_unique(array_map('intval', $absentIds)) as $pid) {
            setPlayerAbsence($tournamentId, $pid, $number, true);
        }

        // Drop the games not played yet
        $db->prepare("DELETE FROM tournament_pairings WHERE round_id = ? AND result IS NULL")->execute([$roundId]);

        // Who already has a game recorded in this round keeps it and is not re-paired
        $busy = [];
        $maxBoard = 0;
        foreach (getRoundPairings($roundId) as $g) {
            $busy[(int)$g['white_player_id']] = true;
            if ($g['black_player_id'] !== null) $busy[(int)$g['black_player_id']] = true;
            $maxBoard = max($maxBoard, (int)$g['board']);
        }

        // Registered after the launch? They start from the next round
        $maxPlayerId = $round['max_player_id'] !== null ? (int)$round['max_player_id'] : null;
        $launchedAt  = strtotime($round['created_at']);
        $players = array_values(array_filter(
            getAvailablePlayers($tournamentId, $number),
            fn($p) => !isset($busy[(int)$p['id']]) && ($maxPlayerId !== null
                ? (int)$p['id'] <= $maxPlayerId
                : strtotime($p['created_at']) <= $launchedAt)
        ));

        $pairs = [];
        if (count($players) >= 2) {
            $pairs = $tournament['system'] === 'dynamic'
                ? pairDynamic($tournamentId, $players, $number)
                : pairSwiss($tournamentId, $players, $number);
        }

        $insert = $db->prepare("
            INSERT INTO tournament_pairings (tournament_id, round_id, board, white_player_id, black_player_id, result, result_at)
            VALUES (?, ?, ?, ?, ?, ?, ?)
        ");
        $board = $maxBoard + 1;
        foreach ($pairs as $pair) {
            [$white, $black, $autoResult] = $pair + [null, null, null];
            $insert->execute([$tournamentId, $roundId, $board++, $white, $black, $autoResult,
                $autoResult !== null ? date('Y-m-d H:i:s') : null]);
        }
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
    return count($pairs);
}

// ── Pairing: asynchronous dynamic tournament ("svizzero aperto") ────────────

/**
 * Pairing of the dynamic system.
 *  1. available players are ranked as in the standings (best N results);
 *     newcomers without games sit by rating;
 *  2. neighbours meet: 1st-2nd, 3rd-4th, ... skipping rematches
 *     (backtracking, rematches only if unavoidable);
 *  3. no byes: with an odd number the last three form a "triangle", the
 *     middle one (the second-last) plays two games: 9th-10th and 10th-11th.
 *     If that would mean a rematch, the triangle moves up the ranking or
 *     another of the three plays twice;
 *  4. colours: balance + alternation, as in the Swiss; the player with two
 *     games gets one white and one black.
 *
 * @return array<int, array{0:int,1:?int,2:?string}>
 */
/**
 * "Rigenera turno": rebuild the open round after players changed state
 * (someone became absent, someone is present again), changing as little
 * as possible.
 *
 *  - games with a result stay as they are
 *  - games without a result stay too, if both players are still present;
 *    when some must be undone, the lowest boards go first, so the top of the
 *    pairings (the best scores) is preserved
 *  - the players left without a game are paired among themselves (neighbours
 *    in the standings, triangle if they are odd, or one of them joins a
 *    player who already has a game, from the bottom)
 *  - rematches only if nothing else works, as few as possible, with the
 *    colours reversed compared to their previous game
 *
 * Absences: the current state (the one shown in the Players tab).
 * New entries: players registered after the launch are included too, like
 * a last-minute change of attendance (the round's max_player_id moves up).
 * Returns ['kept' => n, 'removed' => n, 'created' => n, 'rematches' => n].
 */
function regenerateCurrentRound(array $tournament): array {
    $tournamentId = (int)$tournament['id'];
    if ($tournament['status'] !== 'running' || !tournamentAllowsAbsences($tournament)) {
        throw new Exception(__('tour_error_repair_not_allowed'));
    }
    $round = getLastRound($tournamentId);
    if (!$round || $round['status'] !== 'open') {
        throw new Exception(__('tour_error_no_rounds'));
    }
    $roundId = (int)$round['id'];
    $number  = (int)$round['number'];

    // Current absences (sticky state, stored on the next round)
    $absentNow = getRoundAbsences($tournamentId, $number + 1);

    // Ranking (BEST order) of everybody, used to order the pools
    $rankPos = [];
    foreach (computeStandings($tournamentId, 'dynamic') as $i => $row) $rankPos[(int)$row['id']] = $i;

    // Present players for this round
    $present = [];
    foreach (getTournamentPlayers($tournamentId, false) as $p) {
        $id = (int)$p['id'];
        if (!isset($absentNow[$id])) $present[$id] = true; // late entries included
    }

    // History of the previous rounds only (the current round is being rebuilt)
    $history = [];
    $lastColour = []; // [a][b] => colour of a in their most recent game
    foreach (getAllPairings($tournamentId) as $g) {
        if ((int)$g['round_number'] >= $number || $g['black_player_id'] === null) continue;
        $w = (int)$g['white_player_id']; $b = (int)$g['black_player_id'];
        foreach ([$w, $b] as $id) $history[$id] = $history[$id] ?? ['opponents' => [], 'colours' => [], 'bye' => false];
        $history[$w]['opponents'][$b] = true;
        $history[$b]['opponents'][$w] = true;
        if (!in_array($g['result'], ['+-', '-+', '0-0'], true)) {
            $history[$w]['colours'][] = 'W';
            $history[$b]['colours'][] = 'B';
        }
        $lastColour[$w][$b] = 'W';
        $lastColour[$b][$w] = 'B';
    }
    $met = fn(int $a, int $b) => isset($history[$a]['opponents'][$b]);

    // Current games: fixed (with a result) and candidates to keep (no result, both present)
    $fixed = []; $candidates = []; $toRemove = [];
    foreach (getRoundPairings($roundId) as $g) {
        if ($g['result'] !== null) { $fixed[] = $g; continue; }
        $w = (int)$g['white_player_id'];
        $b = $g['black_player_id'] !== null ? (int)$g['black_player_id'] : null;
        if ($b !== null && isset($present[$w]) && isset($present[$b])) $candidates[] = $g;
        else $toRemove[] = $g;
    }
    // Lowest boards are undone first
    usort($candidates, fn($x, $y) => (int)$x['board'] <=> (int)$y['board']);

    $degreeOf = function (array $games): array {
        $deg = [];
        foreach ($games as $g) {
            $deg[(int)$g['white_player_id']] = ($deg[(int)$g['white_player_id']] ?? 0) + 1;
            if ($g['black_player_id'] !== null) $deg[(int)$g['black_player_id']] = ($deg[(int)$g['black_player_id']] ?? 0) + 1;
        }
        return $deg;
    };

    $evenPresent = count($present) % 2 === 0;
    // The double round happens only once per player (previous rounds count)
    $hadDouble = dynamicDoubleHistory($tournamentId, $number);
    $solution = null;
    foreach ([true, false] as $onceOnly) {
    foreach ([false, true] as $allowRematch) {
        for ($undo = 0; $undo <= count($candidates); $undo++) {
            $kept = array_slice($candidates, 0, count($candidates) - $undo);
            $deg  = $degreeOf(array_merge($fixed, $kept));
            // With an even number of players nobody should play twice without need:
            // a kept unplayed game of a double player is undone (the lower one)
            if ($evenPresent) {
                for ($k = count($kept) - 1; $k >= 0; $k--) {
                    $w = (int)$kept[$k]['white_player_id']; $b = (int)$kept[$k]['black_player_id'];
                    if (($deg[$w] ?? 0) > 1 || ($deg[$b] ?? 0) > 1) {
                        array_splice($kept, $k, 1);
                        $deg = $degreeOf(array_merge($fixed, $kept));
                    }
                }
            }
            $free = [];
            foreach (array_keys($present) as $id) if (empty($deg[$id])) $free[] = ['id' => $id];
            usort($free, fn($x, $y) => ($rankPos[$x['id']] ?? PHP_INT_MAX) <=> ($rankPos[$y['id']] ?? PHP_INT_MAX));

            $new = regeneratePairFree($free, $history, $allowRematch, array_merge($fixed, $kept), $deg, $met, $onceOnly ? $hadDouble : []);
            if ($new !== null) { $solution = [$kept, $new]; break 3; }
        }
    }
    }
    if ($solution === null) throw new Exception(__('tour_error_pairing_failed'));
    [$kept, $newPairs] = $solution;

    // Colours: rematches reversed; a player joining someone who already plays
    // gets the opposite of that player's other colour; otherwise usual rules
    $roundColour = [];
    foreach (array_merge($fixed, $kept) as $g) {
        $roundColour[(int)$g['white_player_id']] = 'W';
        if ($g['black_player_id'] !== null) $roundColour[(int)$g['black_player_id']] = 'B';
    }
    $games = []; $rematches = 0;
    foreach ($newPairs as $i => [$a, $b, $kind]) {
        if ($met($a, $b)) {
            // rematch: colours reversed compared to their last game
            $rematches++;
            $game = ($lastColour[$a][$b] ?? 'B') === 'W' ? [$b, $a] : [$a, $b];
        } elseif (isset($roundColour[$a])) {
            // a already plays this round (triangle / join): the other colour
            $game = $roundColour[$a] === 'W' ? [$b, $a] : [$a, $b];
        } elseif (isset($roundColour[$b])) {
            $game = $roundColour[$b] === 'W' ? [$a, $b] : [$b, $a];
        } else {
            [$w, $bl] = swissColours(['id' => $a], ['id' => $b], $history, $number, $i);
            $game = [$w, $bl];
        }
        $games[] = $game;
        $roundColour[$game[0]] = 'W';
        $roundColour[$game[1]] = 'B';
    }

    $keepIds = [];
    foreach (array_merge($fixed, $kept) as $g) $keepIds[(int)$g['id']] = true;

    $db = Database::get();
    $db->beginTransaction();
    try {
        // Absences of this round = current state (not for whoever already has a result)
        $withResult = $degreeOf($fixed);
        $db->prepare("DELETE FROM tournament_absences WHERE tournament_id = ? AND round_number = ?")->execute([$tournamentId, $number]);
        foreach (array_keys($absentNow) as $pid) {
            if (empty($withResult[(int)$pid])) setPlayerAbsence($tournamentId, (int)$pid, $number, true);
        }

        $removed = 0;
        foreach (getRoundPairings($roundId) as $g) {
            if (!isset($keepIds[(int)$g['id']])) {
                $db->prepare("DELETE FROM tournament_pairings WHERE id = ? AND result IS NULL")->execute([(int)$g['id']]);
                $removed++;
            }
        }
        // Late entries now belong to this round
        $stmt = $db->prepare("SELECT MAX(id) FROM tournament_players WHERE tournament_id = ?");
        $stmt->execute([$tournamentId]);
        $db->prepare("UPDATE tournament_rounds SET max_player_id = ? WHERE id = ?")->execute([(int)$stmt->fetchColumn(), $roundId]);

        // Boards: kept games in their order, then the new ones
        $remaining = getRoundPairings($roundId);
        usort($remaining, fn($x, $y) => (int)$x['board'] <=> (int)$y['board']);
        $board = 1;
        foreach ($remaining as $g) {
            $db->prepare("UPDATE tournament_pairings SET board = ? WHERE id = ?")->execute([$board++, (int)$g['id']]);
        }
        $insert = $db->prepare("INSERT INTO tournament_pairings (tournament_id, round_id, board, white_player_id, black_player_id, result, result_at) VALUES (?, ?, ?, ?, ?, NULL, NULL)");
        foreach ($games as [$w, $b]) {
            $insert->execute([$tournamentId, $roundId, $board++, $w, $b]);
        }
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
    return ['kept' => count($fixed) + count($kept), 'removed' => $removed, 'created' => count($games), 'rematches' => $rematches];
}

/**
 * Pairs for the players left without a game in a regenerated round.
 * $free is ordered by ranking. Returns a list of [a, b, kind] (kind 'pair'
 * or 'join' = b already has a game this round), or null if impossible.
 */
function regeneratePairFree(array $free, array $history, bool $allowRematch, array $currentGames, array $deg, callable $met, array $noDouble = []): ?array {
    $n = count($free);
    if ($n === 0) return [];
    $asPairs = fn(array $pairs) => array_map(fn($p) => [$p[0]['id'], $p[1]['id'], 'pair'], $pairs);

    if ($n % 2 === 0) {
        $budget = 200000;
        $pairs = adjacentPairPool($free, $history, $allowRematch, $budget);
        return $pairs === null ? null : $asPairs($pairs);
    }

    // Odd: a triangle among the free players (from the bottom)...
    if ($n >= 3) {
        $triples = [];
        for ($i = 0; $i < $n; $i++) for ($d = $i + 1; $d < $n; $d++) for ($j = $d + 1; $j < $n; $j++) {
            $triples[] = [(3 * $n - 6) - ($i + $d + $j), $j - $i, $i, $d, $j];
        }
        sort($triples);
        $tried = 0;
        foreach ($triples as [, , $i, $d, $j]) {
            if (isset($noDouble[$free[$i]['id']], $noDouble[$free[$d]['id']], $noDouble[$free[$j]['id']])) continue;
            if (++$tried > 400) break;
            foreach ([[$i, $d, $j], [$d, $i, $j], [$i, $j, $d]] as [$u, $dd, $l]) {
                $upper = $free[$u]['id']; $double = $free[$dd]['id']; $lower = $free[$l]['id'];
                if (isset($noDouble[$double])) continue; // already had the double round
                if (!$allowRematch && ($met($double, $upper) || $met($double, $lower))) continue;
                $rest = [];
                foreach ($free as $k => $r) if ($k !== $i && $k !== $d && $k !== $j) $rest[] = $r;
                $budget = 20000;
                $pairs = adjacentPairPool($rest, $history, $allowRematch, $budget);
                if ($pairs !== null) {
                    return array_merge($asPairs($pairs), [[$upper, $double, 'pair'], [$double, $lower, 'pair']]);
                }
            }
        }
    }

    // ...or one free player joins a player who already has one game (lowest board first)
    $hosts = [];
    usort($currentGames, fn($x, $y) => (int)$y['board'] <=> (int)$x['board']);
    foreach ($currentGames as $g) {
        foreach ([(int)$g['black_player_id'], (int)$g['white_player_id']] as $h) {
            if ($h && ($deg[$h] ?? 0) === 1 && !in_array($h, $hosts, true)) $hosts[] = $h;
        }
    }
    for ($k = $n - 1; $k >= 0; $k--) {
        $lone = $free[$k]['id'];
        foreach ($hosts as $h) {
            if (isset($noDouble[$h])) continue; // the host would play twice: only once per tournament
            if (!$allowRematch && $met($lone, $h)) continue;
            $rest = $free; array_splice($rest, $k, 1);
            $budget = 20000;
            $pairs = adjacentPairPool($rest, $history, $allowRematch, $budget);
            if ($pairs !== null) return array_merge($asPairs($pairs), [[$lone, $h, 'join']]);
        }
    }
    return null;
}

/**
 * Players who already played two games in one round (triangle) before
 * $beforeRound: in a tournament the double round happens only once per player.
 */
function dynamicDoubleHistory(int $tournamentId, int $beforeRound): array {
    $count = [];
    foreach (getAllPairings($tournamentId) as $g) {
        $rn = (int)$g['round_number'];
        if ($rn >= $beforeRound || $g['black_player_id'] === null) continue;
        foreach ([(int)$g['white_player_id'], (int)$g['black_player_id']] as $id) {
            $count[$rn][$id] = ($count[$rn][$id] ?? 0) + 1;
        }
    }
    $had = [];
    foreach ($count as $players) foreach ($players as $id => $n) if ($n > 1) $had[$id] = true;
    return $had;
}

function pairDynamic(int $tournamentId, array $players, int $roundNumber): array {
    $available = [];
    foreach ($players as $p) $available[(int)$p['id']] = true;

    $ranked = [];
    foreach (computeStandings($tournamentId, 'dynamic') as $row) {
        if (isset($available[(int)$row['id']])) {
            $ranked[] = ['id' => (int)$row['id'], 'points' => (float)$row['best']];
        }
    }
    if (count($ranked) < 2) return [];

    $history = swissHistory($tournamentId);
    $n = count($ranked);
    $met = fn($a, $b) => isset($history[$a['id']]['opponents'][$b['id']]);
    // The double round happens only once per player; only if nobody else can
    // take it (last resort) a player gets it a second time
    $hadDouble = dynamicDoubleHistory($tournamentId, $roundNumber);

    foreach ([[true, false], [true, true], [false, false], [false, true]] as [$onceOnly, $allowRematch]) {
        if ($n % 2 === 0) {
            if (!$onceOnly) break; // nothing to relax with an even number
            $budget = 200000;
            $pairs = adjacentPairPool($ranked, $history, $allowRematch, $budget);
            if ($pairs !== null) {
                return dynamicColours($pairs, null, $history, $roundNumber);
            }
            continue;
        }

        // Odd: look for a triangle (i < d < j, d plays twice). Candidates are
        // tried from the bottom of the ranking upwards: first the last three
        // (the second-last plays twice), then triples further up.
        $triples = [];
        for ($i = 0; $i < $n; $i++) {
            for ($d = $i + 1; $d < $n; $d++) {
                for ($j = $d + 1; $j < $n; $j++) {
                    // distance from the ideal "last three", then prefer d = middle
                    $triples[] = [(3 * $n - 6) - ($i + $d + $j), $j - $i, $i, $d, $j];
                }
            }
        }
        sort($triples);
        $tried = 0;
        foreach ($triples as [, , $i, $d, $j]) {
            // triples where nobody may take the double round do not count towards the limit
            if ($onceOnly && isset($hadDouble[$ranked[$i]['id']], $hadDouble[$ranked[$d]['id']], $hadDouble[$ranked[$j]['id']])) continue;
            if (++$tried > 400) break;
            // A triple is also valid with a different player playing twice
            foreach ([[$i, $d, $j], [$d, $i, $j], [$i, $j, $d]] as [$u, $dd, $l]) {
                $upper = $ranked[$u]; $double = $ranked[$dd]; $lower = $ranked[$l];
                if ($onceOnly && isset($hadDouble[$double['id']])) continue;
                if (!$allowRematch && ($met($double, $upper) || $met($double, $lower))) continue;
                $rest = [];
                foreach ($ranked as $k => $r) if ($k !== $i && $k !== $d && $k !== $j) $rest[] = $r;
                $budget = 20000;
                $pairs = adjacentPairPool($rest, $history, $allowRematch, $budget);
                if ($pairs !== null) {
                    return dynamicColours($pairs, [$upper, $double, $lower], $history, $roundNumber);
                }
            }
        }
    }
    throw new Exception(__('tour_error_pairing_failed'));
}

/**
 * Neighbour pairing of an ordered pool: the top player meets the closest
 * player below them they have not met yet. null if impossible.
 */
function adjacentPairPool(array $pool, array $history, bool $allowRematch, int &$budget): ?array {
    if (empty($pool)) return [];
    if (--$budget <= 0) return null;
    $top  = $pool[0];
    $rest = array_slice($pool, 1);
    // Nearest opponent first; when rematches are allowed, new opponents still
    // come before old ones, so rematches stay as few as possible
    $order = array_keys($rest);
    if ($allowRematch) {
        usort($order, fn($x, $y) => [isset($history[$top['id']]['opponents'][$rest[$x]['id']]), $x]
                                 <=> [isset($history[$top['id']]['opponents'][$rest[$y]['id']]), $y]);
    }
    foreach ($order as $idx) {
        $opp = $rest[$idx];
        if (!$allowRematch && isset($history[$top['id']]['opponents'][$opp['id']])) continue;
        $remaining = $rest;
        array_splice($remaining, $idx, 1);
        $sub = adjacentPairPool($remaining, $history, $allowRematch, $budget);
        if ($sub !== null) {
            array_unshift($sub, [$top, $opp]);
            return $sub;
        }
        if ($budget <= 0) return null;
    }
    return null;
}

/**
 * Colours for neighbour pairs, plus the triangle [upper, double, lower]
 * (the player with two games gets one white and one black).
 */
function dynamicColours(array $pairs, ?array $triangle, array $history, int $roundNumber): array {
    $out = [];
    foreach ($pairs as [$a, $b]) {
        $out[] = swissColours($a, $b, $history, $roundNumber, count($out));
    }
    if ($triangle !== null) {
        [$upper, $double, $lower] = $triangle;
        $first = swissColours($upper, $double, $history, $roundNumber, count($out));
        $out[] = $first;
        $doubleWasWhite = $first[0] === $double['id'];
        $out[] = $doubleWasWhite ? [$lower['id'], $double['id'], null] : [$double['id'], $lower['id'], null];
    }
    return $out;
}

// ── Standings ────────────────────────────────────────────────────────────────

/**
 * Standings with tie-breaks. Only recorded results count.
 *  - Swiss: points, Buchholz Cut 1, Buchholz, Sonneborn-Berger, wins
 *  - Round robin: points, Sonneborn-Berger, wins
 */
function computeStandings(int $tournamentId, ?string $system = null): array {
    $players = getTournamentPlayers($tournamentId, true);
    $rows = [];
    foreach ($players as $p) {
        $rows[(int)$p['id']] = $p + [
            'points' => 0.0, 'games' => 0, 'wins' => 0, 'draws' => 0, 'losses' => 0,
            'opponents' => [], // [opponentId, myScore]
            'buchholz' => 0.0, 'buchholz_cut1' => 0.0, 'sonneborn' => 0.0, 'rank' => 0,
            'scores' => [], 'best' => 0.0, 'average' => 0.0, 'counted' => 0,
            // Dynamic system: every game with an opponent, the N games that make
            // up BEST, and the two tie-breaks computed on those same games
            'results' => [], 'best_games' => [], 'bu_best' => 0.0, 'progressive' => 0.0,
        ];
    }

    foreach (getAllPairings($tournamentId) as $g) {
        $scores = resultScores($g['result']);
        if ($scores === null) continue;
        $w = (int)$g['white_player_id'];
        if (!isset($rows[$w])) continue;

        if ($g['black_player_id'] === null) {
            $rows[$w]['points'] += $scores[0];
            continue;
        }
        $b = (int)$g['black_player_id'];
        if (!isset($rows[$b])) continue;

        $rows[$w]['points'] += $scores[0];
        $rows[$b]['points'] += $scores[1];
        $rows[$w]['opponents'][] = [$b, $scores[0]];
        $rows[$b]['opponents'][] = [$w, $scores[1]];
        $rn = (int)$g['round_number'];
        $rows[$w]['results'][] = ['opp' => $b, 'score' => (float)$scores[0], 'round' => $rn, 'result' => $g['result'], 'colour' => 'W'];
        $rows[$b]['results'][] = ['opp' => $w, 'score' => (float)$scores[1], 'round' => $rn, 'result' => $g['result'], 'colour' => 'B'];

        $played = !in_array($g['result'], ['+-', '-+', '0-0'], true);
        foreach ([[$w, $scores[0]], [$b, $scores[1]]] as [$id, $s]) {
            $rows[$id]['scores'][] = $s;
            if ($played) $rows[$id]['games']++;
            if ($s == 1.0) $rows[$id]['wins']++;
            elseif ($s == 0.5) $rows[$id]['draws']++;
            else $rows[$id]['losses']++;
        }
    }

    foreach ($rows as $id => &$row) {
        $oppPoints = [];
        foreach ($row['opponents'] as [$oppId, $myScore]) {
            $op = $rows[$oppId]['points'];
            $oppPoints[] = $op;
            $row['sonneborn'] += $op * $myScore;
        }
        $row['buchholz'] = array_sum($oppPoints);
        if (count($oppPoints) > 1) {
            $row['buchholz_cut1'] = $row['buchholz'] - min($oppPoints);
        } else {
            $row['buchholz_cut1'] = $row['buchholz'];
        }
    }
    unset($row);

    $t = getTournament($tournamentId);
    if ($system === null) {
        $system = $t['system'] ?? 'swiss';
    }

    // Dynamic system: only the best N results count (N = counted_results)
    $countedResults = max(1, (int)($t['counted_results'] ?? 4));
    foreach ($rows as &$row) {
        $sorted = $row['scores'];
        rsort($sorted);
        $best = array_slice($sorted, 0, $countedResults);
        $row['best']    = (float)array_sum($best);
        $row['counted'] = count($best);
        $row['average'] = count($row['scores']) ? round(array_sum($row['scores']) / count($row['scores']), 4) : 0.0;
    }
    unset($row);

    // Dynamic system: which N games make up BEST, and the tie-breaks on them.
    //  - BEST: the N highest scores (the most points possible)
    //  - among games with the same score, the ones against the strongest
    //    opponents count (opponent's BEST, then opponent's total, then earlier round)
    //  - Buchholz: sum of the BEST of the opponents of those N games
    //  - Progressive score: running total of those N games in round order, summed
    foreach ($rows as &$row) {
        $games = $row['results'];
        foreach ($games as &$g) {
            $g['opp_best']   = (float)$rows[$g['opp']]['best'];
            $g['opp_points'] = (float)$rows[$g['opp']]['points'];
        }
        unset($g);
        usort($games, fn($a, $b) => [$b['score'], $b['opp_best'], $b['opp_points'], $a['round']]
                                <=> [$a['score'], $a['opp_best'], $a['opp_points'], $b['round']]);
        $chosen = array_slice($games, 0, $countedResults);
        usort($chosen, fn($a, $b) => $a['round'] <=> $b['round']);
        $running = 0.0; $progressive = 0.0; $bu = 0.0;
        foreach ($chosen as $g) {
            $running += $g['score'];
            $progressive += $running;
            $bu += $g['opp_best'];
        }
        $row['best_games']  = $chosen;
        $row['bu_best']     = $bu;
        $row['progressive'] = $progressive;
    }
    unset($row);

    if ($system === 'dynamic') {
        // Tie-breaks: Buchholz, then progressive score, both on the BEST games
        // (was, provisional: average per game, then wins)
        $key = fn($r) => [$r['best'], $r['bu_best'], $r['progressive']];
    } elseif ($system === 'round_robin') {
        $key = fn($r) => [$r['points'], $r['sonneborn'], $r['wins']];
    } else {
        $key = fn($r) => [$r['points'], $r['buchholz_cut1'], $r['buchholz'], $r['sonneborn'], $r['wins']];
    }

    $rows = array_values($rows);
    usort($rows, function ($a, $b) use ($key) {
        $c = $key($b) <=> $key($a);
        if ($c !== 0) return $c;
        // Same score: seed, then rating (late entries have no seed), then name
        return [(int)($a['seed'] ?? PHP_INT_MAX), -(int)($a['rating'] ?? 0), $a['last_name']]
           <=> [(int)($b['seed'] ?? PHP_INT_MAX), -(int)($b['rating'] ?? 0), $b['last_name']];
    });

    $prev = null;
    foreach ($rows as $i => &$row) {
        $k = $key($row);
        $row['rank'] = ($prev !== null && $prev['key'] == $k) ? $prev['rank'] : $i + 1;
        $prev = ['key' => $k, 'rank' => $row['rank']];
    }
    unset($row);

    return $rows;
}

/**
 * Round-by-round results of each player, for the crosstable-style grid:
 * [playerId][roundNumber] = list of ['opp' => id|null, 'colour' => 'W'|'B'|null, 'score' => float|null]
 * (a list, because in the dynamic system a player can play twice in a round)
 */
function playerRoundGrid(int $tournamentId): array {
    $grid = [];
    foreach (getAllPairings($tournamentId) as $g) {
        $r = (int)$g['round_number'];
        $w = (int)$g['white_player_id'];
        $scores = resultScores($g['result']);
        if ($g['black_player_id'] === null) {
            $grid[$w][$r][] = ['opp' => null, 'colour' => null, 'score' => $scores[0] ?? null, 'result' => $g['result']];
            continue;
        }
        $b = (int)$g['black_player_id'];
        $grid[$w][$r][] = ['opp' => $b, 'colour' => 'W', 'score' => $scores[0] ?? null, 'result' => $g['result']];
        $grid[$b][$r][] = ['opp' => $w, 'colour' => 'B', 'score' => $scores[1] ?? null, 'result' => $g['result']];
    }
    return $grid;
}
