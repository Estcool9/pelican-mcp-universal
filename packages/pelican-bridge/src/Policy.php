<?php

namespace Estcool9\McpBridge;

class Policy
{
    public static function allows(string $action): bool
    {
        $allowed = Settings::actions();

        return in_array('*', $allowed, true) || in_array($action, $allowed, true);
    }
}
