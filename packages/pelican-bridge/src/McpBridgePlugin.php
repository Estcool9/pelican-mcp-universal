<?php

namespace Estcool9\McpBridge;

use Filament\Contracts\Plugin;
use Filament\Panel;

class McpBridgePlugin implements Plugin
{
    public function getId(): string
    {
        return 'mcp-bridge';
    }

    public function register(Panel $panel): void {}

    public function boot(Panel $panel): void {}
}
