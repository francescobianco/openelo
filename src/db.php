<?php
/**
 * OpenElo - Database Layer
 */

require_once __DIR__ . '/config.php';

// Schema version - increment this when schema changes
define('DB_SCHEMA_VERSION', 3);

// Reminder rate limiting constants
define('REMINDER_RATE_LIMIT_COUNT', 5);      // Max reminders per minute
define('REMINDER_RATE_LIMIT_WINDOW', 60);    // Window in seconds (1 minute)
define('REMINDER_COOLDOWN_SECONDS', 900);    // Cooldown in seconds (15 minutes)

class Database {
    private static ?PDO $pdo = null;

    public static function get(): PDO {
        if (self::$pdo === null) {
            if (DB_TYPE === 'mysql') {
                $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
                    DB_HOST, DB_PORT, DB_NAME);
                // Connect timeout: if MySQL does not answer, fail fast instead of
                // leaving the PHP process hanging (and piling up requests)
                self::$pdo = new PDO($dsn, DB_USER, DB_PASSWORD, [PDO::ATTR_TIMEOUT => 5]);
                $needsInit = false; // MySQL migrations handled separately
            } else {
                // SQLite
                $dir = dirname(DB_PATH);
                if (!is_dir($dir)) {
                    mkdir($dir, 0755, true);
                }

                $needsInit = !file_exists(DB_PATH);
                self::$pdo = new PDO('sqlite:' . DB_PATH);
            }

            self::$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            self::$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        }
        return self::$pdo;
    }

    private static function getSchemaVersion(): int {
        try {
            $result = self::$pdo->query("SELECT version FROM schema_version LIMIT 1");
            $row = $result->fetch();
            return $row ? (int)$row['version'] : 0;
        } catch (PDOException $e) {
            return 0;
        }
    }

    private static function resetDatabase(): void {
        // Drop all tables
        $tables = self::$pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'")->fetchAll();
        foreach ($tables as $table) {
            self::$pdo->exec("DROP TABLE IF EXISTS " . $table['name']);
        }
    }

    private static function init(): void {
        $sql = "
        -- Circuits
        CREATE TABLE IF NOT EXISTS circuits (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL,
            owner_email TEXT NOT NULL,
            confirmed INTEGER DEFAULT 0,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP
        );

        -- Clubs (requires circuit on creation)
        CREATE TABLE IF NOT EXISTS clubs (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL,
            president_email TEXT NOT NULL,
            president_confirmed INTEGER DEFAULT 0,
            confirmed INTEGER DEFAULT 0,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP
        );

        -- Circuit-Club membership (with double confirmation)
        CREATE TABLE IF NOT EXISTS circuit_clubs (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            circuit_id INTEGER NOT NULL,
            club_id INTEGER NOT NULL,
            club_confirmed INTEGER DEFAULT 0,
            circuit_confirmed INTEGER DEFAULT 0,
            is_primary INTEGER DEFAULT 0,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (circuit_id) REFERENCES circuits(id),
            FOREIGN KEY (club_id) REFERENCES clubs(id),
            UNIQUE(circuit_id, club_id)
        );

        -- Players (with double confirmation: player + president)
        CREATE TABLE IF NOT EXISTS players (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            first_name TEXT NOT NULL,
            last_name TEXT NOT NULL,
            email TEXT NOT NULL UNIQUE,
            club_id INTEGER NOT NULL,
            player_confirmed INTEGER DEFAULT 0,
            president_confirmed INTEGER DEFAULT 0,
            confirmed INTEGER DEFAULT 0,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (club_id) REFERENCES clubs(id)
        );

        -- Player club change requests
        CREATE TABLE IF NOT EXISTS club_transfers (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            player_id INTEGER NOT NULL,
            from_club_id INTEGER,
            to_club_id INTEGER NOT NULL,
            player_confirmed INTEGER DEFAULT 0,
            president_confirmed INTEGER DEFAULT 0,
            completed INTEGER DEFAULT 0,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (player_id) REFERENCES players(id),
            FOREIGN KEY (from_club_id) REFERENCES clubs(id),
            FOREIGN KEY (to_club_id) REFERENCES clubs(id)
        );

        -- Ratings (per player per circuit)
        CREATE TABLE IF NOT EXISTS ratings (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            player_id INTEGER NOT NULL,
            circuit_id INTEGER NOT NULL,
            rating INTEGER DEFAULT " . ELO_START . ",
            games_played INTEGER DEFAULT 0,
            FOREIGN KEY (player_id) REFERENCES players(id),
            FOREIGN KEY (circuit_id) REFERENCES circuits(id),
            UNIQUE(player_id, circuit_id)
        );

        -- Matches
        CREATE TABLE IF NOT EXISTS matches (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            circuit_id INTEGER NOT NULL,
            white_player_id INTEGER NOT NULL,
            black_player_id INTEGER NOT NULL,
            result TEXT NOT NULL,
            white_confirmed INTEGER DEFAULT 0,
            black_confirmed INTEGER DEFAULT 0,
            president_confirmed INTEGER DEFAULT 0,
            rating_applied INTEGER DEFAULT 0,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (circuit_id) REFERENCES circuits(id),
            FOREIGN KEY (white_player_id) REFERENCES players(id),
            FOREIGN KEY (black_player_id) REFERENCES players(id)
        );

        -- Confirmations (unified token system)
        CREATE TABLE IF NOT EXISTS confirmations (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            token TEXT NOT NULL UNIQUE,
            type TEXT NOT NULL,
            target_id INTEGER NOT NULL,
            email TEXT NOT NULL,
            role TEXT,
            confirmed INTEGER DEFAULT 0,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            expires_at DATETIME NOT NULL
        );

        -- Reminder rate limiting logs
        CREATE TABLE IF NOT EXISTS reminder_logs (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            ip_address TEXT NOT NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP
        );

        -- Indexes
        CREATE INDEX IF NOT EXISTS idx_confirmations_token ON confirmations(token);
        CREATE INDEX IF NOT EXISTS idx_ratings_circuit ON ratings(circuit_id);
        CREATE INDEX IF NOT EXISTS idx_matches_circuit ON matches(circuit_id);
        CREATE INDEX IF NOT EXISTS idx_players_club ON players(club_id);
        CREATE INDEX IF NOT EXISTS idx_reminder_logs_ip ON reminder_logs(ip_address, created_at);

        -- Schema version tracking
        CREATE TABLE IF NOT EXISTS schema_version (
            version INTEGER NOT NULL
        );
        ";

        self::$pdo->exec($sql);

        // Set schema version
        self::$pdo->exec("DELETE FROM schema_version");
        self::$pdo->exec("INSERT INTO schema_version (version) VALUES (" . DB_SCHEMA_VERSION . ")");
    }
}

/**
 * Return all club IDs the visitor has access to (via per-club cookies).
 * Result is cached for the duration of the request.
 */
function getAccessibleClubIds(): array {
    static $cache = null;
    if ($cache !== null) return $cache;

    $cache = [];
    $tokenMap = []; // token → expected club_id

    foreach ($_COOKIE as $name => $value) {
        if (str_starts_with($name, 'openelo_club_')) {
            $clubId = (int)substr($name, strlen('openelo_club_'));
            if ($clubId > 0) $tokenMap[$value] = $clubId;
        }
    }

    if (empty($tokenMap)) return $cache;

    $db = Database::get();
    $placeholders = implode(',', array_fill(0, count($tokenMap), '?'));
    $stmt = $db->prepare("SELECT token, club_id FROM club_access_tokens WHERE token IN ($placeholders)");
    $stmt->execute(array_keys($tokenMap));

    foreach ($stmt->fetchAll() as $row) {
        if (isset($tokenMap[$row['token']]) && $tokenMap[$row['token']] === (int)$row['club_id']) {
            $cache[] = (int)$row['club_id'];
        }
    }

    return $cache;
}

/**
 * Check whether the visitor has club-access cookie for the given club.
 */
function hasClubAccess(int $clubId): bool {
    return in_array($clubId, getAccessibleClubIds());
}

/**
 * Generate secure token
 */
function generateToken(): string {
    return bin2hex(random_bytes(32));
}

/**
 * Create confirmation token
 */
function createConfirmation(string $type, int $targetId, string $email, ?string $role = null): string {
    $db = Database::get();
    $token = generateToken();
    $expiresAt = date('Y-m-d H:i:s', strtotime('+' . TOKEN_EXPIRY_HOURS . ' hours'));

    $stmt = $db->prepare("
        INSERT INTO confirmations (token, type, target_id, email, role, expires_at)
        VALUES (?, ?, ?, ?, ?, ?)
    ");
    $stmt->execute([$token, $type, $targetId, $email, $role, $expiresAt]);

    return $token;
}

/**
 * Verify and consume confirmation token
 */
function verifyConfirmation(string $token): ?array {
    $db = Database::get();

    // MySQL uses NOW(), SQLite uses datetime('now')
    $nowFunc = DB_TYPE === 'mysql' ? 'NOW()' : "datetime('now')";

    $stmt = $db->prepare("
        SELECT * FROM confirmations
        WHERE token = ? AND confirmed = 0 AND expires_at > $nowFunc
    ");
    $stmt->execute([$token]);
    $conf = $stmt->fetch();

    if (!$conf) {
        return null;
    }

    // Mark as confirmed
    $stmt = $db->prepare("UPDATE confirmations SET confirmed = 1 WHERE id = ?");
    $stmt->execute([$conf['id']]);

    return $conf;
}

/**
 * Check if club is fully confirmed (president + at least one circuit)
 */
function isClubActive(int $clubId): bool {
    $db = Database::get();

    $stmt = $db->prepare("
        SELECT c.president_confirmed,
            (SELECT COUNT(*) FROM circuit_clubs cc
             WHERE cc.club_id = c.id AND cc.club_confirmed = 1 AND cc.circuit_confirmed = 1) as active_circuits
        FROM clubs c WHERE c.id = ?
    ");
    $stmt->execute([$clubId]);
    $club = $stmt->fetch();

    return $club && $club['president_confirmed'] && $club['active_circuits'] > 0;
}

/**
 * Check if player is fully confirmed
 */
function isPlayerActive(int $playerId): bool {
    $db = Database::get();

    $stmt = $db->prepare("SELECT confirmed FROM players WHERE id = ?");
    $stmt->execute([$playerId]);
    $player = $stmt->fetch();

    return $player && $player['confirmed'];
}

/**
 * Add player to all circuits of their club
 */
function addPlayerToClubCircuits(int $playerId, int $clubId): void {
    $db = Database::get();

    // Get all active circuits of the club
    $stmt = $db->prepare("
        SELECT circuit_id FROM circuit_clubs
        WHERE club_id = ? AND club_confirmed = 1 AND circuit_confirmed = 1
    ");
    $stmt->execute([$clubId]);
    $circuits = $stmt->fetchAll();

    foreach ($circuits as $circuit) {
        // Create rating entry if not exists
        // MySQL uses INSERT IGNORE, SQLite uses INSERT OR IGNORE
        $insertIgnore = DB_TYPE === 'mysql' ? 'INSERT IGNORE' : 'INSERT OR IGNORE';
        $stmt = $db->prepare("
            $insertIgnore INTO ratings (player_id, circuit_id, rating, games_played)
            VALUES (?, ?, ?, 0)
        ");
        $stmt->execute([$playerId, $circuit['circuit_id'], ELO_START]);
    }
}

/**
 * Get client IP address
 */
function getClientIp(): string {
    // Check for forwarded IP (behind proxy/load balancer)
    if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        $ips = explode(',', $_SERVER['HTTP_X_FORWARDED_FOR']);
        return trim($ips[0]);
    }
    if (!empty($_SERVER['HTTP_X_REAL_IP'])) {
        return $_SERVER['HTTP_X_REAL_IP'];
    }
    return $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
}

/**
 * Check reminder rate limit
 * Returns null if OK, or an array with error message and seconds remaining if rate limited
 */
function checkReminderRateLimit(): ?array {
    $db = Database::get();
    $ip = getClientIp();

    // MySQL uses NOW(), SQLite uses datetime('now')
    $nowFunc = DB_TYPE === 'mysql' ? 'NOW()' : "datetime('now')";
    $dateSubMinute = DB_TYPE === 'mysql'
        ? "DATE_SUB(NOW(), INTERVAL " . REMINDER_RATE_LIMIT_WINDOW . " SECOND)"
        : "datetime('now', '-" . REMINDER_RATE_LIMIT_WINDOW . " seconds')";

    // Count reminders in the last minute
    $stmt = $db->prepare("
        SELECT COUNT(*) as count, MIN(created_at) as first_reminder
        FROM reminder_logs
        WHERE ip_address = ? AND created_at > $dateSubMinute
    ");
    $stmt->execute([$ip]);
    $result = $stmt->fetch();

    if ($result['count'] >= REMINDER_RATE_LIMIT_COUNT) {
        // Check if we're still in cooldown from the first reminder of this burst
        $dateSubCooldown = DB_TYPE === 'mysql'
            ? "DATE_SUB(NOW(), INTERVAL " . REMINDER_COOLDOWN_SECONDS . " SECOND)"
            : "datetime('now', '-" . REMINDER_COOLDOWN_SECONDS . " seconds')";

        // Find the first reminder that triggered the rate limit (the 5th one in the last minute)
        $stmt = $db->prepare("
            SELECT created_at
            FROM reminder_logs
            WHERE ip_address = ? AND created_at > $dateSubCooldown
            ORDER BY created_at ASC
            LIMIT 1
        ");
        $stmt->execute([$ip]);
        $firstReminder = $stmt->fetch();

        if ($firstReminder) {
            $firstTime = strtotime($firstReminder['created_at']);
            $unlockTime = $firstTime + REMINDER_COOLDOWN_SECONDS;
            $secondsRemaining = $unlockTime - time();

            if ($secondsRemaining > 0) {
                $minutesRemaining = ceil($secondsRemaining / 60);
                return [
                    'seconds' => $secondsRemaining,
                    'minutes' => $minutesRemaining
                ];
            }
        }
    }

    return null;
}

/**
 * Log a reminder sent
 */
function logReminder(): void {
    $db = Database::get();
    $ip = getClientIp();

    $stmt = $db->prepare("INSERT INTO reminder_logs (ip_address) VALUES (?)");
    $stmt->execute([$ip]);

    // Cleanup old entries (older than cooldown period)
    $dateSubCleanup = DB_TYPE === 'mysql'
        ? "DATE_SUB(NOW(), INTERVAL " . (REMINDER_COOLDOWN_SECONDS * 2) . " SECOND)"
        : "datetime('now', '-" . (REMINDER_COOLDOWN_SECONDS * 2) . " seconds')";

    $db->exec("DELETE FROM reminder_logs WHERE created_at < $dateSubCleanup");
}
