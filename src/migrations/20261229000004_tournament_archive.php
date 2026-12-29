<?php
/**
 * Tournament Platform - Archive
 *
 * Deleting a tournament first moves it to the archive (archived_at). From
 * the archive it can be restored or deleted again (deleted_at). Both steps
 * are soft: nothing is ever really removed from the database.
 */
return [
    'up' => function(PDO $db, string $dbType) {
        try {
            $db->exec("ALTER TABLE tournaments ADD COLUMN archived_at DATETIME");
        } catch (PDOException $e) {
            if (stripos($e->getMessage(), 'duplicate') === false) throw $e;
        }
    },
    'down' => function(PDO $db, string $dbType) {
        // archived_at is left in place: dropping columns is not portable on old SQLite
    }
];
