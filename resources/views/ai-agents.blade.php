<x-filament-panels::page>
    <div wire:poll.5s style="display:flex;flex-direction:column;gap:1.5rem">
        @foreach ($problems as $problem)
            <x-filament::section icon="tabler-alert-triangle" icon-color="warning" heading="Check your configuration">{{ $problem }}</x-filament::section>
        @endforeach

        @if (count($pending))
            <x-filament::section icon="tabler-hand-stop" icon-color="warning" heading="Waiting for your approval" description="An agent wants to change something with your account. Approve only what you asked for.">
                @foreach ($pending as $approval)
                    <div wire:key="{{ $approval['id'] }}" style="padding:.75rem 0;border-top:{{ $loop->first ? '0' : '1px solid #8884' }}">
                        <p><strong>{{ $approval['action'] }}</strong>
                            @if ($approval['server']) on <strong>{{ $names[$approval['server']] ?? $approval['server'] }}</strong> @endif
                            @if (!empty($approval['agent_name'])) · asked by {{ $approval['agent_name'] }} @endif
                            · expires {{ \Carbon\Carbon::parse($approval['expires_at'])->diffForHumans() }}</p>
                        <pre style="white-space:pre-wrap;word-break:break-word;max-height:16rem;overflow:auto;margin:.5rem 0;font-size:.85rem">{{ json_encode($approval['preview'] ?: $approval['params'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) }}</pre>
                        <div style="display:flex;gap:.5rem">
                            <x-filament::button wire:click="decide('{{ $approval['id'] }}', true)">Approve once</x-filament::button>
                            <x-filament::button color="gray" wire:click="decide('{{ $approval['id'] }}', false)">Deny</x-filament::button>
                        </div>
                    </div>
                @endforeach
            </x-filament::section>
        @endif

        <x-filament::section icon="tabler-plug-connected" heading="Connect my AI agent">
            @if ($on)
                <p>Add this address as a remote MCP server (a “connector”) in your AI client. It then opens your browser: sign in, choose servers and permissions, authorize.</p>
                <div x-data="{ copied: false }" style="display:flex;gap:.75rem;align-items:center;flex-wrap:wrap;margin:.75rem 0">
                    <code style="font-size:1.05rem">{{ $url }}</code>
                    <x-filament::button size="sm" icon="tabler-copy" x-on:click="navigator.clipboard.writeText(@js($url)); copied = true"><span x-text="copied ? 'Copied' : 'Copy address'">Copy address</span></x-filament::button>
                </div>
                <p style="opacity:.7">Claude: Customize › Connectors › add a custom connector. ChatGPT (web): chatgpt.com/plugins › add a custom MCP server. Both connect from their own cloud, so this address must be reachable from the Internet. Claude Code: <code>claude mcp add --transport http pelican {{ $url }}</code></p>
            @else
                <p>MCP is turned off. {{ $admin ? 'Turn it on below.' : 'Ask your administrator to turn it on.' }}</p>
            @endif
        </x-filament::section>

        <x-filament::section icon="tabler-apps" heading="Connected applications">
            @forelse ($grants as $grant)
                <div wire:key="grant-{{ $grant->id }}" style="display:flex;justify-content:space-between;gap:1rem;align-items:center;padding:.75rem 0;border-top:{{ $loop->first ? '0' : '1px solid #8884' }}">
                    <div>
                        <p><strong>{{ $grant->client->name }}</strong>@if ($admin) · {{ $grant->user?->username }} @endif · {{ $grant->last_used_at ? 'used ' . $grant->last_used_at->diffForHumans() : 'never used' }}</p>
                        <p style="opacity:.7">Servers: {{ collect($grant->servers)->map(fn ($uuid) => $names[$uuid] ?? 'deleted')->join(', ') ?: 'none' }}</p>
                        <p style="opacity:.7">Allowed: {{ implode(', ', $grant->actions) }}</p>
                    </div>
                    <x-filament::button color="danger" size="sm" wire:click="revoke({{ $grant->id }})" wire:confirm="Revoke this application now?">Revoke</x-filament::button>
                </div>
            @empty
                <p>No application is connected.</p>
            @endforelse
        </x-filament::section>

        @if ($admin)
            <x-filament::section icon="tabler-settings" heading="Settings (administrator)" description="Reading is what agents get by default. Tick the changes they may ask for: each one still needs a human approval.">
                <label style="display:flex;gap:.6rem;align-items:center;font-weight:600">
                    <x-filament::input.checkbox wire:model="enabled" /> Enable MCP for this Panel
                </label>
                @foreach ($adapters as $adapter)
                    <div style="margin-top:1rem">
                        <p style="display:flex;gap:.5rem;align-items:center"><strong>{{ $adapter['label'] }}</strong>
                            <x-filament::badge :color="$adapter['status'] === 'ready' ? 'success' : ($adapter['status'] === 'absent' ? 'gray' : 'warning')">{{ $adapter['status'] === 'untested' ? 'untested version: read only' : $adapter['status'] }}</x-filament::badge></p>
                        <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(18rem,1fr));gap:.35rem 1.5rem;margin-top:.35rem">
                            @foreach ($adapter['writes'] as $key => $description)
                                <label style="display:flex;gap:.6rem;align-items:center"><x-filament::input.checkbox wire:model="actions" value="{{ $key }}" /> {{ $description }}</label>
                            @endforeach
                        </div>
                    </div>
                @endforeach
                <div style="margin-top:1rem"><x-filament::button wire:click="save">Save settings</x-filament::button></div>

                @if (count($paired))
                    <p style="margin-top:1.5rem"><strong>Standalone MCP servers (advanced)</strong></p>
                    @foreach ($paired as $name => $agent)
                        <p style="display:flex;gap:.75rem;align-items:center;margin-top:.35rem">{{ $name }}
                            <x-filament::button color="danger" size="xs" wire:click="unpair(@js($name))" wire:confirm="Remove this agent?">Revoke</x-filament::button></p>
                    @endforeach
                @endif
            </x-filament::section>
        @endif
    </div>
</x-filament-panels::page>
