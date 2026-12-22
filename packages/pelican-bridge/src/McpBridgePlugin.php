<?php

namespace Estcool9\McpBridge;

use Estcool9\McpBridge\Filament\Pages\AiAgents;
use Filament\Actions\Action;
use Filament\Contracts\Plugin;
use Filament\Panel;

class McpBridgePlugin implements Plugin
{
    public function getId(): string
    {
        return 'mcp-bridge';
    }

    public function register(Panel $panel): void
    {
        $panel->pages([AiAgents::class]);

        // The app panel has no sidebar: the user menu is the way in.
        if ($panel->getId() === 'app') {
            $panel->userMenuItems([
                Action::make('ai_agents')->label('AI agents (MCP)')->icon('tabler-plug-connected')->url(fn () => AiAgents::getUrl(panel: 'app')),
            ]);
        }
    }

    public function boot(Panel $panel): void {}
}
