<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Identity\Application\ApiKeys;
use App\Modules\Identity\Application\InitializeOwner;
use App\Modules\Identity\Infrastructure\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MembersTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_can_manage_members_and_demotion_revokes_keys(): void
    {
        $owner = app(InitializeOwner::class)->execute('Owner', 'owner@example.invalid', 'test-password-123', 'Personal');
        $workspace = Workspace::firstOrFail();
        $user = User::create(['name' => 'Member', 'email' => 'member@example.invalid', 'password' => 'test-password-123']);
        $path = '/workspaces/'.$workspace->id.'/members';
        $this->actingAs($owner)->post($path, ['email' => $user->email, 'role' => 'admin'])->assertRedirect();
        $token = app(ApiKeys::class)->issue($user, $workspace->id, 'test', 30);
        $this->actingAs($user)->post($path, ['email' => $owner->email, 'role' => 'viewer'])->assertForbidden();
        $this->actingAs($owner)->post($path, ['email' => $user->email, 'role' => 'viewer'])->assertRedirect();
        $this->withToken($token)->getJson('/api/v1/workspaces/'.$workspace->id)->assertUnauthorized();
        $this->delete($path.'/'.$owner->id)->assertForbidden();
        $this->delete($path.'/'.$user->id)->assertRedirect();
        $this->assertDatabaseMissing('memberships', ['workspace_id' => $workspace->id, 'user_id' => $user->id]);
        $this->actingAs($user)->get('/workspaces/'.$workspace->id)->assertForbidden();
        $this->assertNotNull(DB::table('api_keys')->first()->revoked_at);
    }
}
