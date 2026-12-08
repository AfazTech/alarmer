<?php

namespace App\Modules\Alerts\Presentation;

use App\Modules\Alerts\Application\AlertActions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

final class ActionLinkController
{
    public function __construct(private AlertActions $actions) {}

    public function confirm(Request $request, string $workspace, string $alert, string $nonce): Response
    {
        return response()->view('workspaces.action-link', ['url' => $request->fullUrl()])->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer');
    }

    public function apply(Request $request, string $workspace, string $alert, string $nonce): RedirectResponse
    {
        abort_unless(preg_match('/^[a-f0-9]{32}$/D', $nonce), 403);
        DB::transaction(function () use ($request, $workspace, $alert, $nonce): void {
            DB::table('workspaces')->where('id', $workspace)->lockForUpdate()->first();
            $key = hash('sha256', $nonce);
            abort_if(DB::table('used_action_links')->where('nonce_hash', $key)->exists(), 409, 'Link already used.');
            $this->actions->apply($request->user(), $workspace, $alert, 'acknowledge');
            DB::table('used_action_links')->insert(['nonce_hash' => $key, 'expires_at' => now()->addDay()]);
        }, 3);

        return redirect()->route('alerts.show', [$workspace, $alert]);
    }
}
