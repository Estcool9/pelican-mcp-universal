<?php

namespace Estcool9\McpBridge;

class Policy
{
    public static function allows(string $action): bool
    {
        $allowed = Settings::actions();

        return in_array('*', $allowed, true) || in_array($action, $allowed, true);
    }

    /** Reads are on unless the administrator turned them off. */
    public static function allowsRead(string $action): bool
    {
        return !in_array($action, Settings::blocked(), true);
    }
}
