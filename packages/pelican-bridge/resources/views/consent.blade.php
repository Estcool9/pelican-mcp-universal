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
        summary { cursor:pointer; padding:.35rem 0; font-weight:600; }
        .row { display:flex; gap:.5rem; }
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
        <div class="row">
            <button type="button" data-all="1">Allow all</button>
            <button type="button" data-all="">Disable all</button>
        </div>
    </div>
    <form method="post" action="">
        @csrf
        <input type="hidden" name="request" value="{{ $id }}">
        <div class="card">
            <h2>Servers</h2>
            <label><input type="checkbox" name="all_servers" value="1" id="all-servers"> <span><strong>All current and future servers</strong></span></label>
            <div class="grid" id="server-list">
                @forelse ($servers as $server)
                    <label><input type="checkbox" name="servers[]" value="{{ $server->uuid }}"> <span>{{ $server->name }}</span></label>
                @empty
                    <p class="muted">You have no server yet.</p>
                @endforelse
            </div>
        </div>
        <div class="card">
            <h2>Permissions</h2>
            <p class="muted">Reading is preselected. <span class="warn">Every change still asks for your approval.</span></p>
            @foreach ($groups as $group)
                <details>
                    <summary>{{ $group['label'] }} <span class="muted count"></span></summary>
                    <div class="grid">
                        @foreach ($group['actions'] as $key => $action)
                            <label>
                                <input type="checkbox" name="actions[]" value="{{ $key }}" @checked(!$action['write'])>
                                <span>{{ $action['description'] }}@if ($action['write']) <span class="warn">· change</span>@endif</span>
                            </label>
                        @endforeach
                    </div>
                </details>
            @endforeach
        </div>
        <div class="card">
            <button class="primary" name="decision" value="allow">Authorize</button>
            <button name="decision" value="deny">Cancel</button>
            <p class="muted">You can revoke this application at any time under <strong>AI agents</strong> in the Panel.</p>
        </div>
    </form>
@endisset
</main>
<script>
    const all = document.getElementById('all-servers');
    const sync = () => {
        // Show what the choice means; the server stores "all", not this list.
        document.querySelectorAll('#server-list input').forEach((box) => { box.disabled = !!all?.checked; if (box.disabled) box.checked = true; });
        document.querySelectorAll('details').forEach((d) => d.querySelector('.count').textContent = `(${d.querySelectorAll('input:checked').length}/${d.querySelectorAll('input').length})`);
    };
    document.querySelectorAll('[data-all]').forEach((button) => button.addEventListener('click', () => {
        document.querySelectorAll('input[type=checkbox]').forEach((box) => box.checked = !!button.dataset.all);
        sync();
    }));
    document.addEventListener('change', sync);
    sync();
</script>
</body>
</html>
