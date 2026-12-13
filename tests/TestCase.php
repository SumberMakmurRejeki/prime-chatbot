<?php

namespace Tests;

use App\Models\User;
use App\Providers\TestingDatabaseServiceProvider;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /**
     * Validasi target database sebelum Laravel melakukan bootstrap aplikasi.
     * Ini mencegah RefreshDatabase menyentuh database produksi secara tidak sengaja.
     */
    public function createApplication()
    {
        $connection = getenv('DB_CONNECTION') ?: ($_ENV['DB_CONNECTION'] ?? null);
        $database = getenv('DB_DATABASE') ?: ($_ENV['DB_DATABASE'] ?? null);

        $isSqliteInMemory = $connection === 'sqlite' && $database === ':memory:';
        $approvedMySqlDatabase = TestingDatabaseServiceProvider::APPROVED_MYSQL_DATABASE;
        $isDedicatedMySql = $connection === 'mysql' && $database === $approvedMySqlDatabase;

        if (! $isSqliteInMemory && ! $isDedicatedMySql) {
            throw new \RuntimeException(
                "Unsafe test database target. Allowed targets are sqlite/:memory: or mysql/{$approvedMySqlDatabase}."
            );
        }

        return parent::createApplication();
    }

    /**
     * Simulasikan session akun PRIME yang sah untuk pengujian fitur bisnis.
     */
    protected function actingAsPrime(User $user, ?string $guard = null): static
    {
        $this->actingAs($user, $guard);

        $session = ['auth_session_version' => (int) $user->auth_session_version];

        if ($user->role === 'operator') {
            $session['operator_session_started_at'] = now()->toIso8601String();
        } else {
            $this->app['session']->forget('operator_session_started_at');
        }

        return $this->withSession($session);
    }
}
