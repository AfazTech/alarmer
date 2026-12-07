<?php

namespace App\Modules\Templates\Application;

use App\Contracts\WorkspaceAuthorization;
use App\Models\User;
use App\Modules\Identity\Application\Audit;
use App\Modules\Identity\Domain\MembershipRole;
use App\Modules\Templates\Domain\Renderer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class Templates
{
    public function __construct(private WorkspaceAuthorization $access, private Audit $audit) {}

    public function authorize(User $actor, string $workspace): void
    {
        abort_unless($this->access->allows($actor, $workspace, MembershipRole::Owner, MembershipRole::Admin), 403);
    }

    public function publish(User $actor, string $workspace, string $name, array $definition, ?string $family = null): string
    {
        $this->authorize($actor, $workspace);
        validator(['name' => $name], ['name' => 'required|string|max:100'])->validate();
        Renderer::validate($definition);

        return DB::transaction(function () use ($actor, $workspace, $name, $definition, $family): string {
            DB::table('workspaces')->where('id', $workspace)->lockForUpdate()->first();
            $this->authorize($actor, $workspace);
            if ($family === null) {
                $family = (string) Str::ulid();
                DB::table('templates')->insert(['id' => $family, 'workspace_id' => $workspace, 'name' => $name, 'created_at' => now(), 'updated_at' => now()]);
            } else {
                $row = DB::table('templates')->where('workspace_id', $workspace)->where('id', $family)->first();
                abort_unless($row, 404);
                $family = $row->id;
            }
            $revision = 1 + (int) DB::table('template_versions')->where('workspace_id', $workspace)->where('template_id', $family)->max('revision');
            $id = (string) Str::ulid();
            DB::table('template_versions')->insert(['id' => $id, 'workspace_id' => $workspace, 'template_id' => $family, 'revision' => $revision, 'definition' => json_encode($definition, JSON_THROW_ON_ERROR), 'created_at' => now()]);
            $this->audit->record($workspace, $actor->id, 'template.published', ['template_id' => $family, 'version_id' => $id]);

            return $id;
        }, 3);
    }

    public static function snapshot(string $workspace, array $step): ?array
    {
        if (isset($step['template'])) {
            return Renderer::validate($step['template']);
        }
        if (! isset($step['template_version_id'])) {
            return null;
        }
        $row = DB::table('template_versions')->where('workspace_id', $workspace)->where('id', $step['template_version_id'])->first();
        if (! $row) {
            throw ValidationException::withMessages(['definition' => 'Invalid template revision.']);
        }

        return Renderer::validate(json_decode($row->definition, true, flags: JSON_THROW_ON_ERROR));
    }
}
