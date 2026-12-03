<?php

namespace Tests\Feature;

use App\Models\ParkingRate;
use App\Models\ParkingTransaction;
use App\Models\User;
use App\Services\ParkingService;
use App\Services\PaymentService;
use App\Services\TicketService;
use Carbon\Carbon;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SecurityAuditTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-11-29 12:00:00'));
    }

    /* ----------------------------------------------------------------
     | Bantuan: membaca seluruh rute API langsung dari router
     | ---------------------------------------------------------------- */

    /** @return array<int, array{method: string, uri: string, route: LaravelRoute}> */
    private function apiRoutes(): array
    {
        $routes = [];

        foreach (Route::getRoutes()->getRoutes() as $route) {
            $uri = $route->uri();

            if (! str_starts_with($uri, 'api/')) {
                continue;
            }

            $routes[] = [
                'method' => (string) collect($route->methods())->first(fn ($method) => $method !== 'HEAD'),
                'uri' => $uri,
                'route' => $route,
            ];
        }

        return $routes;
    }

    private function url(string $uri): string
    {
        return '/' . preg_replace_callback(
            '/\{([^}]+)\}/',
            fn ($match) => match ($match[1]) {
                'kind' => 'logo',
                'vehicleType' => 'motor',
                default => '1',
            },
            $uri
        );
    }

    /** Kelas hak akses tiap rute. Rute baru wajib ditambahkan di sini. */
    private function kind(string $uri): string
    {
        return match (true) {
            str_starts_with($uri, 'api/public/'),
            in_array($uri, ['api/auth/login', 'api/auth/register', 'api/auth/user'], true) => 'public',
            $uri === 'api/auth/logout',
            str_starts_with($uri, 'api/notifications'),
            str_starts_with($uri, 'api/account') => 'authenticated',
            str_starts_with($uri, 'api/admin/') => 'admin',
            str_starts_with($uri, 'api/employee/') => 'employee',
            default => 'unknown',
        };
    }

    /* ----------------------------------------------------------------
     | Otorisasi di seluruh rute
     | ---------------------------------------------------------------- */

    public function test_every_api_route_is_classified(): void
    {
        $routes = $this->apiRoutes();

        $this->assertGreaterThan(45, count($routes));

        foreach ($routes as $item) {
            $this->assertNotSame(
                'unknown',
                $this->kind($item['uri']),
                "Rute {$item['method']} /{$item['uri']} belum diklasifikasikan. Tentukan hak aksesnya di SecurityAuditTest::kind()."
            );
        }
    }

    public function test_guests_are_refused_on_every_protected_route(): void
    {
        foreach ($this->apiRoutes() as $item) {
            if ($this->kind($item['uri']) === 'public') {
                continue;
            }

            $response = $this->json($item['method'], $this->url($item['uri']), []);

            $this->assertSame(401, $response->getStatusCode(), "Guest seharusnya ditolak (401) di {$item['method']} /{$item['uri']}.");
        }
    }

    public function test_the_wrong_role_is_refused_on_every_role_restricted_route(): void
    {
        $employee = User::factory()->employee()->create();
        $special = User::factory()->employee()->withAllTransactionAccess()->create();
        $admin = User::factory()->superAdmin()->create();

        foreach ($this->apiRoutes() as $item) {
            $kind = $this->kind($item['uri']);
            $url = $this->url($item['uri']);

            if ($kind === 'admin') {
                foreach ([$employee, $special] as $user) {
                    $response = $this->actingAs($user)->json($item['method'], $url, []);

                    $this->assertSame(403, $response->getStatusCode(), "Karyawan seharusnya ditolak (403) di {$item['method']} /{$item['uri']}.");
                }
            }

            if ($kind === 'employee') {
                $response = $this->actingAs($admin)->json($item['method'], $url, []);

                $this->assertSame(403, $response->getStatusCode(), "Super admin seharusnya ditolak (403) di {$item['method']} /{$item['uri']}.");
            }
        }
    }

    public function test_state_changing_routes_are_csrf_protected(): void
    {
        foreach ($this->apiRoutes() as $item) {
            if (in_array($item['method'], ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
                $this->assertContains(
                    'web',
                    $item['route']->gatherMiddleware(),
                    "{$item['method']} /{$item['uri']} tidak berada di grup middleware web (tanpa proteksi CSRF)."
                );
            }
        }

        $web = app(Kernel::class)->getMiddlewareGroups()['web'] ?? [];

        $this->assertTrue(
            collect($web)->contains(fn ($middleware) => is_string($middleware) && preg_match('/csrf|forgery/i', $middleware) === 1),
            'Grup middleware web tidak memuat proteksi CSRF.'
        );
    }

    public function test_other_employees_resources_cannot_be_reached_by_any_endpoint(): void
    {
        ParkingRate::create([
            'vehicle_type' => 'motor',
            'rate_per_hour' => 5000,
            'minimum_fee' => 5000,
            'grace_period_minutes' => 0,
            'rounding_minutes' => 60,
            'effective_from' => now()->subDay(),
            'is_active' => true,
        ]);

        $owner = User::factory()->employee()->create();
        $intruder = User::factory()->employee()->create();
        $special = User::factory()->employee()->withAllTransactionAccess()->create();

        $parking = app(ParkingService::class);
        $open = $parking->checkIn($owner, 'DD 1111 AA', 'motor');
        $closed = $parking->checkIn($owner, 'DD 2222 BB', 'motor');
        $payment = app(PaymentService::class)->pay($owner, $closed->id, 'cash', 5000, 5000);
        $qr = app(TicketService::class)->qrPayload($open->qr_token);

        $attempts = [
            ['GET', "/api/employee/tickets/{$open->id}", []],
            ['GET', "/api/employee/tickets/{$open->id}/fee", []],
            ['GET', "/api/employee/checkout/tickets/{$open->id}", []],
            ['POST', '/api/employee/checkout/scan', ['code' => $qr]],
            ['POST', '/api/employee/payments', ['ticket_id' => $open->id, 'method' => 'cash', 'expected_amount' => 5000, 'amount_received' => 5000]],
            ['GET', "/api/employee/payments/{$payment->id}", []],
            ['POST', '/api/employee/prints', ['type' => 'ticket', 'id' => $open->id, 'paper' => '58']],
            ['POST', '/api/employee/prints', ['type' => 'receipt', 'id' => $payment->id, 'paper' => '58']],
        ];

        foreach ([$intruder, $special] as $user) {
            foreach ($attempts as [$method, $url, $body]) {
                $response = $this->actingAs($user)->json($method, $url, $body);

                $this->assertSame(404, $response->getStatusCode(), "{$method} {$url} seharusnya 404 untuk karyawan lain.");
            }
        }

        // Tidak ada yang berubah akibat percobaan tadi.
        $this->assertSame('active', $open->fresh()->ticket_status);
        $this->assertSame(1, \App\Models\ParkingPayment::query()->count());

        // Hak akses khusus hanya membuka MELIHAT riwayat, bukan data operasional.
        $this->actingAs($special)->getJson("/api/employee/transactions/{$open->id}")->assertOk();
        $this->actingAs($intruder)->getJson("/api/employee/transactions/{$open->id}")->assertNotFound();
        $this->actingAs($owner)->getJson("/api/employee/transactions/{$open->id}")->assertOk();
    }

    /* ----------------------------------------------------------------
     | Injeksi dan XSS
     | ---------------------------------------------------------------- */

    public function test_search_parameters_resist_sql_injection_and_like_wildcards(): void
    {
        ParkingRate::create([
            'vehicle_type' => 'motor',
            'rate_per_hour' => 5000,
            'minimum_fee' => 5000,
            'grace_period_minutes' => 0,
            'rounding_minutes' => 60,
            'effective_from' => now()->subDay(),
            'is_active' => true,
        ]);

        $owner = User::factory()->employee()->create();
        $admin = User::factory()->superAdmin()->create();

        app(ParkingService::class)->checkIn($owner, 'DD 1111 AA', 'motor');
        app(ParkingService::class)->checkIn($owner, 'DD 2222 BB', 'motor');

        $payloads = ["' OR '1'='1", '%', '_', '\\', '"; DROP TABLE users; --', "%' OR 1=1 --", "\\' OR 1=1"];

        $endpoints = [
            [$owner, '/api/employee/transactions?search='],
            [$owner, '/api/employee/tickets?search='],
            [$admin, '/api/admin/transactions?search='],
            [$admin, '/api/admin/activities?search='],
        ];

        foreach ($endpoints as [$actor, $base]) {
            foreach ($payloads as $payload) {
                $response = $this->actingAs($actor)->getJson($base . urlencode($payload));

                $this->assertSame(200, $response->getStatusCode(), "{$base}{$payload} gagal diproses.");
                $this->assertSame(0, $response->json('meta.total'), "{$base}{$payload} seharusnya tidak cocok dengan data apa pun.");
            }
        }

        foreach (["' OR '1'='1", '%', "%' OR 1=1 --"] as $payload) {
            $this->actingAs($admin)->getJson('/api/admin/users?search=' . urlencode($payload))
                ->assertOk()
                ->assertJsonPath('meta.total', 0);
        }

        $this->assertTrue(Schema::hasTable('users'));
        $this->assertSame(2, ParkingTransaction::query()->count());
    }

    public function test_user_supplied_text_is_returned_as_json_data_never_as_markup(): void
    {
        ParkingRate::create([
            'vehicle_type' => 'motor',
            'rate_per_hour' => 5000,
            'minimum_fee' => 5000,
            'grace_period_minutes' => 0,
            'rounding_minutes' => 60,
            'effective_from' => now()->subDay(),
            'is_active' => true,
        ]);

        $owner = User::factory()->employee()->create();
        $note = '<script>alert(1)</script>';

        $response = $this->actingAs($owner)->postJson('/api/employee/entries', [
            'plate_number' => 'DD 1111 AA',
            'vehicle_type' => 'motor',
            'vehicle_note' => $note,
        ])->assertCreated()->assertJsonPath('ticket.vehicle_note', $note);

        $this->assertStringContainsString('application/json', (string) $response->headers->get('Content-Type'));
        $response->assertHeader('X-Content-Type-Options', 'nosniff');

        // Halaman HTML tidak memantulkan isi URL.
        $this->withoutVite();

        $this->get('/%3Cimg%20src%3Dx%20onerror%3Dalert(1)%3E')->assertOk()->assertDontSee('onerror', false);
    }

    /* ----------------------------------------------------------------
     | Header, sesi, dan password
     | ---------------------------------------------------------------- */

    public function test_security_headers_are_sent(): void
    {
        $this->withoutVite();

        foreach ([$this->get('/'), $this->getJson('/api/public/home')] as $response) {
            $response->assertHeader('X-Content-Type-Options', 'nosniff');
            $response->assertHeader('X-Frame-Options', 'SAMEORIGIN');
            $response->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');

            $policy = (string) $response->headers->get('Permissions-Policy');

            // Kamera harus tetap diizinkan untuk pemindai QR.
            $this->assertStringContainsString('camera=(self)', $policy);
            $this->assertStringContainsString('microphone=()', $policy);
            $this->assertStringContainsString('geolocation=()', $policy);
            $response->assertHeaderMissing('Strict-Transport-Security');
        }

        // Halaman galat dari rute juga membawa header.
        $employee = User::factory()->employee()->create();

        $this->actingAs($employee)->getJson('/api/admin/dashboard')
            ->assertForbidden()
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        $this->get('https://localhost/')->assertHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
    }

    public function test_passwords_are_hashed_and_session_cookies_are_hardened(): void
    {
        $this->postJson('/api/auth/register', [
            'name' => 'Andi Pratama',
            'email' => 'andi@example.test',
            'phone' => '081355500001',
            'password' => 'Rahasia123',
            'password_confirmation' => 'Rahasia123',
        ])->assertCreated();

        $hash = (string) User::query()->where('email', 'andi@example.test')->value('password');

        $this->assertNotSame('Rahasia123', $hash);
        $this->assertContains(Hash::info($hash)['algoName'], ['bcrypt', 'argon', 'argon2id']);
        $this->assertTrue(Hash::check('Rahasia123', $hash));

        $this->assertTrue((bool) config('session.http_only'));
        $this->assertContains(strtolower((string) config('session.same_site')), ['lax', 'strict']);
    }
}
