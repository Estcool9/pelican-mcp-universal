<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Agent approvals</title>
    <style>
        :root { color-scheme: light dark; font-family: system-ui, sans-serif; }
        body { max-width: 46rem; margin: 2rem auto; padding: 0 1rem; }
        article { border: 1px solid #8886; border-radius: 8px; padding: 1rem; margin: 1rem 0; }
        pre { white-space: pre-wrap; word-break: break-word; background: #8881; padding: .75rem; border-radius: 6px; max-height: 20rem; overflow: auto; }
        button { font: inherit; padding: .5rem 1rem; margin-right: .5rem; cursor: pointer; }
    </style>
</head>
<body>
    <h1>Agent approvals</h1>
    <p>An AI agent is asking to change something with your account. Approve only what you asked for. <a href="{{ url()->current() }}">Refresh</a></p>
    @forelse ($pending as $approval)
        <article>
            <h2>{{ $approval['action'] }}</h2>
            @if ($approval['server'])
                <p>Server: <strong>{{ $servers[$approval['server']] ?? $approval['server'] }}</strong></p>
            @endif
            <pre>{{ json_encode($approval['params'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) }}</pre>
            @if ($approval['preview'] !== $approval['params'])
                <pre>{{ json_encode($approval['preview'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) }}</pre>
            @endif
            <p>Expires {{ $approval['expires_at'] }}</p>
            <form method="post" action="{{ route('mcp-bridge.decide', $approval['id']) }}">
                @csrf
                <button name="decision" value="approve">Approve once</button>
                <button name="decision" value="deny">Deny</button>
            </form>
        </article>
    @empty
        <p>Nothing is waiting.</p>
    @endforelse
</body>
</html>
