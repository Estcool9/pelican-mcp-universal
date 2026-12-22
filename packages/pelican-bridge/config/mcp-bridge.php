<?php

return [
    // Comma separated write actions agents may request, e.g. "modrinth.install,core.power" or "*". Empty = read only.
    'actions' => (string) env('MCP_BRIDGE_ACTIONS', ''),
    // Minutes a pending or approved request stays valid.
    'approval_ttl' => (int) env('MCP_BRIDGE_APPROVAL_TTL', 10),
    // Add your own adapter class here to support another plugin.
    'adapters' => [
        Estcool9\McpBridge\Adapters\Modrinth::class,
        Estcool9\McpBridge\Adapters\EggSelector::class,
        Estcool9\McpBridge\Adapters\Register::class,
        Estcool9\McpBridge\Adapters\Subdomains::class,
        Estcool9\McpBridge\Adapters\UserCreatableServers::class,
    ],
];
