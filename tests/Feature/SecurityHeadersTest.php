<?php

namespace Tests\Feature;

use App\Http\Middleware\SecurityHeaders;
use App\Models\User;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Tests\TestCase;

/**
 * Regression security headers TASK-19.03.
 *
 * Middleware harus menambahkan header anti-sniffing, anti-framing, referrer,
 * dan Permissions-Policy. CSP dan HSTS tidak termasuk pada tahap ini
 * (NOT VERIFIED). Jika downstream sudah menetapkan header yang sama,
 * nilai downstream tidak boleh ditimpa.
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
            ->assertRedirect()
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN');

        $this->get('/missing-security-header-test')
            ->assertNotFound()
            ->assertHeader('X-Content-Type-Options', 'nosniff');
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
