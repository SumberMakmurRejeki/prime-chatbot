<?php

namespace Tests\Feature\Dashboard;

use App\Models\GuestSession;
use App\Models\Location;
use App\Models\Machine;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class DashboardLayoutTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected User $operator;

    protected Machine $machine;

    protected function setUp(): void
    {
        parent::setUp();

        $location = Location::query()->create([
            'location_code' => 'LOC-01',
            'location_name' => 'Area Produksi',
            'is_active' => true,
        ]);

        $this->machine = Machine::query()->create([
            'location_id' => $location->id,
            'machine_code' => 'MC-001',
            'machine_name' => 'Air Compressor G1',
            'qr_token' => 'qr-air-compressor-g1',
            'is_active' => true,
        ]);

        $this->admin = User::query()->create([
            'name' => 'Admin PRIME',
            'username' => 'admin.prime',
            'password' => Hash::make('password'),
            'role' => 'admin',
            'is_active' => true,
        ]);

        $this->operator = User::query()->create([
            'name' => 'Operator PRIME',
            'username' => 'operator.prime',
            'password' => Hash::make('password'),
            'role' => 'operator',
            'is_active' => true,
        ]);
    }

    public function test_admin_dashboard_serves_inertia_shell_with_admin_bell_endpoints(): void
    {
        $response = $this->actingAsPrime($this->admin)->get('/dashboard');

        $response->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Dashboard')
            ->where('auth.role', 'admin')
            ->has('notificationEndpoints.index')
            ->has('notificationEndpoints.readAll')
            ->has('notificationEndpoints.readTemplate'));
    }

    public function test_guest_dashboard_props_keep_guest_identity_and_exclude_admin_capability(): void
    {
        $guestSession = GuestSession::query()->create([
            'guest_name' => 'Guest PRIME',
            'session_id' => 'guest-prime-session',
            'login_at' => now(),
        ]);

        $response = $this
            ->withSession([
                'guest_session_id' => $guestSession->id,
                'guest_name' => $guestSession->guest_name,
            ])
            ->get('/dashboard');

        $response->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Dashboard')
            ->where('auth.name', 'Guest PRIME')
            ->where('auth.role', 'guest')
            ->where('manageAi', false)
            ->where('notificationEndpoints', null));
    }

    public function test_operator_machine_page_uses_compact_shell_without_admin_sidebar(): void
    {
        $response = $this->actingAsPrime($this->operator)->get('/machines/MC-001');

        // Profil Operator memakai Inertia; shell ringkas dibuktikan oleh komponen
        // dan absennya data admin pada props, bukan markup sidebar Blade.
        $response->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Machine/Show')
            ->where('auth.role', 'operator')
            ->missing('notificationEndpoints'));
    }
}
