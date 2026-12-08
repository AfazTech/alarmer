<?php

namespace App\Modules\Simulator\Application;

use App\Models\User;
use App\Modules\Delivery\Application\DestinationProbes;
use Illuminate\Support\Facades\DB;

final class LiveTest
{
    public function __construct(private Preview $preview, private DestinationProbes $probes) {}

    public function request(User $actor, string $workspace, array $input): array
    {
        $this->preview->authorize($actor, $workspace);
        $data = validator($input, [
            'mode' => 'required|in:canonical,source',
            'revision' => 'required|integer|min:1',
            'destination_id' => 'required|string|size:26',
            'step_key' => 'required|string|max:80',
            'preview_sha256' => 'required|string|regex:/^[a-f0-9]{64}$/D',
            'confirm_send' => 'required|accepted',
            'confirm_cost_unknown' => 'required|accepted',
        ])->validate();

        return DB::transaction(function () use ($actor, $workspace, $input, $data): array {
            DB::table('workspaces')->where('id', $workspace)->lockForUpdate()->first();
            $this->preview->authorize($actor, $workspace);
            $result = $this->preview->run($actor, $workspace, $input);
            $step = collect($result['steps'])->first(fn ($step) => ($step['destination_id'] ?? null) === $data['destination_id'] && $step['key'] === $data['step_key'] && $step['outcome'] === 'would_send');
            abort_unless($step && $step['preview'] && ! $step['preview_truncated'], 422, 'Choose an eligible non-truncated projected send.');
            abort_unless(hash_equals($step['preview_sha256'], $data['preview_sha256']), 409, 'Rendered preview changed; run dry preview again.');
            $preview = json_decode($step['preview'], true, flags: JSON_THROW_ON_ERROR);
            $id = $this->probes->issueSimulation($actor, $workspace, $data['destination_id'], $result['rule_id'], (int) $result['revision'], $preview);

            return ['id' => $id, 'state' => 'queued', 'estimated_cost' => null, 'destination_id' => $data['destination_id'], 'maximum_sends' => 1];
        }, 3);
    }

    public function status(User $actor, string $workspace, string $id): object
    {
        $this->preview->authorize($actor, $workspace);
        $row = DB::table('destination_probes')->where('workspace_id', $workspace)->where('id', $id)->where('purpose', 'simulation')->first(['id', 'destination_id', 'state', 'created_at', 'updated_at', 'expires_at']);
        abort_unless($row, 404);

        return $row;
    }
}
