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

// ── Vocabularies ─────────────────────────────────────────────────────────────

function tournamentSystems(): array {
    return [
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
        WHERE t.organizer_id = ? AND t.deleted_at IS NULL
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
        WHERE t.deleted_at IS NULL AND t.is_public = 1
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
        'running'  => $count("SELECT COUNT(*) FROM tournaments WHERE organizer_id = ? AND deleted_at IS NULL AND status = 'running'"),
        'total'    => $count("SELECT COUNT(*) FROM tournaments WHERE organizer_id = ? AND deleted_at IS NULL"),
        'players'  => $count("SELECT COUNT(*) FROM tournament_players p JOIN tournaments t ON t.id = p.tournament_id WHERE t.organizer_id = ? AND t.deleted_at IS NULL AND p.status = 'active'"),
        'pending'  => $count("
            SELECT COUNT(*) FROM tournament_pairings g
            JOIN tournament_rounds r ON r.id = g.round_id
            JOIN tournaments t ON t.id = g.tournament_id
            WHERE t.organizer_id = ? AND t.deleted_at IS NULL AND t.status = 'running'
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
    return max(1, (int)$tournament['rounds_planned']);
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

    $stmt = $db->prepare("UPDATE tournament_pairings SET result = ?, game_url = ?, result_at = ? WHERE id = ?");
    $stmt->execute([
        $result,
        ($gameUrl === null || $gameUrl === '') ? null : $gameUrl,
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

    $players = getTournamentPlayers($tournamentId, false);
    if (count($players) < 2) {
        throw new Exception(__('tour_error_few_players'));
    }

    $nextNumber = $last ? (int)$last['number'] + 1 : 1;

    $db = Database::get();
    $db->beginTransaction();
    try {
        // Seeds are frozen when the first round is launched (rating, then entry order)
        if ($nextNumber === 1) {
            assignSeeds($tournamentId);
            $players = getTournamentPlayers($tournamentId, false);
        }

        if ($tournament['system'] === 'round_robin') {
            $allPlayers = getTournamentPlayers($tournamentId, true);
            $seeded = array_values(array_filter($allPlayers, fn($p) => $p['seed'] !== null));
            $total  = tournamentTotalRounds($tournament, count($seeded));
            if ($nextNumber > $total) {
                throw new Exception(__('tour_error_no_more_rounds'));
            }
            $pairs = pairRoundRobin($seeded, $nextNumber);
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

        $stmt = $db->prepare("INSERT INTO tournament_rounds (tournament_id, number, status, starts_on, deadline, created_at) VALUES (?, ?, 'open', ?, ?, CURRENT_TIMESTAMP)");
        $stmt->execute([$tournamentId, $nextNumber, $startsOn, $deadline]);
        $roundId = (int)$db->lastInsertId();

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

        $played = !in_array($g['result'], ['+-', '-+', '0-0'], true);
        foreach ([[$w, $scores[0]], [$b, $scores[1]]] as [$id, $s]) {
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

    if ($system === null) {
        $t = getTournament($tournamentId);
        $system = $t['system'] ?? 'swiss';
    }

    $key = $system === 'round_robin'
        ? fn($r) => [$r['points'], $r['sonneborn'], $r['wins']]
        : fn($r) => [$r['points'], $r['buchholz_cut1'], $r['buchholz'], $r['sonneborn'], $r['wins']];

    $rows = array_values($rows);
    usort($rows, function ($a, $b) use ($key) {
        $c = $key($b) <=> $key($a);
        if ($c !== 0) return $c;
        return [(int)($a['seed'] ?? PHP_INT_MAX), $a['last_name']] <=> [(int)($b['seed'] ?? PHP_INT_MAX), $b['last_name']];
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
 * [playerId][roundNumber] = ['opp' => id|null, 'colour' => 'W'|'B'|null, 'score' => float|null]
 */
function playerRoundGrid(int $tournamentId): array {
    $grid = [];
    foreach (getAllPairings($tournamentId) as $g) {
        $r = (int)$g['round_number'];
        $w = (int)$g['white_player_id'];
        $scores = resultScores($g['result']);
        if ($g['black_player_id'] === null) {
            $grid[$w][$r] = ['opp' => null, 'colour' => null, 'score' => $scores[0] ?? null, 'result' => $g['result']];
            continue;
        }
        $b = (int)$g['black_player_id'];
        $grid[$w][$r] = ['opp' => $b, 'colour' => 'W', 'score' => $scores[0] ?? null, 'result' => $g['result']];
        $grid[$b][$r] = ['opp' => $w, 'colour' => 'B', 'score' => $scores[1] ?? null, 'result' => $g['result']];
    }
    return $grid;
}
