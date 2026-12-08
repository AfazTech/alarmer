<?php

namespace App\Modules\Delivery\Presentation;

use App\Modules\Delivery\Application\ProviderInstances;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

final class ProviderController
{
    public function __construct(private ProviderInstances $providers) {}

    public function index(Request $request, string $workspace): Response
    {
        $this->providers->authorize($request->user(), $workspace);
        $instances = DB::table('provider_instances')->where('workspace_id', $workspace)
            ->select('id', 'name', 'channel', 'revision', 'enabled', 'interval_seconds', 'next_send_at')
            ->orderBy('name')->orderBy('id')->paginate(25);
        $instances->through(function ($row) use ($workspace) {
            $row->destination_count = DB::table('destinations')->where('workspace_id', $workspace)->where('provider_instance_id', $row->id)->count();

            return $row;
        });

        return Inertia::render('Providers', compact('workspace', 'instances'));
    }

    public function store(Request $request, string $workspace): RedirectResponse
    {
        $this->providers->create($request->user(), $workspace, $request->only(['name', 'channel', 'token', 'endpoint', 'interval_seconds']));

        return redirect()->route('providers.index', $workspace);
    }

    public function rotate(Request $request, string $workspace, string $provider): RedirectResponse
    {
        $this->providers->rotate($request->user(), $workspace, $provider, $request->only(['token', 'endpoint']));

        return redirect()->route('providers.index', $workspace);
    }

    public function toggle(Request $request, string $workspace, string $provider): RedirectResponse
    {
        $this->providers->toggle($request->user(), $workspace, $provider);

        return redirect()->route('providers.index', $workspace);
    }

    public function configure(Request $request, string $workspace, string $provider): RedirectResponse
    {
        $this->providers->authorize($request->user(), $workspace);
        $this->providers->configure($request->user(), $workspace, $provider, $request->only(['name', 'interval_seconds']));

        return redirect()->route('providers.index', $workspace);
    }
}
