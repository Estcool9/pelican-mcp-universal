<?php

namespace Estcool9\McpBridge;

class Policy
{
    public static function allows(string $action): bool
    {
        $allowed = array_filter(array_map('trim', explode(',', (string) config('mcp-bridge.actions'))));

        return in_array('*', $allowed, true) || in_array($action, $allowed, true);
    }
}
