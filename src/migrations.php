<?php
/**
 * OpenElo - Migrations Registry
 *
 * Register all migrations in chronological order.
 * Each migration should have a unique timestamp prefix (YYYYMMDDHHMMSS).
 */

if (!defined('SRC_PATH')) {
    define('SRC_PATH', __DIR__);
}

return [
    '20240101000000_create_migrations_table',
    '20240101000001_create_initial_schema',
    '20240101000002_create_deletion_requests',
    '20240101000003_add_soft_delete',
    '20240101000004_add_manual_ratings_and_categories',
    '20240101000005_add_match_rating_tracking',
    '20240101000006_add_reminder_rate_limiting',
    '20240101000007_add_deletion_token',
    '20240101000008_add_protected_mode',
    '20240101000009_add_club_access_tokens',
    '20240101000010_add_club_info',
    '20240101000011_add_circuit_formula',
    '20240101000012_add_ladder_position',
    '20240101000013_add_circuit_description',

    // --- Chess School Platform (instructors / classes / students) ---
    '20260821000001_create_instructors',
    '20260821000002_create_classes_and_students',

    // --- Tournament Platform (tournaments / players / rounds / pairings) ---
    '20261206000001_create_tournaments',
    '20261229000001_dynamic_tournaments',
    '20261229000002_tournament_admins',

    // --- API access (per-user switch + personal keys) ---
    '20261229000003_api_keys',
    '20261229000004_tournament_archive',
];
