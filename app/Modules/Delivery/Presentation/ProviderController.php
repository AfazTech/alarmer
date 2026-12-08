<?php

namespace App\Modules\Delivery\Presentation;

use App\Modules\Delivery\Application\Destinations;
use App\Modules\Delivery\Application\ManagedProfiles;
use App\Modules\Delivery\Application\ProviderInstances;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

final class ProviderController
{
    public function __construct(private ProviderInstances $providers, private Destinations $destinations) {}

    public function index(Request $request, string $workspace): Response
    {
        $this->providers->authorize($request->user(), $workspace);
        $instances = DB::table('provider_instances')->where('workspace_id', $workspace)
            ->select('id', 'name', 'channel', 'revision', 'enabled', 'interval_seconds', 'next_send_at', 'managed_key', 'managed_version')
            ->orderBy('name')->orderBy('id')->paginate(25);
        $instances->through(function ($row) use ($workspace) {
            $row->destination_count = DB::table('destinations')->where('workspace_id', $workspace)->where('provider_instance_id', $row->id)->count();

            return $row;
        });

        $catalog = ManagedProfiles::catalog();

        return Inertia::render('Providers', compact('workspace', 'instances', 'catalog'));
    }

    public function store(Request $request, string $workspace): RedirectResponse
    {
        $this->providers->create($request->user(), $workspace, $request->only(['name', 'channel', 'token', 'endpoint', 'interval_seconds', 'managed_key']));

        return redirect()->route('providers.index', $workspace);
    }

    public function assign(Request $request, string $workspace, string $destination): RedirectResponse
    {
        $data = $request->validate(['provider_instance_id' => 'required|string|size:26']);
        $this->destinations->assign($request->user(), $workspace, $destination, $data['provider_instance_id']);

        return redirect()->route('channels.index', $workspace);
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
