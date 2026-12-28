<?php

namespace Estcool9\McpBridge\OAuth;

/**
 * Built from the Panel's configured URL, never from the request, so a reverse proxy cannot change them.
 * The issuer has its own path: another plugin can own the root discovery documents.
 */
class Urls
{
    public static function base(): string
    {
        return rtrim((string) config('app.url'), '/');
    }

    public static function mcp(): string
    {
        return self::base() . '/mcp-bridge/mcp';
    }

    public static function issuer(): string
    {
        return self::base() . '/mcp-bridge';
    }

    public static function resourceMetadata(): string
    {
        return self::base() . '/.well-known/oauth-protected-resource/mcp-bridge/mcp';
    }
}
