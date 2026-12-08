<?php

namespace App\Modules\Contacts\Application;

use App\Contracts\WorkspaceAuthorization;
use App\Models\User;
use App\Modules\Identity\Application\Audit;
use App\Modules\Identity\Domain\MembershipRole;
use DateTimeImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class Directory
{
    public const TABLES = ['contact' => 'contacts', 'group' => 'contact_groups', 'rotation' => 'on_call_rotations'];

    public function __construct(private WorkspaceAuthorization $access, private Audit $audit) {}

    public function authorize(User $actor, string $workspace): void
    {
        abort_unless($this->access->allows($actor, $workspace, MembershipRole::Owner, MembershipRole::Admin), 403);
    }

    public function save(User $actor, string $workspace, string $kind, array $input, ?string $id = null): string
    {
        $this->authorize($actor, $workspace);
        abort_unless(isset(self::TABLES[$kind]), 404);
        validator($input, ['name' => 'required|string|max:100', 'members' => 'required|array|min:1|max:10', 'members.*' => 'required|string|size:26|distinct'])->validate();
        abort_unless(array_is_list($input['members']), 422);
        $members = array_map('strtoupper', $input['members']);
        abort_unless(count(array_unique($members)) === count($members), 422);
        $fields = ['name' => $input['name'], $kind === 'contact' ? 'destination_ids' : 'contact_ids' => json_encode($members, JSON_THROW_ON_ERROR)];
        if ($kind === 'contact') {
            validator($input, ['require_verified' => 'sometimes|boolean'])->validate();
            $fields['require_verified'] = (bool) ($input['require_verified'] ?? false);
        }
        if ($kind === 'rotation') {
            validator($input, ['starts_at' => 'required|string|max:40', 'shift_seconds' => 'required|integer|min:60|max:2592000', 'timezone' => 'required|timezone:all'])->validate();
            $fields += ['starts_at' => self::instant($input['starts_at']), 'shift_seconds' => (int) $input['shift_seconds'], 'timezone' => $input['timezone']];
        }

        return DB::transaction(function () use ($actor, $workspace, $kind, $members, $fields, $id): string {
            DB::table('workspaces')->where('id', $workspace)->lockForUpdate()->first();
            $this->authorize($actor, $workspace);
            abort_unless(DB::table($kind === 'contact' ? 'destinations' : 'contacts')->where('workspace_id', $workspace)->whereIn('id', $members)->count() === count($members), 422, 'Invalid member.');
            if ($id === null) {
                $id = (string) Str::ulid();
                DB::table(self::TABLES[$kind])->insert($fields + ['id' => $id, 'workspace_id' => $workspace, 'created_at' => now(), 'updated_at' => now()]);
            } else {
                $row = DB::table(self::TABLES[$kind])->where('workspace_id', $workspace)->where('id', $id)->first();
                abort_unless($row, 404);
                $id = $row->id;
                DB::table(self::TABLES[$kind])->where('workspace_id', $workspace)->where('id', $id)->update($fields + ['updated_at' => now()]);
            }
            $this->audit->record($workspace, $actor->id, 'directory.'.$kind.'.saved', ['id' => $id]);

            return $id;
        }, 3);
    }

    public function override(User $actor, string $workspace, string $rotation, array $input): string
    {
        $this->authorize($actor, $workspace);
        validator($input, ['contact_id' => 'required|string|size:26', 'starts_at' => 'required|string|max:40', 'ends_at' => 'required|string|max:40'])->validate();
        $start = self::instant($input['starts_at']);
        $end = self::instant($input['ends_at']);
        abort_unless($end > $start, 422, 'End must be after start.');

        return DB::transaction(function () use ($actor, $workspace, $rotation, $input, $start, $end): string {
            DB::table('workspaces')->where('id', $workspace)->lockForUpdate()->first();
            $this->authorize($actor, $workspace);
            $row = DB::table('on_call_rotations')->where('workspace_id', $workspace)->where('id', $rotation)->first();
            abort_unless($row, 404);
            $contact = DB::table('contacts')->where('workspace_id', $workspace)->where('id', $input['contact_id'])->first();
            abort_unless($contact, 422);
            abort_if(DB::table('on_call_overrides')->where('workspace_id', $workspace)->where('rotation_id', $row->id)->where('starts_at', '<', $end)->where('ends_at', '>', $start)->exists(), 422, 'Overlapping override.');
            $id = (string) Str::ulid();
            DB::table('on_call_overrides')->insert(['id' => $id, 'workspace_id' => $workspace, 'rotation_id' => $row->id, 'contact_id' => $contact->id, 'starts_at' => $start, 'ends_at' => $end, 'created_at' => now(), 'updated_at' => now()]);
            $this->audit->record($workspace, $actor->id, 'directory.override.created', ['id' => $id]);

            return $id;
        }, 3);
    }

    public static function instant(string $value): Carbon
    {
        if (! preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:Z|[+-]\d\d:\d\d)$/D', $value)) {
            throw ValidationException::withMessages(['time' => 'RFC3339 timestamp required.']);
        }
        try {
            $date = new DateTimeImmutable($value);
            $errors = DateTimeImmutable::getLastErrors();
            if ($errors !== false && ($errors['warning_count'] || $errors['error_count'])) {
                throw new \RuntimeException('Invalid timestamp.');
            }

            return Carbon::instance($date)->utc();
        } catch (\Exception) {
            throw ValidationException::withMessages(['time' => 'Invalid timestamp.']);
        }
    }

    public static function contactAt(string $workspace, object $rotation, Carbon $at): ?string
    {
        $override = DB::table('on_call_overrides')->where('workspace_id', $workspace)->where('rotation_id', $rotation->id)->where('starts_at', '<=', $at)->where('ends_at', '>', $at)->first();
        if ($override) {
            return $override->contact_id;
        }
        $elapsed = $at->getTimestamp() - Carbon::parse($rotation->starts_at, 'UTC')->getTimestamp();
        if ($elapsed < 0) {
            return null;
        }
        $contacts = json_decode($rotation->contact_ids, true, flags: JSON_THROW_ON_ERROR);

        return $contacts[intdiv($elapsed, $rotation->shift_seconds) % count($contacts)];
    }

    private static function contactDestinations(string $workspace, object $contact): array
    {
        $ids = json_decode($contact->destination_ids, true, flags: JSON_THROW_ON_ERROR);
        if (! $contact->require_verified) {
            return $ids;
        }

        return DB::table('destinations as d')->leftJoin('provider_instances as p', function ($join): void {
            $join->on('d.workspace_id', '=', 'p.workspace_id')->on('d.provider_instance_id', '=', 'p.id');
        })->where('d.workspace_id', $workspace)->whereIn('d.id', $ids)->whereNotNull('d.verified_at')->where(function ($query): void {
            $query->whereNull('d.provider_instance_id')->orWhereColumn('d.verified_provider_revision', 'p.revision');
        })->pluck('d.id')->all();
    }

    /** Resolve at the nominal due time under the caller's workspace lock. */
    public static function destinations(string $workspace, string $kind, string $id, Carbon $at): array
    {
        $row = DB::table(self::TABLES[$kind])->where('workspace_id', $workspace)->where('id', $id)->first();
        if (! $row) {
            return [];
        }
        if ($kind === 'contact') {
            $ids = self::contactDestinations($workspace, $row);
        } else {
            $members = $kind === 'group' ? json_decode($row->contact_ids, true, flags: JSON_THROW_ON_ERROR) : array_filter([self::contactAt($workspace, $row, $at)]);
            $ids = [];
            foreach (DB::table('contacts')->where('workspace_id', $workspace)->whereIn('id', $members)->orderBy('id')->get() as $contact) {
                $ids = array_merge($ids, self::contactDestinations($workspace, $contact));
            }
        }

        return DB::table('destinations')->where('workspace_id', $workspace)->whereIn('id', array_unique($ids))->where('enabled', true)->orderBy('id')->pluck('id')->all();
    }
}
