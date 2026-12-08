<?php

namespace App\Modules\Delivery\Presentation;

use App\Contracts\WorkspaceAuthorization;
use App\Modules\Delivery\Application\ChannelRegistry;
use App\Modules\Delivery\Application\ManagedProfiles;
use App\Modules\Identity\Domain\MembershipRole;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

final class ChannelController
{
    public function __construct(private WorkspaceAuthorization $access, private ChannelRegistry $channels) {}

    public function index(Request $request, string $workspace): Response
    {
        abort_unless($this->access->allows($request->user(), $workspace, MembershipRole::Owner, MembershipRole::Admin), 403);
        $capabilities = $this->channels->capabilities();
        $destinations = DB::table('destinations')->where('workspace_id', $workspace)->select('id', 'name', 'channel', 'enabled', 'interval_seconds', 'provider_instance_id', 'verified_at', 'verified_provider_revision')->orderBy('name')->orderBy('id')->paginate(25);
        $smtpConfigured = config('mail.default') === 'smtp' && (bool) config('mail.mailers.smtp.host') && (bool) config('mail.from.address');
        $destinations->through(function ($destination) use ($smtpConfigured, $workspace) {
            $last = DB::table('deliveries')->where('workspace_id', $workspace)->where('destination_id', $destination->id)->orderByDesc('updated_at')->orderByDesc('id')->first(['state', 'updated_at']);
            $destination->configuration_status = ! $destination->enabled ? 'disabled' : ($destination->channel === 'email' && ! $destination->provider_instance_id && ! $smtpConfigured ? 'smtp_not_configured' : 'stored_not_live_verified');
            if ($destination->enabled && $destination->provider_instance_id) {
                $instance = DB::table('provider_instances')->where('workspace_id', $workspace)->where('id', $destination->provider_instance_id)->first();
                $enabled = $instance && $instance->enabled && ManagedProfiles::active($instance);
                if (! $enabled) {
                    $destination->configuration_status = 'provider_paused';
                }
            }
            $revision = $destination->provider_instance_id ? DB::table('provider_instances')->where('workspace_id', $workspace)->where('id', $destination->provider_instance_id)->value('revision') : null;
            $destination->verified = $destination->configuration_status !== 'provider_paused' && $destination->verified_at !== null && (string) $revision === (string) $destination->verified_provider_revision;
            $destination->last_probe = DB::table('destination_probes')->where('workspace_id', $workspace)->where('destination_id', $destination->id)->where('purpose', 'verification')->orderByDesc('created_at')->orderByDesc('id')->first(['state', 'expires_at']);
            $destination->last_delivery = $last;

            return $destination;
        });

        $providers = DB::table('provider_instances')->where('workspace_id', $workspace)->where('enabled', true)->select('id', 'name', 'channel')->orderBy('name')->limit(100)->get();

        return Inertia::render('Channels', compact('workspace', 'capabilities', 'destinations', 'providers'));
    }
}
