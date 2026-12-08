<?php

namespace App\Modules\Reporting\Application;

use App\Contracts\WorkspaceAuthorization;
use App\Models\User;
use App\Modules\Identity\Domain\MembershipRole;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\Cursor;
use Illuminate\Pagination\CursorPaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class Reports
{
    public const DATASETS = [
        'alerts' => ['alerts', 'created_at', ['id', 'rule_id', 'state', 'title', 'severity', 'occurrences', 'created_at', 'acknowledged_at', 'resolved_at', 'storm_suppressed', 'content_pruned_at']],
        'deliveries' => ['deliveries', 'created_at', ['id', 'alert_id', 'destination_id', 'phase', 'state', 'attempt_count', 'due_at', 'created_at', 'updated_at']],
        'attempts' => ['delivery_attempts', 'started_at', ['id', 'delivery_id', 'number', 'state', 'error_code', 'provider_instance_id', 'provider_revision', 'started_at', 'finished_at', 'receipt_state', 'receipt_at']],
        'audit' => ['audit_logs', 'created_at', ['id', 'actor_id', 'action', 'created_at']],
    ];

    public function __construct(private WorkspaceAuthorization $access) {}

    public function authorize(User $actor, string $workspace): void
    {
        abort_unless($this->access->allows($actor, $workspace, MembershipRole::Owner, MembershipRole::Admin), 403);
    }

    public function period(array $input): array
    {
        $data = validator($input, ['from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d'])->validate();
        $from = Carbon::parse($data['from'] ?? now()->utc()->subDays(6)->toDateString(), 'UTC')->startOfDay();
        $to = Carbon::parse($data['to'] ?? now()->utc()->toDateString(), 'UTC')->startOfDay()->addDay();
        abort_unless($from->lt($to) && $from->diffInDays($to) <= 90, 422, 'Select a range of 1\u201390 UTC calendar days.');

        return [$from, $to];
    }

    public function query(string $workspace, string $dataset, Carbon $from, Carbon $to): Builder
    {
        abort_unless(isset(self::DATASETS[$dataset]), 404);
        [$table, $date] = self::DATASETS[$dataset];

        return DB::table($table)->where('workspace_id', $workspace)->where($date, '>=', $from)->where($date, '<', $to);
    }

    public function history(string $workspace, string $dataset, Carbon $from, Carbon $to, array $input): array
    {
        $data = validator($input, ['per_page' => 'nullable|integer|min:1|max:100', 'cursor' => 'nullable|string|max:1024'])->validate();
        $columns = self::DATASETS[$dataset][2];
        $cursor = $data['cursor'] ?? null;
        if ($cursor !== null) {
            $decoded = Cursor::fromEncoded($cursor);
            try {
                $id = $decoded?->parameter('id');
            } catch (\UnexpectedValueException) {
                $id = null;
            }
            abort_unless($decoded && is_bool($decoded->toArray()['_pointsToNextItems']) && is_string($id) && preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/Di', $id), 422, 'Invalid cursor.');
        }

        /** @var CursorPaginator $page */
        $page = $this->query($workspace, $dataset, $from, $to)->select($columns)->orderByDesc('id')->cursorPaginate((int) ($data['per_page'] ?? 25), $columns, 'cursor', $cursor);

        return $page->withQueryString()->appends(['from' => $from->toDateString(), 'to' => $to->copy()->subDay()->toDateString()])->toArray();
    }

    public function summary(string $workspace, Carbon $from, Carbon $to): array
    {
        $alerts = $this->query($workspace, 'alerts', $from, $to);
        $deliveries = $this->query($workspace, 'deliveries', $from, $to);
        $attempts = $this->query($workspace, 'attempts', $from, $to);
        $distribution = fn (Builder $q, string $field): array => (clone $q)->select($field)->selectRaw('COUNT(*) AS total')->groupBy($field)->orderBy($field)->pluck('total', $field)->map(fn ($n) => (int) $n)->all();
        $sqlite = DB::connection()->getDriverName() === 'sqlite';
        $duration = function (string $end) use ($alerts, $sqlite): array {
            $expr = $sqlite ? "CAST(strftime('%s', $end) AS INTEGER) - CAST(strftime('%s', created_at) AS INTEGER)" : "TIMESTAMPDIFF(SECOND, created_at, $end)";
            $row = (clone $alerts)->whereNotNull($end)->whereColumn($end, '>=', 'created_at')->selectRaw("COUNT(*) AS samples, AVG($expr) AS seconds")->first();

            return ['samples' => (int) $row->samples, 'seconds' => $row->seconds === null ? null : round((float) $row->seconds, 2)];
        };
        // Qualify the base fields before joining to avoid ambiguous timestamps/workspace.
        $channels = DB::table('deliveries as l')->join('destinations as d', function ($join): void {
            $join->on('l.workspace_id', '=', 'd.workspace_id')->on('l.destination_id', '=', 'd.id');
        })->where('l.workspace_id', $workspace)->where('l.created_at', '>=', $from)->where('l.created_at', '<', $to)->select('d.channel', 'l.state')->selectRaw('COUNT(*) AS total')->groupBy('d.channel', 'l.state')->orderBy('d.channel')->orderBy('l.state')->get();
        $providers = (clone $attempts)->whereNotNull('provider_instance_id')->select('provider_instance_id', 'state')->selectRaw('COUNT(*) AS total')->groupBy('provider_instance_id', 'state')->orderBy('provider_instance_id')->orderBy('state')->limit(500)->get();

        return [
            'from' => $from->toDateString(), 'to' => $to->copy()->subDay()->toDateString(),
            'alerts' => $distribution($alerts, 'state'), 'severities' => $distribution($alerts, 'severity'),
            'deliveries' => $distribution($deliveries, 'state'), 'attempts' => $distribution($attempts, 'state'),
            'receipts' => $distribution((clone $attempts)->whereNotNull('receipt_state'), 'receipt_state'),
            'storm_suppressed' => (clone $alerts)->where('storm_suppressed', true)->count(),
            'mtta' => $duration('acknowledged_at'), 'mttr' => $duration('resolved_at'),
            'channels' => $channels, 'providers' => $providers, 'provider_rows_limited_to' => 500,
            'credit_usage' => null,
        ];
    }

    public static function csvCell(mixed $value): string
    {
        $text = (string) ($value ?? '');

        // Neutralize spreadsheet formulas, including leading control/space characters.
        return preg_match('/^[\x00-\x20]*[=+\-@]/', $text) || preg_match('/^[\t\r\n]/', $text) ? "'".$text : $text;
    }
}
