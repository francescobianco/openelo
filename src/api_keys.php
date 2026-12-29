<?php
/**
 * API access - personal keys and per-user switch
 *
 * Key format: oe_<48 hex chars>. Only sha256(key) is stored; the key is
 * returned once by createApiKey() and never again.
 */

require_once __DIR__ . '/db.php';

const API_KEY_PREFIX = 'oe_';

function apiEnabledFor(array $user): bool {
    return !empty($user['api_enabled']);
}

function setApiEnabled(int $userId, bool $enabled): void {
    $db = Database::get();
    $db->prepare("UPDATE instructors SET api_enabled = ? WHERE id = ?")->execute([$enabled ? 1 : 0, $userId]);
}

function getApiKeys(int $userId): array {
    $db = Database::get();
    $stmt = $db->prepare("SELECT id, name, key_prefix, created_at, last_used_at FROM api_keys WHERE instructor_id = ? AND revoked_at IS NULL ORDER BY created_at DESC");
    $stmt->execute([$userId]);
    return $stmt->fetchAll();
}

/**
 * Create a key and return it in clear: the only moment it is visible.
 */
function createApiKey(int $userId, string $name): string {
    $name = trim($name);
    if ($name === '') {
        $name = 'API key';
    }
    $key = API_KEY_PREFIX . bin2hex(random_bytes(24));
    $db = Database::get();
    $stmt = $db->prepare("INSERT INTO api_keys (instructor_id, name, key_prefix, key_hash, created_at) VALUES (?, ?, ?, ?, CURRENT_TIMESTAMP)");
    $stmt->execute([$userId, mb_substr($name, 0, 100), substr($key, 0, 10), hash('sha256', $key)]);
    return $key;
}

function revokeApiKey(int $userId, int $keyId): void {
    $db = Database::get();
    $db->prepare("UPDATE api_keys SET revoked_at = CURRENT_TIMESTAMP WHERE id = ? AND instructor_id = ?")->execute([$keyId, $userId]);
}

/**
 * Key sent by the client: "Authorization: Bearer <key>" or "X-Api-Key: <key>".
 * Some shared hostings strip Authorization, hence the fallbacks.
 */
function apiKeyFromRequest(): ?string {
    $candidates = [
        $_SERVER['HTTP_X_API_KEY'] ?? null,
        $_SERVER['HTTP_AUTHORIZATION'] ?? null,
        $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? null,
    ];
    if (function_exists('getallheaders')) {
        foreach (getallheaders() as $k => $v) {
            if (strcasecmp($k, 'Authorization') === 0 || strcasecmp($k, 'X-Api-Key') === 0) $candidates[] = $v;
        }
    }
    foreach ($candidates as $value) {
        if (!$value) continue;
        $value = trim(preg_replace('/^Bearer\s+/i', '', $value));
        if (strpos($value, API_KEY_PREFIX) === 0) return $value;
    }
    return null;
}

/**
 * Resolve the user behind a key. Errors carry an HTTP status as code:
 * 401 = missing/invalid key, 403 = API switched off for the user.
 */
function apiAuthenticate(?string $key): array {
    if (!$key) {
        throw new Exception('Missing API key (X-Api-Key: oe_... or Authorization: Bearer oe_...)', 401);
    }
    $db = Database::get();
    $stmt = $db->prepare("
        SELECT i.*, k.id AS api_key_id FROM api_keys k
        JOIN instructors i ON i.id = k.instructor_id
        WHERE k.key_hash = ? AND k.revoked_at IS NULL AND i.deleted_at IS NULL AND i.status = 'active'
    ");
    $stmt->execute([hash('sha256', $key)]);
    $user = $stmt->fetch();
    if (!$user) {
        throw new Exception('Invalid or revoked API key', 401);
    }
    if (!apiEnabledFor($user)) {
        throw new Exception('API access is switched off for this account', 403);
    }
    $db->prepare("UPDATE api_keys SET last_used_at = CURRENT_TIMESTAMP WHERE id = ?")->execute([(int)$user['api_key_id']]);
    return $user;
}
