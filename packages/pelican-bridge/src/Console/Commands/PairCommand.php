<?php

namespace Estcool9\McpBridge\Console\Commands;

use App\Models\User;
use Estcool9\McpBridge\Agents;
use Illuminate\Console\Command;

class PairCommand extends Command
{
    protected $signature = 'mcp-bridge:pair
        {fingerprint : SHA-256 printed by "pelican-mcp-universal pair"}
        {--user= : Id, username or e-mail of the Panel user the agent acts as and who approves its changes}
        {--name=mcp : Pairing name; pairing the same name again replaces it}';

    protected $description = 'Allow an MCP server to use MCP Bridge';

    public function handle(): int
    {
        $fingerprint = strtolower((string) $this->argument('fingerprint'));
        if (!preg_match('/^[a-f0-9]{64}$/', $fingerprint)) {
            $this->error('Not a SHA-256 fingerprint.');

            return self::FAILURE;
        }

        $wanted = (string) $this->option('user');
        $user = User::query()->where(ctype_digit($wanted) ? 'id' : (str_contains($wanted, '@') ? 'email' : 'username'), $wanted)->first();
        if (!$user) {
            $this->error('Choose an existing user with --user.');

            return self::FAILURE;
        }

        Agents::pair((string) $this->option('name'), $fingerprint, $user->id);
        $this->info("Paired \"{$this->option('name')}\" with {$user->username}.");

        return self::SUCCESS;
    }
}
