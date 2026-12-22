<?php

namespace Estcool9\McpBridge\Console\Commands;

use Estcool9\McpBridge\Agents;
use Illuminate\Console\Command;

class UnpairCommand extends Command
{
    protected $signature = 'mcp-bridge:unpair {name=mcp}';

    protected $description = 'Revoke a paired MCP server, effective immediately';

    public function handle(): int
    {
        if (!Agents::unpair((string) $this->argument('name'))) {
            $this->error('No such pairing.');

            return self::FAILURE;
        }
        $this->info('Revoked.');

        return self::SUCCESS;
    }
}
