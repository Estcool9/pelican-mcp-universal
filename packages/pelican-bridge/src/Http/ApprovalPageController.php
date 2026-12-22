<?php

namespace Estcool9\McpBridge\Http;

use App\Models\Server;
use Estcool9\McpBridge\Approvals;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

class ApprovalPageController extends Controller
{
    public function __construct(private Approvals $approvals) {}

    public function index(Request $request): View
    {
        $pending = array_filter($this->approvals->forUser($request->user()->id), fn ($a) => $a['status'] === 'pending');
        $servers = Server::whereIn('uuid', array_filter(array_column($pending, 'server')))->pluck('name', 'uuid');

        return view('mcp-bridge::approvals', ['pending' => $pending, 'servers' => $servers]);
    }

    public function decide(Request $request, string $approval): RedirectResponse
    {
        $data = $request->validate(['decision' => 'required|in:approve,deny']);
        $this->approvals->decide($approval, $request->user()->id, $data['decision'] === 'approve');

        return redirect()->route('mcp-bridge.approvals');
    }
}
