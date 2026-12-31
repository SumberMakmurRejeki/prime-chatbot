<?php

namespace Tests\Feature;

use App\Http\Middleware\SecurityHeaders;
use App\Models\User;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Tests\TestCase;

/**
 * Regression security headers TASK-19.03.
 *
 * Middleware harus menambahkan header anti-sniffing, anti-framing, referrer,
 * Permissions-Policy, dan CSP Report-Only tanpa header penegak atau
 * unsafe-inline/unsafe-eval untuk script. HSTS hanya untuk request HTTPS
 * production pada host APP_URL ber-skema https yang sama persis (NOT
 * VERIFIED untuk hosting production aktual). Kecocokan konfigurasi ini
 * bukan validasi kepemilikan DNS. Jika downstream sudah menetapkan header
 * yang sama, nilai downstream tidak boleh ditimpa.
 */
class SecurityHeadersTest extends TestCase
{
    use RefreshDatabase;

    public function test_middleware_adds_baseline_security_headers(): void
    {
        $response = $this->runMiddleware(Request::create('http://prime.test/dashboard'));

        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertSame('SAMEORIGIN', $response->headers->get('X-Frame-Options'));
        $this->assertSame('strict-origin-when-cross-origin', $response->headers->get('Referrer-Policy'));
        $this->assertStringContainsString('camera=(self)', (string) $response->headers->get('Permissions-Policy'));
        $this->assertStringContainsString('microphone=()', (string) $response->headers->get('Permissions-Policy'));
    }

    public function test_registered_middleware_adds_headers_to_http_responses(): void
    {
        $operator = User::factory()->create(['role' => 'operator', 'is_active' => true]);

        $this->actingAsPrime($operator)
            ->get('/machine-access')
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
            ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
            ->assertHeaderMissing('Content-Security-Policy')
            ->assertHeaderMissing('Strict-Transport-Security');

        $manager = User::factory()->create([
            'role' => 'admin',
            'is_active' => true,
            'manage_ai' => true,
        ]);

        $this->actingAsPrime($manager)
            ->getJson(route('knowledge-documents.status'))
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
            ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
    }

    public function test_security_headers_are_present_on_denied_and_missing_pages(): void
    {
        $this->get('/machine-access')
            ->assertRedirect()
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        $operator = User::factory()->create(['role' => 'operator', 'is_active' => true]);

        $this->actingAsPrime($operator)
            ->get('/pm/master-checksheet')
            ->assertForbidden()
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN');

        $deniedJson = $this->actingAsPrime($operator)->getJson('/pm/master-checksheet');
        $deniedJson->assertForbidden();
        $this->assertSecurityHeaderContract($deniedJson);

        $this->get('/missing-security-header-test')
            ->assertNotFound()
            ->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    public function test_security_headers_are_present_on_gate_forbidden_response(): void
    {
        $admin = User::factory()->create([
            'role' => 'admin',
            'is_active' => true,
            'manage_ai' => false,
        ]);

        $html = $this->actingAsPrime($admin)->get('/settings/ai/providers');
        $html->assertForbidden();
        $this->assertSecurityHeaderContract($html);

        $json = $this->actingAsPrime($admin)->getJson('/settings/ai/providers');
        $json->assertForbidden();
        $this->assertSecurityHeaderContract($json);
    }

    public function test_middleware_adds_report_only_csp_without_enforcing_or_unsafe_script_sources(): void
    {
        $response = $this->runMiddleware(Request::create('https://prime-google.test/dashboard'));

        $csp = (string) $response->headers->get('Content-Security-Policy-Report-Only');

        $this->assertNotSame('', $csp);
        $this->assertStringContainsString("script-src 'self'", $csp);
        $this->assertStringNotContainsString("'unsafe-eval'", $csp);

        // unsafe-inline hanya boleh pada style-src untuk atribut style
        // Vuetify/Blade yang sudah terbukti, bukan untuk script.
        $this->assertStringNotContainsString("script-src 'self' 'unsafe-inline'", $csp);
        $this->assertNull($response->headers->get('Content-Security-Policy'));
    }

    public function test_middleware_adds_hsts_only_for_production_https_non_test_hosts(): void
    {
        $originalEnvironment = (string) $this->app->environment();
        $originalAppUrl = (string) config('app.url');

        try {
            $this->app->instance('env', 'production');
            config(['app.url' => 'https://prime.example.com']);

            $production = $this->runMiddleware(Request::create('https://prime.example.com/dashboard'));
            $this->assertSame('max-age=31536000', $production->headers->get('Strict-Transport-Security'));

            $testDomain = $this->runMiddleware(Request::create('https://prime-google.test/dashboard'));
            $this->assertNull($testDomain->headers->get('Strict-Transport-Security'));

            $plainHttp = $this->runMiddleware(Request::create('http://prime.example.com/dashboard'));
            $this->assertNull($plainHttp->headers->get('Strict-Transport-Security'));
        } finally {
            $this->app->instance('env', $originalEnvironment);
            config(['app.url' => $originalAppUrl]);
        }

        // Di luar production, host HTTPS mana pun tidak menerima HSTS.
        $local = $this->runMiddleware(Request::create('https://prime.example.com/dashboard'));
        $this->assertNull($local->headers->get('Strict-Transport-Security'));
    }

    public function test_middleware_does_not_add_hsts_for_different_host_or_http_app_url(): void
    {
        $originalEnvironment = (string) $this->app->environment();
        $originalAppUrl = (string) config('app.url');

        try {
            $this->app->instance('env', 'production');
            config(['app.url' => 'https://prime.example.com']);

            // Host berbeda, termasuk hostname internal dan domain tak terkait,
            // tidak menerima HSTS hanya karena mengandung titik.
            foreach (['https://service.internal/dashboard', 'https://example.com/dashboard', 'https://other.example.com/dashboard'] as $url) {
                $response = $this->runMiddleware(Request::create($url));
                $this->assertNull($response->headers->get('Strict-Transport-Security'), $url);
            }

            // APP_URL http tidak pernah mengaktifkan HSTS, bahkan pada host
            // yang sama.
            config(['app.url' => 'http://prime.example.com']);
            $httpAppUrl = $this->runMiddleware(Request::create('https://prime.example.com/dashboard'));
            $this->assertNull($httpAppUrl->headers->get('Strict-Transport-Security'));
        } finally {
            $this->app->instance('env', $originalEnvironment);
            config(['app.url' => $originalAppUrl]);
        }
    }

    public function test_middleware_preserves_downstream_security_headers(): void
    {
        $response = $this->runMiddleware(
            Request::create('https://prime.test/dashboard'),
            fn (): SymfonyResponse => new Response('ok', 200, [
                'X-Content-Type-Options' => 'custom-value',
                'Referrer-Policy' => 'no-referrer',
                'Permissions-Policy' => 'camera=()',
            ])
        );

        $this->assertSame('custom-value', $response->headers->get('X-Content-Type-Options'));
        $this->assertSame('no-referrer', $response->headers->get('Referrer-Policy'));
        $this->assertSame('camera=()', $response->headers->get('Permissions-Policy'));
    }

    private function assertSecurityHeaderContract(TestResponse $response): void
    {
        $response->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
            ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
            ->assertHeaderMissing('Content-Security-Policy');
        $this->assertStringContainsString('camera=(self)', (string) $response->headers->get('Permissions-Policy'));
        $this->assertStringContainsString("script-src 'self'", (string) $response->headers->get('Content-Security-Policy-Report-Only'));
    }

    /**
     * @param  null|Closure(Request): SymfonyResponse  $next
     */
    private function runMiddleware(Request $request, ?Closure $next = null): SymfonyResponse
    {
        $middleware = new SecurityHeaders;

        return $middleware->handle(
            $request,
            $next ?? static fn (Request $request): SymfonyResponse => new Response('ok')
        );
    }
}
