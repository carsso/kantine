<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantRolesAndPermissionsService;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class TenantAdminMiddlewareTest extends TestCase
{
    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::factory()->create();
        app(TenantRolesAndPermissionsService::class)->createTenantRolesAndPermissions();

        Route::middleware(['tenant', 'tenant-admin'])->get('/{tenantSlug}/test-admin', fn () => 'ok');
        Route::middleware(['tenant-admin'])->get('/_test/without/tenant', fn () => 'ok');
    }

    private function admin(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    public function test_it_lets_the_admins_of_the_tenant_in(): void
    {
        $this->actingAs($this->admin('Tenant Admin '.$this->tenant->slug))
            ->get('/'.$this->tenant->slug.'/test-admin')
            ->assertOk();

        $this->actingAs($this->admin('Super Admin'))
            ->get('/'.$this->tenant->slug.'/test-admin')
            ->assertOk();
    }

    public function test_it_rejects_an_anonymous_visitor(): void
    {
        $this->get('/'.$this->tenant->slug.'/test-admin')->assertForbidden();
    }

    public function test_it_rejects_the_admin_of_another_tenant(): void
    {
        $other = Tenant::factory()->create();

        $this->actingAs($this->admin('Tenant Admin '.$this->tenant->slug))
            ->get('/'.$other->slug.'/test-admin')
            ->assertForbidden();
    }

    public function test_it_rejects_a_route_without_a_tenant(): void
    {
        $this->actingAs($this->admin('Super Admin'))
            ->get('/_test/without/tenant')
            ->assertForbidden();
    }
}
