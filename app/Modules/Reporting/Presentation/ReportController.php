<?php

namespace App\Modules\Reporting\Presentation;

use App\Modules\Identity\Application\ApiKeys;
use App\Modules\Reporting\Application\Reports;
use App\Modules\Reporting\Application\Retention;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class ReportController
{
    public function __construct(private Reports $reports, private ApiKeys $keys, private Retention $retention) {}

    public function index(Request $request, string $workspace): Response
    {
        $this->reports->authorize($request->user(), $workspace);
        [$from, $to] = $this->reports->period($request->all());
        $dataset = $request->validate(['dataset' => 'nullable|in:alerts,deliveries,attempts,audit'])['dataset'] ?? 'alerts';
        $summary = $this->reports->summary($workspace, $from, $to);
        $history = $this->reports->history($workspace, $dataset, $from, $to, $request->all());
        $rawDays = DB::table('retention_settings')->where('workspace_id', $workspace)->value('raw_days');

        return Inertia::render('Reports', compact('workspace', 'dataset', 'summary', 'history', 'rawDays'));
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
}
