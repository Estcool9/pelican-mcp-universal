<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Connect an AI agent - {{ config('app.name') }}</title>
    <style>
        :root { --bg:#f4f4f5; --card:#fff; --text:#18181b; --muted:#62626b; --line:#e4e4e7; --accent:#2563eb; --warn:#b45309; }
        @media (prefers-color-scheme: dark) { :root { --bg:#111113; --card:#1b1b1f; --text:#f4f4f5; --muted:#a1a1aa; --line:#303036; --accent:#3b82f6; --warn:#f59e0b; } }
        * { box-sizing: border-box; }
        body { margin:0; background:var(--bg); color:var(--text); font:15px/1.45 system-ui, sans-serif; }
        main { max-width:56rem; margin:2rem auto; padding:0 1rem; }
        .card { background:var(--card); border:1px solid var(--line); border-radius:12px; padding:1.25rem 1.5rem; margin-bottom:1rem; }
        h1 { font-size:1.35rem; margin:0 0 .5rem; } h2 { font-size:1rem; margin:0 0 .75rem; }
        .muted { color:var(--muted); } .warn { color:var(--warn); }
        label { display:flex; gap:.6rem; align-items:flex-start; padding:.3rem 0; }
        .grid { display:grid; grid-template-columns:repeat(auto-fill,minmax(17rem,1fr)); gap:0 1.5rem; }
        input { margin-top:.25rem; accent-color:var(--accent); }
        button { font:inherit; font-weight:600; border-radius:8px; padding:.6rem 1.2rem; cursor:pointer; border:1px solid var(--line); background:transparent; color:var(--text); }
        button.primary { background:var(--accent); border-color:var(--accent); color:#fff; margin-right:.5rem; }
        code { font-size:.9em; }
    </style>
</head>
<body>
<main>
@isset($problem)
    <div class="card"><h1>This connection cannot continue</h1><p>{{ $problem }}</p></div>
@else
    <div class="card">
        <h1>Connect “{{ $client->name }}” to {{ config('app.name') }}</h1>
        <p class="muted">Signed in as <strong>{{ $user->username }}</strong>. The application will send you back to <strong>{{ $target }}</strong>. Its name is what it claims to be: continue only if you started this from your AI client.</p>
    </div>
    <form method="post" action="">
        @csrf
        <input type="hidden" name="request" value="{{ $id }}">
        <div class="card">
            <h2>Servers it may use</h2>
            <div class="grid">
                @forelse ($servers as $server)
                    <label><input type="checkbox" name="servers[]" value="{{ $server->uuid }}"> <span>{{ $server->name }}</span></label>
                @empty
                    <p class="muted">You have no server. Only account actions can be granted.</p>
                @endforelse
            </div>
        </div>
        @foreach ($groups as $group)
            <div class="card">
                <h2>{{ $group['label'] }}</h2>
                <div class="grid">
                    @foreach ($group['actions'] as $key => $action)
                        <label>
                            <input type="checkbox" name="actions[]" value="{{ $key }}" @checked(!$action['write'])>
                            <span>{{ $action['description'] }}@if ($action['write']) <span class="warn">· change, asks you every time</span>@endif</span>
                        </label>
                    @endforeach
                </div>
            </div>
        @endforeach
        <div class="card">
            <p class="muted">Read actions are preselected. Each change also waits for your approval in the Panel. You can revoke this application at any time under <strong>AI agents</strong>.</p>
            <button class="primary" name="decision" value="allow">Authorize</button>
            <button name="decision" value="deny">Cancel</button>
        </div>
    </form>
@endisset
</main>
</body>
</html>
