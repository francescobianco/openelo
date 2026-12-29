<?php
/**
 * Tournament Platform - Tournament administrators
 *
 * The creator (tournaments.organizer_id) can invite administrators by email.
 * An administrator can do everything on the tournament (players, rounds,
 * results, settings) except deleting it and managing the administrators.
 *
 * status: 'pending' (invited, not accepted yet), 'active', 'revoked'.
 * instructor_id is set when the invitation is accepted.
 */
return [
    'up' => function(PDO $db, string $dbType) {
        $engine  = $dbType === 'mysql' ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : '';
        $intType = $dbType === 'mysql' ? 'INT' : 'INTEGER';
        $autoInc = $dbType === 'mysql' ? 'AUTO_INCREMENT' : 'AUTOINCREMENT';

        $db->exec("
            CREATE TABLE IF NOT EXISTS tournament_admins (
                id $intType PRIMARY KEY $autoInc,
                tournament_id $intType NOT NULL,
                email VARCHAR(190) NOT NULL,
                instructor_id $intType,
                token VARCHAR(64) NOT NULL,
                status VARCHAR(20) DEFAULT 'pending',
                invited_by $intType NOT NULL,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                accepted_at DATETIME,
                revoked_at DATETIME,
                FOREIGN KEY (tournament_id) REFERENCES tournaments(id),
                FOREIGN KEY (invited_by) REFERENCES instructors(id)
            )$engine
        ");

        $indexes = [
            'CREATE INDEX idx_tadmins_tournament ON tournament_admins(tournament_id)',
            'CREATE INDEX idx_tadmins_instructor ON tournament_admins(instructor_id)',
            'CREATE UNIQUE INDEX idx_tadmins_token ON tournament_admins(token)',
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
        $db->exec("DROP TABLE IF EXISTS tournament_admins");
    }
];
