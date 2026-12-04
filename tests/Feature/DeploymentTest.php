<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class DeploymentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Terlepas dari isi .env pengembang.
        config([
            'deployment.trusted_proxies' => null,
            'deployment.force_https' => false,
            'deployment.csp_mode' => 'off',
        ]);

        Route::get('api/_deployment/ip', fn (Request $request) => response()->json(['ip' => $request->ip()]));
    }

    protected function tearDown(): void
    {
        // Pengaturan proxy bersifat statis pada kelas Request.
        Request::setTrustedProxies([], Request::HEADER_X_FORWARDED_FOR);

        parent::tearDown();
    }

    /* ---------- Proxy tepercaya ---------- */

    public function test_forwarded_headers_are_ignored_by_default(): void
    {
        $this->withoutVite();

        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.5'])
            ->withHeaders(['X-Forwarded-Proto' => 'https'])
            ->get('/')
            ->assertHeaderMissing('Strict-Transport-Security');

        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.5'])
            ->withHeaders(['X-Forwarded-For' => '198.51.100.7'])
            ->getJson('api/_deployment/ip')
            ->assertJsonPath('ip', '10.0.0.5');
    }

    public function test_a_trusted_proxy_makes_https_and_the_client_ip_visible(): void
    {
        $this->withoutVite();
        config(['deployment.trusted_proxies' => '10.0.0.0/8']);

        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.5'])
            ->withHeaders(['X-Forwarded-Proto' => 'https'])
            ->get('/')
            ->assertHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');

        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.5'])
            ->withHeaders(['X-Forwarded-For' => '198.51.100.7'])
            ->getJson('api/_deployment/ip')
            ->assertJsonPath('ip', '198.51.100.7');
    }

    public function test_headers_from_an_untrusted_source_are_still_ignored(): void
    {
        $this->withoutVite();
        config(['deployment.trusted_proxies' => '10.0.0.0/8']);

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
            ->withHeaders(['X-Forwarded-Proto' => 'https'])
            ->get('/')
            ->assertHeaderMissing('Strict-Transport-Security');

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
            ->withHeaders(['X-Forwarded-For' => '198.51.100.7'])
            ->getJson('api/_deployment/ip')
            ->assertJsonPath('ip', '203.0.113.9');
    }

    public function test_a_wildcard_trusts_the_direct_connection(): void
    {
        $this->withoutVite();
        config(['deployment.trusted_proxies' => '*']);

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
            ->withHeaders(['X-Forwarded-Proto' => 'https'])
            ->get('/')
            ->assertHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
    }

    /* ---------- Paksa HTTPS ---------- */

    public function test_urls_use_the_request_scheme_unless_https_is_forced(): void
    {
        $this->withoutVite();

        $this->get('/')->assertOk();
        $this->assertStringStartsWith('http://', url('/contoh'));
    }

    public function test_forcing_https_changes_every_generated_url(): void
    {
        $this->withoutVite();
        config(['deployment.force_https' => true]);

        $this->get('/')->assertOk();
        $this->assertStringStartsWith('https://', url('/contoh'));
        $this->assertStringStartsWith('https://', asset('storage/avatars/a.jpg'));
    }

    /* ---------- Content-Security-Policy ---------- */

    public function test_csp_is_off_by_default(): void
    {
        $this->withoutVite();

        $this->get('/')
            ->assertHeaderMissing('Content-Security-Policy')
            ->assertHeaderMissing('Content-Security-Policy-Report-Only');
    }

    public function test_report_only_mode_reports_without_blocking_and_binds_the_nonce(): void
    {
        $this->withoutVite();
        config(['deployment.csp_mode' => 'report-only']);

        $response = $this->get('/')->assertOk();

        $response->assertHeaderMissing('Content-Security-Policy');

        $policy = (string) $response->headers->get('Content-Security-Policy-Report-Only');

        $this->assertMatchesRegularExpression("/'nonce-([^']+)'/", $policy);
        preg_match("/'nonce-([^']+)'/", $policy, $match);

        // Skrip merek yang tertanam membawa nonce yang sama.
        $response->assertSee('<script nonce="' . $match[1] . '">window.__SITE__', false);
    }

    public function test_enforce_mode_sends_the_blocking_header(): void
    {
        $this->withoutVite();
        config(['deployment.csp_mode' => 'enforce']);

        $this->get('/')
            ->assertHeader('Content-Security-Policy')
            ->assertHeaderMissing('Content-Security-Policy-Report-Only');
    }

    public function test_an_unknown_mode_is_treated_as_off(): void
    {
        $this->withoutVite();
        config(['deployment.csp_mode' => 'asal-asalan']);

        $this->get('/')->assertHeaderMissing('Content-Security-Policy')->assertHeaderMissing('Content-Security-Policy-Report-Only');
    }

    public function test_the_policy_is_strict_where_it_matters(): void
    {
        $this->withoutVite();
        config(['deployment.csp_mode' => 'enforce']);

        $policy = (string) $this->get('/')->headers->get('Content-Security-Policy');
        $directives = collect(explode('; ', $policy))->mapWithKeys(function (string $directive) {
            [$name, $value] = array_pad(explode(' ', $directive, 2), 2, '');

            return [$name => $value];
        });

        $script = $directives['script-src'];

        $this->assertStringStartsWith("'self' 'nonce-", $script);
        $this->assertStringContainsString("'wasm-unsafe-eval'", $script, 'Modul WebAssembly pemindai QR membutuhkannya.');
        $this->assertStringNotContainsString(" 'unsafe-inline'", ' ' . $script);
        $this->assertStringNotContainsString(" 'unsafe-eval'", ' ' . $script);
        $this->assertStringNotContainsString('http', $script, 'Skrip tidak boleh dimuat dari host lain.');

        $this->assertSame("'none'", $directives['object-src']);
        $this->assertSame("'self'", $directives['base-uri']);
        $this->assertSame("'self'", $directives['form-action']);
        $this->assertSame("'self'", $directives['frame-ancestors']);
        $this->assertSame("'self'", $directives['connect-src']);
        $this->assertSame("'self'", $directives['default-src']);
    }

    public function test_every_request_gets_a_fresh_nonce_and_json_responses_get_no_policy(): void
    {
        $this->withoutVite();
        config(['deployment.csp_mode' => 'enforce']);

        $nonce = function (): string {
            preg_match("/'nonce-([^']+)'/", (string) $this->get('/')->headers->get('Content-Security-Policy'), $match);

            return $match[1];
        };

        $this->assertNotSame($nonce(), $nonce());

        $this->getJson('/api/public/home')->assertOk()->assertHeaderMissing('Content-Security-Policy');
    }

    /* ---------- Berkas rilis ---------- */

    public function test_the_design_playground_is_gone(): void
    {
        $this->assertFileDoesNotExist(resource_path('js/pages/public/DesignSystemPage.vue'));

        $router = (string) file_get_contents(resource_path('js/router/index.js'));

        $this->assertStringNotContainsString('DesignSystemPage', $router);
        $this->assertStringNotContainsString("'/design'", $router);
    }

    public function test_the_qr_scanner_wasm_is_self_hosted_and_loaded_before_the_camera_pages(): void
    {
        $module = (string) file_get_contents(resource_path('js/services/scannerWasm.js'));

        $this->assertStringContainsString('zxing_reader.wasm', $module);
        $this->assertStringContainsString('?url', $module);
        $this->assertStringNotContainsString('jsdelivr', $module);
        $this->assertStringNotContainsString('unpkg', $module);

        $router = (string) file_get_contents(resource_path('js/router/index.js'));

        $this->assertStringContainsString("import('@/services/scannerWasm')", $router);
        $this->assertSame(2, substr_count($router, 'beforeEnter: scannerReady'), 'Halaman Validasi QR dan Kendaraan Keluar harus memuatnya.');
    }

    public function test_the_production_env_template_is_safe(): void
    {
        $env = (string) file_get_contents(base_path('.env.production.example'));

        $this->assertMatchesRegularExpression('/^APP_ENV=production$/m', $env);
        $this->assertMatchesRegularExpression('/^APP_DEBUG=false$/m', $env);
        $this->assertMatchesRegularExpression('/^APP_KEY=$/m', $env);
        $this->assertMatchesRegularExpression('/^DB_PASSWORD=$/m', $env);
        $this->assertMatchesRegularExpression('/^SESSION_SECURE_COOKIE=true$/m', $env);
        $this->assertMatchesRegularExpression('/^LOG_STACK=daily$/m', $env);
        $this->assertMatchesRegularExpression('/^SUPERADMIN_PASSWORD=$/m', $env);
        $this->assertStringNotContainsString('BroSeven@2026', $env);
        $this->assertStringNotContainsString('base64:', $env);
    }
}
