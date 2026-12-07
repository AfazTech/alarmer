<?php

namespace Tests\Feature;

use App\Contracts\WorkspaceAuthorization;
use App\Models\User;
use App\Modules\Identity\Application\ApiKeys;
use App\Modules\Identity\Application\InitializeOwner;
use App\Modules\Identity\Infrastructure\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class IdentityTest extends TestCase
{
    use RefreshDatabase;

    private function owner(): User
    {
        return app(InitializeOwner::class)->execute('Owner', 'owner@example.invalid', 'test-password-123', 'Personal');
    }

    public function test_install_is_one_time_and_login_works(): void
    {
        $user = $this->owner();
        $this->assertDatabaseHas('memberships', ['user_id' => $user->id, 'role' => 'owner']);
        $this->post('/login', ['email' => $user->email, 'password' => 'wrong'])->assertSessionHasErrors();
        $this->post('/login', ['email' => $user->email, 'password' => 'test-password-123'])->assertRedirect('/workspaces');
        $this->get('/workspaces')->assertOk()->assertSee('Personal');
        $this->post('/logout')->assertRedirect('/login');
        $this->assertGuest();
        $this->expectException(ValidationException::class);
        $this->owner();
    }

    public function test_workspace_and_api_key_isolation_and_revocation(): void
    {
        $owner = $this->owner();
        $first = Workspace::firstOrFail();
        $second = Workspace::create(['name' => 'Other']);
        $this->actingAs($owner)->get('/workspaces/'.$second->id)->assertForbidden();
        $this->post('/workspaces/'.$second->id.'/keys', ['name' => 'bad', 'days' => 30])->assertForbidden();
        $response = $this->post('/workspaces/'.$first->id.'/keys', ['name' => 'test', 'days' => 30])->assertOk();
        preg_match('/alm_[a-f0-9]{64}/', $response->getContent(), $matches);
        $token = $matches[0];
        $key = DB::table('api_keys')->first();
        $this->assertSame(hash('sha256', $token), $key->token_hash);
        $this->withToken($token)->getJson('/api/v1/workspaces/'.$first->id)->assertOk()->assertJsonPath('data.id', $first->id);
        $this->getJson('/api/v1/workspaces/'.$second->id)->assertForbidden();
        $this->delete('/workspaces/'.$second->id.'/keys/'.$key->id)->assertForbidden();
        $this->delete('/workspaces/'.$first->id.'/keys/'.$key->id)->assertRedirect();
        $this->getJson('/api/v1/workspaces/'.$first->id)->assertUnauthorized();
        $this->assertDatabaseHas('audit_logs', ['workspace_id' => $first->id, 'action' => 'api_key.revoked']);
    }

    public function test_token_expiry_and_scope_are_enforced(): void
    {
        $owner = $this->owner();
        $space = Workspace::firstOrFail();
        $this->assertNotNull(app(WorkspaceAuthorization::class)->role($owner, $space->id));
        $token = app(ApiKeys::class)->issue($owner, $space->id, 'short-lived', 1);
        $hash = hash('sha256', $token);
        $this->actingAs($owner)->get('/workspaces/'.$space->id)->assertOk()->assertDontSee($hash)->assertDontSee($token);
        $this->getJson('/api/v1/workspaces/'.$space->id)->assertUnauthorized();
        $this->withToken($token)->getJson('/api/v1/workspaces/'.$space->id)->assertOk();
        DB::table('api_keys')->where('token_hash', $hash)->update(['scopes' => '[]']);
        $this->getJson('/api/v1/workspaces/'.$space->id)->assertForbidden();
        DB::table('api_keys')->where('token_hash', $hash)->update(['expires_at' => now()->subMinute()]);
        $this->getJson('/api/v1/workspaces/'.$space->id)->assertUnauthorized();
    }

    public function test_viewer_cannot_manage_keys(): void
    {
        $this->owner();
        $space = Workspace::firstOrFail();
        $viewer = User::create(['name' => 'Viewer', 'email' => 'viewer@example.invalid', 'password' => 'test-password']);
        DB::table('memberships')->insert(['workspace_id' => $space->id, 'user_id' => $viewer->id, 'role' => 'viewer']);
        $this->actingAs($viewer)->get('/workspaces/'.$space->id)->assertOk()->assertDontSee('Create key');
        $this->post('/workspaces/'.$space->id.'/keys', ['name' => 'test', 'days' => 30])->assertForbidden();
    }
}
