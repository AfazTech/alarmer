<?php

namespace App\Modules\Templates\Presentation;

use App\Modules\Templates\Application\Templates;
use App\Modules\Templates\Domain\Renderer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

final class TemplateController
{
    public function __construct(private Templates $templates) {}

    public function index(Request $request, string $workspace): Response
    {
        $this->templates->authorize($request->user(), $workspace);
        $versions = DB::table('template_versions as v')->join('templates as t', function ($join): void {
            $join->on('v.workspace_id', '=', 't.workspace_id')->on('v.template_id', '=', 't.id');
        })->where('v.workspace_id', $workspace)->select('v.id', 'v.template_id', 'v.revision', 'v.definition', 't.name')->orderByDesc('v.id')->paginate(25);

        return Inertia::render('Templates', compact('workspace', 'versions'));
    }

    public function publish(Request $request, string $workspace): RedirectResponse
    {
        $this->templates->authorize($request->user(), $workspace);
        $data = $request->validate(['name' => 'required|string|max:100', 'definition' => 'required|string|max:65536', 'template_id' => 'nullable|string|size:26']);
        $this->templates->publish($request->user(), $workspace, $data['name'], $this->decode($data['definition']), $data['template_id'] ?? null);

        return redirect()->route('templates.index', $workspace);
    }

    public function preview(Request $request, string $workspace): JsonResponse
    {
        $this->templates->authorize($request->user(), $workspace);
        $data = $request->validate(['definition' => 'required|string|max:65536', 'context' => 'required|string|max:65536', 'channel' => 'required|in:telegram,email,webhook,bale,sms,call,push']);

        try {
            $result = Renderer::render($this->decode($data['definition']), $data['channel'], $this->decode($data['context']));
        } catch (\JsonException) {
            throw ValidationException::withMessages(['template' => 'Invalid preview values.']);
        }

        return response()->json(['data' => $result])->header('Cache-Control', 'no-store');
    }

    private function decode(string $value): array
    {
        try {
            $decoded = json_decode($value, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw ValidationException::withMessages(['definition' => 'Invalid JSON.']);
        }
        if (! is_array($decoded)) {
            throw ValidationException::withMessages(['definition' => 'Expected an object.']);
        }

        return $decoded;
    }
}
