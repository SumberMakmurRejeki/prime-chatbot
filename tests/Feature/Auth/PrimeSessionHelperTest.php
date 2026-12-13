<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PrimeSessionHelperTest extends TestCase
{
    use RefreshDatabase;

    public function test_prime_session_grants_operator_access_without_refreshing_its_lifetime(): void
    {
        $operator = User::factory()->create(['role' => 'operator']);

        $this->actingAsPrime($operator)->get('/machine-access')->assertOk();
        $startedAt = session('operator_session_started_at');

        $this->travel(479)->minutes();
        $this->get('/machine-access')->assertOk();
        $this->assertSame($startedAt, session('operator_session_started_at'));

        $this->travel(2)->minutes();
        $this->get('/machine-access')->assertRedirect('/login');
        $this->assertGuest();
    }

    public function test_native_acting_as_without_snapshot_is_rejected(): void
    {
        $operator = User::factory()->create(['role' => 'operator']);

        $this->actingAs($operator)->get('/machine-access')->assertRedirect('/login');
        $this->assertGuest();
    }

    public function test_stale_snapshot_is_rejected_after_prime_authentication(): void
    {
        $operator = User::factory()->create(['role' => 'operator']);

        $this->actingAsPrime($operator)
            ->withSession(['auth_session_version' => (int) $operator->auth_session_version + 1])
            ->get('/machine-access')
            ->assertRedirect('/login');
        $this->assertGuest();
    }
}
