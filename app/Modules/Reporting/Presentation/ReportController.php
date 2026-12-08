<?php

namespace App\Modules\Reporting\Presentation;

use App\Modules\Identity\Application\ApiKeys;
use App\Modules\Reporting\Application\ContentRetention;
use App\Modules\Reporting\Application\Reports;
use App\Modules\Reporting\Application\Retention;
use App\Modules\Reporting\Application\Rollups;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class ReportController
{
    public function __construct(private Reports $reports, private ApiKeys $keys, private Retention $retention, private ContentRetention $content, private Rollups $rollups) {}

    public function index(Request $request, string $workspace): Response
    {
        $this->reports->authorize($request->user(), $workspace);
        [$from, $to] = $this->reports->period($request->all());
        $dataset = $request->validate(['dataset' => 'nullable|in:alerts,deliveries,attempts,audit'])['dataset'] ?? 'alerts';
        $summary = $this->reports->summary($workspace, $from, $to);
        $history = $this->reports->history($workspace, $dataset, $from, $to, $request->all());
        $rawDays = DB::table('retention_settings')->where('workspace_id', $workspace)->value('raw_days');

        $contentDays = DB::table('content_retention_settings')->where('workspace_id', $workspace)->value('content_days');
        $rollups = $this->rollups->list($workspace, $from, $to);
        $yesterday = now()->utc()->subDay()->toDateString();

        return Inertia::render('Reports', compact('workspace', 'dataset', 'summary', 'history', 'rawDays', 'contentDays', 'rollups', 'yesterday'));
    }

    public function api(Request $request, string $workspace): JsonResponse
    {
        $this->keys->authorize($request->bearerToken(), $workspace, 'reports:read');
        [$from, $to] = $this->reports->period($request->all());

        return response()->json(['data' => $this->reports->summary($workspace, $from, $to)])->header('Cache-Control', 'no-store');
    }

    public function history(Request $request, string $workspace, string $dataset): JsonResponse
    {
        $this->keys->authorize($request->bearerToken(), $workspace, 'reports:read');
        [$from, $to] = $this->reports->period($request->all());

        return response()->json($this->reports->history($workspace, $dataset, $from, $to, $request->all()))->header('Cache-Control', 'no-store');
    }

    public function export(Request $request, string $workspace, string $dataset): StreamedResponse
    {
        $this->reports->authorize($request->user(), $workspace);
        [$from, $to] = $this->reports->period($request->all());
        $query = $this->reports->query($workspace, $dataset, $from, $to);
        $columns = Reports::DATASETS[$dataset][2];
        abort_if((clone $query)->orderBy('id')->offset(10000)->limit(1)->exists(), 422, 'Export exceeds 10000 rows; narrow the date range.');

        return response()->streamDownload(function () use ($query, $columns): void {
            $stream = fopen('php://output', 'w');
            fputcsv($stream, $columns, escape: '');
            foreach ($query->select($columns)->orderBy('id')->limit(10000)->cursor() as $row) {
                fputcsv($stream, array_map(fn ($column) => Reports::csvCell($row->{$column}), $columns), escape: '');
            }
            fclose($stream);
        }, $dataset.'.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'no-store']);
    }

    public function configure(Request $request, string $workspace): RedirectResponse
    {
        $this->reports->authorize($request->user(), $workspace);
        $data = $request->validate(['raw_days' => 'present|nullable|integer|min:1|max:3650', 'confirm' => 'required|accepted']);
        $this->retention->configure($request->user(), $workspace, $data['raw_days'] === null ? null : (int) $data['raw_days']);

        return redirect()->route('reports.index', $workspace);
    }

    public function configureContent(Request $request, string $workspace): RedirectResponse
    {
        $this->reports->authorize($request->user(), $workspace);
        $data = $request->validate(['content_days' => 'present|nullable|integer|min:1|max:3650', 'confirm' => 'required|accepted']);
        $this->content->configure($request->user(), $workspace, $data['content_days'] === null ? null : (int) $data['content_days']);

        return redirect()->route('reports.index', $workspace);
    }

    public function apiContent(Request $request, string $workspace): JsonResponse
    {
        $this->keys->authorize($request->bearerToken(), $workspace, 'retention:write');
        $data = $request->validate(['content_days' => 'present|nullable|integer|min:1|max:3650', 'confirm' => 'required|accepted']);
        $days = $data['content_days'] === null ? null : (int) $data['content_days'];
        DB::transaction(function () use ($request, $workspace, $days): void {
            DB::table('workspaces')->where('id', $workspace)->lockForUpdate()->first();
            $actor = $this->keys->authorize($request->bearerToken(), $workspace, 'retention:write');
            $this->content->configure($actor, $workspace, $days);
        }, 3);

        return response()->json(['data' => ['content_days' => $days]])->header('Cache-Control', 'no-store');
    }

    public function apiRetention(Request $request, string $workspace): JsonResponse
    {
        $this->keys->authorize($request->bearerToken(), $workspace, 'reports:read');

        return response()->json(['data' => [
            'raw_days' => DB::table('retention_settings')->where('workspace_id', $workspace)->value('raw_days'),
            'content_days' => DB::table('content_retention_settings')->where('workspace_id', $workspace)->value('content_days'),
        ]])->header('Cache-Control', 'no-store');
    }

    public function apiRollups(Request $request, string $workspace): JsonResponse
    {
        $this->keys->authorize($request->bearerToken(), $workspace, 'reports:read');
        [$from, $to] = $this->reports->period($request->all());

        return response()->json(['data' => $this->rollups->list($workspace, $from, $to)])->header('Cache-Control', 'no-store');
    }

    public function apiRefresh(Request $request, string $workspace): JsonResponse
    {
        $this->keys->authorize($request->bearerToken(), $workspace, 'reports:write');
        $request->validate(['from' => 'required|date_format:Y-m-d', 'to' => 'required|date_format:Y-m-d']);
        [$from, $to] = $this->reports->period($request->all());
        $days = $this->rollups->refresh($workspace, $from, $to);

        return response()->json(['data' => ['days' => $days]])->header('Cache-Control', 'no-store');
    }

    public function refresh(Request $request, string $workspace): RedirectResponse
    {
        $this->reports->authorize($request->user(), $workspace);
        $request->validate(['from' => 'required|date_format:Y-m-d', 'to' => 'required|date_format:Y-m-d']);
        [$from, $to] = $this->reports->period($request->all());
        $this->rollups->refresh($workspace, $from, $to);

        return redirect()->route('reports.index', ['workspace' => $workspace, 'from' => $from->toDateString(), 'to' => $to->copy()->subDay()->toDateString()]);
    }
}
