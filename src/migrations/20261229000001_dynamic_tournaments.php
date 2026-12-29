<?php
/**
 * Tournament Platform - Asynchronous dynamic tournaments (December 2026)
 *
 * New tournament system 'dynamic' ("svizzero aperto asincrono"):
 *  - monthly rounds, registrations open while the tournament runs
 *  - a player can be unavailable for a round without leaving the tournament
 *  - no byes: with an odd number of players the "triangle" makes one player
 *    play two games
 *  - standings = sum of the best N results (tournaments.counted_results)
 *
 * tournament_absences: one row = player X sits out round N.
 */
return [
    'up' => function(PDO $db, string $dbType) {
        $engine  = $dbType === 'mysql' ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : '';
        $intType = $dbType === 'mysql' ? 'INT' : 'INTEGER';
        $autoInc = $dbType === 'mysql' ? 'AUTO_INCREMENT' : 'AUTOINCREMENT';

        try {
            $db->exec("ALTER TABLE tournaments ADD COLUMN counted_results $intType DEFAULT 4");
        } catch (PDOException $e) {
            if (stripos($e->getMessage(), 'duplicate') === false) throw $e;
        }

        // Last player id registered when the round was launched: players who
        // join later are never pulled into that round (not even by a re-pair)
        try {
            $db->exec("ALTER TABLE tournament_rounds ADD COLUMN max_player_id $intType");
        } catch (PDOException $e) {
            if (stripos($e->getMessage(), 'duplicate') === false) throw $e;
        }

        $db->exec("
            CREATE TABLE IF NOT EXISTS tournament_absences (
                id $intType PRIMARY KEY $autoInc,
                tournament_id $intType NOT NULL,
                player_id $intType NOT NULL,
                round_number $intType NOT NULL,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY (tournament_id) REFERENCES tournaments(id),
                FOREIGN KEY (player_id) REFERENCES tournament_players(id)
            )$engine
        ");

        try {
            $db->exec('CREATE UNIQUE INDEX idx_tabsences_unique ON tournament_absences(tournament_id, player_id, round_number)');
        } catch (PDOException $e) {
            if (strpos($e->getMessage(), 'already exists') === false && strpos($e->getMessage(), '1061') === false) throw $e;
        }
    },

    'down' => function(PDO $db, string $dbType) {
        $db->exec("DROP TABLE IF EXISTS tournament_absences");
        // counted_results is left in place: dropping columns is not portable on old SQLite
    }
];
