<?php
/**
 * Tournament Platform - Administrators of a tournament
 *
 * Roles on a tournament:
 *   owner  the creator (tournaments.organizer_id): everything
 *   admin  invited by the owner: everything except deleting the tournament
 *          and inviting / removing administrators
 *
 * Invitations are sent by email and accepted by an account registered with
 * that same email address (from the link, or from the dashboard).
 */

require_once __DIR__ . '/db.php';

/**
 * Role of a user on a tournament: 'owner', 'admin' or null.
 */
function tournamentRole(array $tournament, ?int $userId): ?string {
    if ($userId === null) return null;
    if ((int)$tournament['organizer_id'] === $userId) return 'owner';
    $db = Database::get();
    $stmt = $db->prepare("SELECT 1 FROM tournament_admins WHERE tournament_id = ? AND instructor_id = ? AND status = 'active'");
    $stmt->execute([(int)$tournament['id'], $userId]);
    return $stmt->fetchColumn() ? 'admin' : null;
}

/**
 * The tournament if the user can manage it (owner or admin), with
 * $tournament['role'] set; null otherwise.
 */
function getManagedTournament(int $tournamentId, int $userId): ?array {
    $t = getTournament($tournamentId);
    if (!$t) return null;
    $role = tournamentRole($t, $userId);
    if ($role === null) return null;
    // Archived: only the owner sees it (to restore or delete it)
    if (!empty($t['archived_at']) && $role !== 'owner') return null;
    $t['role'] = $role;
    return $t;
}

function getTournamentAdmins(int $tournamentId): array {
    $db = Database::get();
    $stmt = $db->prepare("
        SELECT a.*, i.first_name, i.last_name
        FROM tournament_admins a
        LEFT JOIN instructors i ON i.id = a.instructor_id
        WHERE a.tournament_id = ? AND a.status IN ('pending', 'active')
        ORDER BY a.status, a.created_at
    ");
    $stmt->execute([$tournamentId]);
    return $stmt->fetchAll();
}

/**
 * Invite an administrator (owner only). Returns the invitation token.
 */
function inviteTournamentAdmin(array $tournament, int $ownerId, string $email): string {
    if ($tournament['role'] !== 'owner') {
        throw new Exception(__('tadm_error_owner_only'), 403);
    }
    $email = strtolower(trim($email));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        throw new Exception(__('tadm_error_bad_email'));
    }
    $db = Database::get();

    $stmt = $db->prepare("SELECT LOWER(email) FROM instructors WHERE id = ?");
    $stmt->execute([$ownerId]);
    if ($stmt->fetchColumn() === $email) {
        throw new Exception(__('tadm_error_self'));
    }

    $stmt = $db->prepare("SELECT id FROM tournament_admins WHERE tournament_id = ? AND LOWER(email) = ? AND status IN ('pending', 'active')");
    $stmt->execute([(int)$tournament['id'], $email]);
    if ($stmt->fetchColumn()) {
        throw new Exception(__('tadm_error_already'));
    }

    $token = bin2hex(random_bytes(24));
    $stmt = $db->prepare("
        INSERT INTO tournament_admins (tournament_id, email, token, status, invited_by, created_at)
        VALUES (?, ?, ?, 'pending', ?, CURRENT_TIMESTAMP)
    ");
    $stmt->execute([(int)$tournament['id'], $email, $token, $ownerId]);
    return $token;
}

function revokeTournamentAdmin(array $tournament, int $adminRowId): void {
    if ($tournament['role'] !== 'owner') {
        throw new Exception(__('tadm_error_owner_only'), 403);
    }
    $db = Database::get();
    $stmt = $db->prepare("UPDATE tournament_admins SET status = 'revoked', revoked_at = CURRENT_TIMESTAMP WHERE id = ? AND tournament_id = ?");
    $stmt->execute([$adminRowId, (int)$tournament['id']]);
}

/**
 * Accept an invitation: the logged-in account must use the invited email.
 * Returns the tournament id.
 */
function acceptTournamentAdminInvite(string $token, array $user): int {
    $db = Database::get();
    $stmt = $db->prepare("SELECT * FROM tournament_admins WHERE token = ? AND status = 'pending'");
    $stmt->execute([$token]);
    $invite = $stmt->fetch();
    if (!$invite) {
        throw new Exception(__('tadm_error_invalid_invite'));
    }
    if (strtolower(trim($user['email'])) !== strtolower($invite['email'])) {
        throw new Exception(sprintf(__('tadm_error_wrong_account'), $invite['email']));
    }
    $stmt = $db->prepare("UPDATE tournament_admins SET status = 'active', instructor_id = ?, accepted_at = CURRENT_TIMESTAMP WHERE id = ?");
    $stmt->execute([(int)$user['id'], (int)$invite['id']]);
    return (int)$invite['tournament_id'];
}

/**
 * Pending invitations addressed to this account's email (for the dashboard).
 */
function getPendingInvitesFor(array $user): array {
    $db = Database::get();
    $stmt = $db->prepare("
        SELECT a.*, t.name AS tournament_name, i.first_name AS inviter_first_name, i.last_name AS inviter_last_name
        FROM tournament_admins a
        JOIN tournaments t ON t.id = a.tournament_id AND t.deleted_at IS NULL AND t.archived_at IS NULL
        JOIN instructors i ON i.id = a.invited_by
        WHERE LOWER(a.email) = ? AND a.status = 'pending'
        ORDER BY a.created_at DESC
    ");
    $stmt->execute([strtolower(trim($user['email']))]);
    return $stmt->fetchAll();
}

/**
 * Tournaments the user administers (not owns), shaped like
 * getOrganizerTournaments() rows.
 */
function getAdministeredTournaments(int $userId): array {
    $db = Database::get();
    $stmt = $db->prepare("
        SELECT t.*,
            (SELECT COUNT(*) FROM tournament_players p WHERE p.tournament_id = t.id AND p.status = 'active') AS player_count,
            (SELECT MAX(number) FROM tournament_rounds r WHERE r.tournament_id = t.id) AS current_round
        FROM tournaments t
        JOIN tournament_admins a ON a.tournament_id = t.id AND a.status = 'active' AND a.instructor_id = ?
        WHERE t.deleted_at IS NULL AND t.archived_at IS NULL
        ORDER BY CASE t.status WHEN 'running' THEN 0 WHEN 'registration' THEN 1 ELSE 2 END, t.created_at DESC
    ");
    $stmt->execute([$userId]);
    $rows = $stmt->fetchAll();
    foreach ($rows as &$r) $r['role'] = 'admin';
    return $rows;
}
