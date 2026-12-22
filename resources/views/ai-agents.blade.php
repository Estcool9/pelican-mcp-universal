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
                        @php($shown = $approval['preview'] ?: $approval['params'])
                        <pre style="white-space:pre-wrap;word-break:break-word;max-height:16rem;overflow:auto;margin:.5rem 0;font-size:.85rem">{{ json_encode(\Illuminate\Support\Arr::except($shown, ['diff']), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) }}</pre>
                        @if (!empty($shown['diff']))
                            <pre style="max-height:24rem;overflow:auto;margin:.5rem 0;padding:.5rem;border:1px solid #8884;border-radius:8px;font-size:.85rem">@foreach (explode("\n", $shown['diff']) as $line)<span style="display:block;white-space:pre-wrap;{{ str_starts_with($line, '+') ? 'color:#22c55e' : (str_starts_with($line, '-') ? 'color:#ef4444' : 'opacity:.7') }}">{{ $line === '' ? ' ' : $line }}</span>@endforeach</pre>
                        @endif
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
                <p>Add this address as a remote MCP server (a “connector”) in your AI client. It then opens your browser: sign in, pick, authorize.</p>
                <div x-data="{ copied: false }" style="display:flex;gap:.75rem;align-items:center;flex-wrap:wrap;margin:.75rem 0">
                    <code style="font-size:1.05rem">{{ $url }}</code>
                    <x-filament::button size="sm" icon="tabler-copy" x-on:click="navigator.clipboard.writeText(@js($url)); copied = true"><span x-text="copied ? 'Copied' : 'Copy address'">Copy address</span></x-filament::button>
                </div>
                <p style="opacity:.7">Claude: Customize › Connectors › add a custom connector. ChatGPT (web): chatgpt.com/plugins › add a custom MCP server. Both connect from their own cloud, so this address must be reachable from the Internet. Claude Code: <code>claude mcp add --transport http pelican {{ $url }}</code></p>
                <p style="opacity:.7;margin-top:.5rem">You can give access to: {{ $mine->join(', ') ?: 'no server yet' }}.</p>
            @else
                <p>MCP is turned off. {{ $admin ? 'Turn it on below.' : 'Ask your administrator to turn it on.' }}</p>
            @endif
        </x-filament::section>

        <x-filament::section icon="tabler-apps" heading="Connected applications">
            @forelse ($grants as $grant)
                <div wire:key="grant-{{ $grant->id }}" style="display:flex;justify-content:space-between;gap:1rem;align-items:center;padding:.75rem 0;border-top:{{ $loop->first ? '0' : '1px solid #8884' }}">
                    <div>
                        <p><strong>{{ $grant->client->name }}</strong>@if ($admin) · {{ $grant->user?->username }} @endif · {{ $grant->last_used_at ? 'used ' . $grant->last_used_at->diffForHumans() : 'never used' }}</p>
                        <p style="opacity:.7">Servers: {{ $grant->allServers() ? 'all, including new ones' : (collect($grant->servers)->map(fn ($uuid) => $names[$uuid] ?? 'deleted')->join(', ') ?: 'none') }}</p>
                        <details style="opacity:.7"><summary style="cursor:pointer">{{ count($grant->actions) }} permissions</summary>{{ implode(', ', $grant->actions) }}</details>
                    </div>
                    <div style="display:flex;gap:.5rem;flex-wrap:wrap;justify-content:flex-end">
                    @if ($grant->user_id === user()->id)
                        <x-filament::button size="sm" :color="$grant->auto_approve ? 'warning' : 'gray'" wire:click="toggleAuto({{ $grant->id }})"
                            wire:confirm="{{ $grant->auto_approve ? 'Ask for your approval again?' : 'Let this application create, configure, start and stop servers, change files, create databases and backups, and install or update plugins WITHOUT asking you? Deleting, reinstalling, killing and console commands still ask.' }}">
                            {{ $grant->auto_approve ? 'Automatic approval: ON' : 'Approve automatically' }}</x-filament::button>
                    @endif
                    @if ($grant->user_id === user()->id)
                        <x-filament::button size="sm" :color="$grant->accept_eula ? 'warning' : 'gray'" wire:click="toggleEula({{ $grant->id }})"
                            wire:confirm="{{ $grant->accept_eula ? 'Stop telling this application you accept the Minecraft EULA?' : 'Do you accept the Minecraft EULA (https://aka.ms/MinecraftEULA)? This application will then set eula=true on the Minecraft servers it creates for you.' }}">
                            {{ $grant->accept_eula ? 'Minecraft EULA: accepted' : 'Accept Minecraft EULA' }}</x-filament::button>
                    @endif
                    <x-filament::button color="danger" size="sm" wire:click="revoke({{ $grant->id }})" wire:confirm="Revoke this application now?">Revoke</x-filament::button>
                    </div>
                </div>
                @if ($loop->last)
                    <x-filament::button color="danger" outlined size="sm" wire:click="revokeAll" wire:confirm="Disconnect every application of your account?">Disconnect all my apps</x-filament::button>
                @endif
            @empty
                <p>No application is connected.</p>
            @endforelse
        </x-filament::section>

        <x-filament::section icon="tabler-history" heading="History" description="The last changes agents made. File changes can be undone." collapsible>
            @forelse ($history as $entry)
                <div wire:key="log-{{ $entry->id }}" style="display:flex;gap:1rem;justify-content:space-between;align-items:center;padding:.25rem 0;font-size:.9rem">
                    <span>{{ $entry->timestamp->diffForHumans() }} · <strong>{{ \Illuminate\Support\Str::after($entry->event, 'mcp-bridge:') }}</strong>
                        @if ($server = $historyServers[$entry->properties['server'] ?? ''] ?? null) · {{ $server }} @endif
                        @if (!empty($entry->properties['undo'])) · /{{ last($entry->properties['undo']) }} @endif
                        @if (($entry->properties['approval'] ?? '') === 'automatic') · automatic @endif
                        @if ($admin) · {{ $entry->actor?->username }} @endif</span>
                    @if (!empty($entry->properties['undo']))
                        <x-filament::button color="gray" size="xs" wire:click="undo({{ $entry->id }})" wire:confirm="Put this file back the way it was before this change? Later changes to it are replaced (a copy is kept in .mcp-backups).">Undo</x-filament::button>
                    @endif
                </div>
            @empty
                <p>Nothing yet.</p>
            @endforelse
        </x-filament::section>

        @if ($admin)
            <x-filament::section icon="tabler-settings" heading="Permissions (administrator)" description="Reading is on by default and can be turned off. Changes are off until you tick them, and each one needs your approval unless you turned on automatic approval for that application." collapsible collapsed>
                <label style="display:flex;gap:.6rem;align-items:center;font-weight:600">
                    <x-filament::input.checkbox style="flex:none" wire:model="enabled" /> Enable MCP for this Panel
                </label>
                <label style="display:flex;gap:.6rem;align-items:center;margin-top:.5rem">
                    <x-filament::input.checkbox style="flex:none" wire:model="overLimit" /> Allow new servers beyond a node's declared memory, disk and CPU limits (approval rules still apply)
                </label>
                @foreach ($groups as $label => $group)
                    <div wire:key="group-{{ $label }}" style="margin-top:1rem">
                        <p style="display:flex;gap:.5rem;align-items:center"><strong>{{ $label }}</strong>
                            @if ($group['status'] !== 'ready')<x-filament::badge :color="$group['status'] === 'absent' ? 'gray' : 'warning'">{{ $group['status'] === 'untested' ? 'untested version: read only' : $group['status'] }}</x-filament::badge>@endif</p>
                        <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(20rem,1fr));gap:.35rem 1.5rem;margin-top:.35rem">
                            @foreach ($group['reads'] as $key => $description)
                                <label style="display:flex;gap:.6rem;align-items:start"><x-filament::input.checkbox style="flex:none" wire:model="reads" value="{{ $key }}" /> <span>{{ $description }} <span style="opacity:.6">(read)</span></span></label>
                            @endforeach
                            @foreach ($group['writes'] as $key => $description)
                                <label style="display:flex;gap:.6rem;align-items:start"><x-filament::input.checkbox style="flex:none" wire:model="actions" value="{{ $key }}" /> <span>{{ $description }} <span style="color:#f59e0b">(change)</span></span></label>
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
