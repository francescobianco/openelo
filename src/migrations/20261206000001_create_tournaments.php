<?php
/**
 * Tournament Platform - Tournaments, players, rounds, pairings
 *
 * Mission (December 2026): OpenELO becomes a tournament management and
 * tournament direction system. Anyone with an account (the `instructors`
 * table is reused as the generic organizer account) can create tournaments,
 * register players, launch rounds and publish standings and pairings.
 *
 * The main use case is the asynchronous tournament: one round per week,
 * games played offline, online on an independent platform, or both.
 *
 * tournament_players.student_id is an optional bridge to the school
 * `students` table (legacy school mission), so that a school roster can be
 * imported into a tournament without retyping names.
 */
return [
    'up' => function(PDO $db, string $dbType) {
        $engine  = $dbType === 'mysql' ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : '';
        $intType = $dbType === 'mysql' ? 'INT' : 'INTEGER';
        $autoInc = $dbType === 'mysql' ? 'AUTO_INCREMENT' : 'AUTOINCREMENT';

        $db->exec("
            CREATE TABLE IF NOT EXISTS tournaments (
                id $intType PRIMARY KEY $autoInc,
                organizer_id $intType NOT NULL,
                name VARCHAR(190) NOT NULL,
                description TEXT,
                location VARCHAR(190),
                mode VARCHAR(20) DEFAULT 'offline',
                online_platform VARCHAR(190),
                system VARCHAR(20) DEFAULT 'swiss',
                rounds_planned $intType,
                round_days $intType DEFAULT 7,
                time_control VARCHAR(100),
                start_date DATE,
                status VARCHAR(20) DEFAULT 'registration',
                is_public $intType DEFAULT 1,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME,
                deleted_at DATETIME,
                FOREIGN KEY (organizer_id) REFERENCES instructors(id)
            )$engine
        ");

        $db->exec("
            CREATE TABLE IF NOT EXISTS tournament_players (
                id $intType PRIMARY KEY $autoInc,
                tournament_id $intType NOT NULL,
                first_name VARCHAR(100) NOT NULL,
                last_name VARCHAR(100) NOT NULL,
                email VARCHAR(190),
                rating $intType,
                club VARCHAR(190),
                online_handle VARCHAR(100),
                seed $intType,
                student_id $intType,
                status VARCHAR(20) DEFAULT 'active',
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                withdrawn_at DATETIME,
                FOREIGN KEY (tournament_id) REFERENCES tournaments(id)
            )$engine
        ");

        $db->exec("
            CREATE TABLE IF NOT EXISTS tournament_rounds (
                id $intType PRIMARY KEY $autoInc,
                tournament_id $intType NOT NULL,
                number $intType NOT NULL,
                status VARCHAR(20) DEFAULT 'open',
                starts_on DATE,
                deadline DATE,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                closed_at DATETIME,
                FOREIGN KEY (tournament_id) REFERENCES tournaments(id)
            )$engine
        ");

        // black_player_id NULL = bye for white_player_id.
        // result: NULL (to be played), '1-0', '0-1', '1/2-1/2',
        //         '+-' / '-+' (forfeit), '0-0' (double forfeit), 'bye'.
        $db->exec("
            CREATE TABLE IF NOT EXISTS tournament_pairings (
                id $intType PRIMARY KEY $autoInc,
                tournament_id $intType NOT NULL,
                round_id $intType NOT NULL,
                board $intType NOT NULL,
                white_player_id $intType NOT NULL,
                black_player_id $intType,
                result VARCHAR(10),
                game_url VARCHAR(255),
                notes VARCHAR(255),
                result_at DATETIME,
                FOREIGN KEY (tournament_id) REFERENCES tournaments(id),
                FOREIGN KEY (round_id) REFERENCES tournament_rounds(id)
            )$engine
        ");

        $indexes = [
            'CREATE INDEX idx_tournaments_organizer ON tournaments(organizer_id)',
            'CREATE INDEX idx_tplayers_tournament ON tournament_players(tournament_id)',
            'CREATE UNIQUE INDEX idx_trounds_number ON tournament_rounds(tournament_id, number)',
            'CREATE INDEX idx_tpairings_round ON tournament_pairings(round_id)',
            'CREATE INDEX idx_tpairings_tournament ON tournament_pairings(tournament_id)',
        ];
        foreach ($indexes as $sql) {
            try {
                $db->exec($sql);
            } catch (PDOException $e) {
                if (strpos($e->getMessage(), 'already exists') === false && strpos($e->getMessage(), '1061') === false) throw $e;
            }
        }
    },

    'down' => function(PDO $db, string $dbType) {
        $db->exec("DROP TABLE IF EXISTS tournament_pairings");
        $db->exec("DROP TABLE IF EXISTS tournament_rounds");
        $db->exec("DROP TABLE IF EXISTS tournament_players");
        $db->exec("DROP TABLE IF EXISTS tournaments");
    }
];
