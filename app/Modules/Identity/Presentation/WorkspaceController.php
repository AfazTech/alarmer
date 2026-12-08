<?php

namespace App\Modules\Identity\Presentation;

use App\Contracts\WorkspaceAuthorization;
use App\Modules\Identity\Application\ApiKeys;
use App\Modules\Identity\Domain\MembershipRole;
use App\Modules\Identity\Infrastructure\Workspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

final class WorkspaceController
{
    public function __construct(private WorkspaceAuthorization $access, private ApiKeys $keys) {}

    public function index(Request $request): InertiaResponse
    {
        $spaces = DB::table('workspaces')->join('memberships', 'memberships.workspace_id', '=', 'workspaces.id')
            ->where('memberships.user_id', $request->user()->id)
            ->select('workspaces.id', 'workspaces.name', 'memberships.role')->orderBy('workspaces.name')->paginate(25);

        return Inertia::render('Workspaces', compact('spaces'));
    }

    public function show(Request $request, string $workspace): InertiaResponse
    {
        $role = $this->access->role($request->user(), $workspace);
        abort_unless($role, 403);
        $space = Workspace::findOrFail($workspace);
        $manage = in_array($role, [MembershipRole::Owner, MembershipRole::Admin], true);
        $keys = $manage ? DB::table('api_keys')->where('workspace_id', $workspace)->select('id', 'name', 'expires_at', 'revoked_at', 'scopes')->orderByDesc('created_at')->paginate(25, pageName: 'keys') : [];
        $audit = $manage ? DB::table('audit_logs')->where('workspace_id', $workspace)->select('action', 'created_at')->orderByDesc('created_at')->paginate(25, pageName: 'audit') : [];

        $members = $role === MembershipRole::Owner ? DB::table('memberships')->join('users', 'users.id', '=', 'memberships.user_id')->where('memberships.workspace_id', $workspace)->select('users.id', 'users.name', 'users.email', 'memberships.role')->orderBy('users.id')->paginate(25, pageName: 'members') : [];

        return Inertia::render('Workspace', ['space' => $space, 'role' => $role->value, 'manage' => $manage, 'keys' => $keys, 'audit' => $audit, 'members' => $members, 'availableScopes' => $manage ? ApiKeys::SCOPES : []]);
    }

    public function issue(Request $request, string $workspace): Response
    {
        $data = $request->validate(['name' => 'required|string|max:100', 'days' => 'required|integer|min:1|max:365', 'scopes' => 'sometimes|array|min:1|max:'.count(ApiKeys::SCOPES), 'scopes.*' => ApiKeys::scopeRules()['scopes.*']]);
        $token = $this->keys->issue($request->user(), $workspace, $data['name'], (int) $data['days'], $data['scopes'] ?? ['workspace:read']);

        return response()->view('workspaces.token', compact('workspace', 'token'))->header('Cache-Control', 'no-store');
    }

    public function revoke(Request $request, string $workspace, string $key): RedirectResponse
    {
        $this->keys->revoke($request->user(), $workspace, $key);

        return redirect()->route('workspaces.show', $workspace);
    }

    public function apiShow(Request $request, string $workspace): JsonResponse
    {
        $this->keys->authorize($request->bearerToken(), $workspace, 'workspace:read');
        $space = Workspace::findOrFail($workspace);

        return response()->json(['data' => ['id' => $space->id, 'name' => $space->name]])->header('Cache-Control', 'no-store');
    }
}
