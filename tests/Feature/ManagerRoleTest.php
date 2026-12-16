<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Resources\UsersResource;
use App\Filament\Resources\UsersResource\Pages\CreateUser;
use App\Models\User;
use App\Support\ManagerRole;
use Database\Seeders\PermissionCatalogSeeder;
use Database\Seeders\SuperAdminRoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\CreatesOrbitalUsers;
use Tests\TestCase;

/**
 * Managers run the business side of the admin panel; the technical
 * pages stay super-admin only.
 */
class ManagerRoleTest extends TestCase
{
    use CreatesOrbitalUsers;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // The SIP proxy and TLS pages only exist on sites that run
        // Kamailio and manage their own certificates. Turn both on so
        // these tests measure the role, not the site's .env (CI's
        // .env.example has both off).
        config(['telephony.kamailio.enabled' => true, 'tls.enabled' => true]);

        $this->seed(PermissionCatalogSeeder::class);
        $this->seed(SuperAdminRoleSeeder::class);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function managerPages(): array
    {
        return [
            'dashboard' => ['/admin'],
            'clients' => ['/admin/clients'],
            'staff' => ['/admin/staff'],
            'groups' => ['/admin/groups'],
            'extensions' => ['/admin/extensions'],
            'hold music' => ['/admin/hold-music'],
            'personalities' => ['/admin/personalities'],
            'intake goals' => ['/admin/intake-goals'],
            'orchestrations' => ['/admin/orchestrations'],
            'voices' => ['/admin/voices'],
            'knowledge stores' => ['/admin/knowledge-stores'],
            'call history' => ['/admin/call-logs'],
            'platform branding' => ['/admin/platform-branding'],
        ];
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function technicianPages(): array
    {
        return [
            'roles' => ['/admin/roles'],
            'platform settings' => ['/admin/platform'],
            'providers' => ['/admin/providers'],
            'system setup' => ['/admin/setup'],
            'sip trunks' => ['/admin/sip-trunks'],
            'telephony settings' => ['/admin/telephony'],
            'sip proxy' => ['/admin/sip-proxy'],
            'failover' => ['/admin/failover'],
            'dispatch rules' => ['/admin/dispatch-rules'],
            'tls certificates' => ['/admin/tls-certificates'],
            'tools' => ['/admin/tools'],
        ];
    }

    #[DataProvider('managerPages')]
    public function test_manager_can_open_business_pages(string $url): void
    {
        $this->actingAs($this->makeUserWithTeamlessRole('manager'))
            ->get($url)
            ->assertOk();
    }

    #[DataProvider('technicianPages')]
    public function test_manager_cannot_open_technical_pages(string $url): void
    {
        $response = $this->actingAs($this->makeUserWithTeamlessRole('manager'))->get($url);

        // PanelRedirect turns Filament's 403 into a redirect home.
        $this->assertContains($response->status(), [302, 403]);
    }

    #[DataProvider('technicianPages')]
    public function test_super_admin_still_opens_technical_pages(string $url): void
    {
        $this->actingAs($this->makeUserWithTeamlessRole('super_admin'))
            ->get($url)
            ->assertOk();
    }

    public function test_supervisor_still_cannot_open_the_admin_panel(): void
    {
        $this->actingAs($this->makeUserWithTeamlessRole('supervisor'))
            ->get('/admin/clients')
            ->assertRedirect();
    }

    public function test_manager_role_is_seeded_without_technical_permissions(): void
    {
        $registrar = app(PermissionRegistrar::class);
        $registrar->setPermissionsTeamId(null);
        $role = Role::where('name', 'manager')->whereNull('team_id')->firstOrFail();
        $names = $role->permissions->pluck('name');

        $this->assertTrue($names->contains('client.view_any') || $names->contains('call_queue.update'));
        $this->assertTrue($names->contains('softphone.use'));
        $this->assertFalse($names->contains(fn ($n) => str_starts_with($n, 'sip_trunk.')));
        $this->assertFalse($names->contains(fn ($n) => str_starts_with($n, 'tooling.')));
        $this->assertFalse($names->contains(fn ($n) => str_starts_with($n, 'platform.')));
    }

    public function test_ensure_keeps_a_super_admins_permission_edits(): void
    {
        $registrar = app(PermissionRegistrar::class);
        $registrar->setPermissionsTeamId(null);
        $role = Role::where('name', 'manager')->whereNull('team_id')->firstOrFail();
        $role->syncPermissions(['softphone.use']);

        ManagerRole::ensure();

        $this->assertSame(['softphone.use'], $role->fresh()->permissions->pluck('name')->all());
    }

    public function test_manager_cannot_edit_a_super_admin_or_another_manager(): void
    {
        $manager = $this->makeUserWithTeamlessRole('manager');
        $admin = $this->makeUserWithTeamlessRole('super_admin');
        $otherManager = $this->makeUserWithTeamlessRole('manager');
        $operator = $this->makeUserWithTeamlessRole('operator');

        $this->assertFalse($manager->canManageUser($admin));
        $this->assertFalse($manager->canManageUser($otherManager));
        $this->assertTrue($manager->canManageUser($operator));

        $this->actingAs($manager);
        $this->assertFalse(UsersResource::canEdit($admin));
        $this->assertTrue(UsersResource::canEdit($operator));
        $this->assertContains($this->get('/admin/staff/'.$admin->id.'/edit')->status(), [302, 403]);
        $this->get('/admin/staff/'.$operator->id.'/edit')->assertOk();
    }

    public function test_manager_cannot_hand_out_manager_or_super_admin(): void
    {
        $this->actingAs($this->makeUserWithTeamlessRole('manager'));

        $options = UsersResource::assignableRoleOptions();

        $this->assertArrayHasKey('operator', $options);
        $this->assertArrayHasKey('supervisor', $options);
        $this->assertArrayNotHasKey('manager', $options);
        $this->assertArrayNotHasKey('super_admin', $options);
    }

    public function test_manager_creating_a_super_admin_is_rejected(): void
    {
        Notification::fake();
        $this->actingAs($this->makeUserWithTeamlessRole('manager'));

        Livewire::test(CreateUser::class)
            ->fillForm([
                'name' => 'Sneaky',
                'email' => 'sneaky@example.test',
                'role' => 'super_admin',
                'send_welcome_email' => false,
            ])
            ->call('create')
            ->assertHasFormErrors(['role']);

        $this->assertDatabaseMissing('users', ['email' => 'sneaky@example.test']);
    }

    public function test_super_admin_can_make_a_manager(): void
    {
        Notification::fake();
        $this->actingAs($this->makeUserWithTeamlessRole('super_admin'));

        Livewire::test(CreateUser::class)
            ->fillForm([
                'name' => 'Morgan',
                'email' => 'morgan@example.test',
                'role' => 'manager',
                'send_welcome_email' => false,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $user = User::where('email', 'morgan@example.test')->firstOrFail();
        $this->assertTrue($user->isManager());
        $this->assertTrue($user->canManagePlatform());
        $this->assertFalse($user->isSuperAdmin());
    }
}
