<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Identity\Application\WorkspaceAccess;
use App\Modules\Identity\Domain\MembershipRole;
use App\Modules\Identity\Infrastructure\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class FoundationTest extends TestCase
{
    use RefreshDatabase;

    public function test_health_and_landing_page(): void
    {
        $this->get('/up')->assertOk();
        $this->get('/')->assertOk()->assertSee('Alarmer');
        $this->get('/register')->assertNotFound();
    }

    public function test_membership_is_scoped_to_workspace(): void
    {
        $user = User::create(['name' => 'Test', 'email' => 'test@example.invalid', 'password' => 'test-password']);
        $first = Workspace::create(['name' => 'First']);
        $second = Workspace::create(['name' => 'Second']);
        DB::table('memberships')->insert(['workspace_id' => $first->id, 'user_id' => $user->id, 'role' => 'viewer']);
        $access = app(WorkspaceAccess::class);
        $this->assertTrue($access->allows($user, $first->id, MembershipRole::Viewer));
        $this->assertFalse($access->allows($user, $first->id, MembershipRole::Owner));
        $this->assertFalse($access->allows($user, $second->id, MembershipRole::Viewer));
    }
}
