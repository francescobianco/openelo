<?php
/**
 * API access (December 2026)
 *
 * instructors.api_enabled: per-user switch of the API layer (off by default).
 * A user with the switch off cannot operate through the API, whatever keys
 * they hold.
 *
 * api_keys: personal keys. Only the SHA-256 hash is stored: the key itself is
 * shown once, when it is created. key_prefix helps recognise a key in the list.
 */
return [
    'up' => function(PDO $db, string $dbType) {
        $engine  = $dbType === 'mysql' ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : '';
        $intType = $dbType === 'mysql' ? 'INT' : 'INTEGER';
        $autoInc = $dbType === 'mysql' ? 'AUTO_INCREMENT' : 'AUTOINCREMENT';

        try {
            $db->exec("ALTER TABLE instructors ADD COLUMN api_enabled $intType DEFAULT 0");
        } catch (PDOException $e) {
            if (stripos($e->getMessage(), 'duplicate') === false) throw $e;
        }

        $db->exec("
            CREATE TABLE IF NOT EXISTS api_keys (
                id $intType PRIMARY KEY $autoInc,
                instructor_id $intType NOT NULL,
                name VARCHAR(100) NOT NULL,
                key_prefix VARCHAR(20) NOT NULL,
                key_hash CHAR(64) NOT NULL,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                last_used_at DATETIME,
                revoked_at DATETIME,
                FOREIGN KEY (instructor_id) REFERENCES instructors(id)
            )$engine
        ");

        $indexes = [
            'CREATE UNIQUE INDEX idx_api_keys_hash ON api_keys(key_hash)',
            'CREATE INDEX idx_api_keys_instructor ON api_keys(instructor_id)',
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
        $db->exec("DROP TABLE IF EXISTS api_keys");
    }
];
