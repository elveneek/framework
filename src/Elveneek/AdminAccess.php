<?php

declare(strict_types=1);

namespace Elveneek;

use ElveneekCore;

final class AdminAccess
{
    public static function validName(string $name): bool
    {
        return (bool) preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D', $name);
    }

    public static function allows(string $table): bool
    {
        // A content editor must not be able to read a developer SID or promote their own session.
        if (strcasecmp($table, 'admin_sessions') === 0 && !(ElveneekCore::$instance->adminAuth ?? null)?->isDeveloper()) {
            return false;
        }
        $rules = ElveneekCore::$instance->adminTables ?? [];
        return self::validName($table) && ($rules[$table] ?? $rules['*'] ?? true);
    }

    /** Empty configuration grants all existing writable fields. A configured allowlist is opt-in. */
    public static function writable(string $table, ?array $rules = null): bool|array
    {
        if (!self::allows($table)) {
            return false;
        }
        $rules ??= ElveneekCore::$instance->adminWriteFields ?? [];
        return $rules[$table] ?? $rules['*'] ?? !$rules;
    }
}
