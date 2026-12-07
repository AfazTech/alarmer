<?php

namespace App\Modules\Identity\Presentation;

use App\Modules\Identity\Application\Members;
use App\Modules\Identity\Domain\MembershipRole;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class MemberController
{
    public function __construct(private Members $members) {}

    public function store(Request $request, string $workspace): RedirectResponse
    {
        $data = $request->validate(['email' => 'required|email|max:254', 'role' => 'required|in:admin,operator,viewer']);
        $this->members->assign($request->user(), $workspace, $data['email'], MembershipRole::from($data['role']));

        return redirect()->route('workspaces.show', $workspace);
    }

    public function destroy(Request $request, string $workspace, int $member): RedirectResponse
    {
        $this->members->remove($request->user(), $workspace, $member);

        return redirect()->route('workspaces.show', $workspace);
    }
}
