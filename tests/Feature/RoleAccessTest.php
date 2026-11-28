<?php

namespace Tests\Feature;

use App\Models\ParkingTransaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RoleAccessTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN_URL = '/api/admin/summary';

    private const EMPLOYEE_URL = '/api/employee/summary';

    private function makeTicket(
        User $employee,
        string $number,
        string $plate,
        string $status = ParkingTransaction::STATUS_ACTIVE
    ): ParkingTransaction {
        return ParkingTransaction::create([
            'ticket_number' => $number,
            'qr_token' => hash('sha256', $number),
            'employee_id' => $employee->id,
            'plate_number' => $plate,
            'vehicle_type' => 'motor',
            'entry_at' => now(),
            'ticket_status' => $status,
            'payment_status' => ParkingTransaction::PAYMENT_UNPAID,
            'rate_per_hour' => 5000,
        ]);
    }

    public function test_guests_cannot_access_protected_endpoints(): void
    {
        foreach ([self::ADMIN_URL, self::EMPLOYEE_URL, '/api/notifications'] as $url) {
            $this->getJson($url)->assertUnauthorized();
        }
    }

    public function test_employee_cannot_access_super_admin_endpoints(): void
    {
        $employee = User::factory()->employee()->create();

        $this->actingAs($employee)->getJson(self::ADMIN_URL)
            ->assertForbidden()
            ->assertJsonPath('code', 'forbidden');
    }

    public function test_super_admin_cannot_access_employee_endpoints(): void
    {
        $admin = User::factory()->superAdmin()->create();

        $this->actingAs($admin)->getJson(self::EMPLOYEE_URL)
            ->assertForbidden()
            ->assertJsonPath('code', 'forbidden');
    }

    public function test_each_role_can_access_its_own_endpoint(): void
    {
        $admin = User::factory()->superAdmin()->create();
        $employee = User::factory()->employee()->create();

        $this->actingAs($admin)->getJson(self::ADMIN_URL)->assertOk();
        $this->actingAs($employee)->getJson(self::EMPLOYEE_URL)->assertOk();
    }

    public function test_user_with_unknown_role_is_denied_everywhere(): void
    {
        $stranger = User::factory()->create(['role' => 'hacker']);

        $this->actingAs($stranger)->getJson(self::ADMIN_URL)->assertForbidden();
        $this->actingAs($stranger)->getJson(self::EMPLOYEE_URL)->assertForbidden();
    }

    public function test_forbidden_attempt_is_written_to_the_activity_log(): void
    {
        $employee = User::factory()->employee()->create();

        $this->actingAs($employee)->getJson(self::ADMIN_URL)->assertForbidden();

        $this->assertDatabaseHas('activity_logs', [
            'action' => 'security.forbidden',
            'user_id' => $employee->id,
        ]);
    }

    public function test_inactive_user_with_a_live_session_is_blocked_on_role_routes(): void
    {
        $inactive = User::factory()->employee()->inactive()->create();

        $this->actingAs($inactive)->getJson(self::EMPLOYEE_URL)
            ->assertForbidden()
            ->assertJsonPath('code', 'account_inactive');

        $this->assertGuest();
    }

    public function test_admin_summary_counts_only_pending_employees(): void
    {
        $admin = User::factory()->superAdmin()->create();
        User::factory()->count(2)->pending()->create();
        User::factory()->rejected()->create();
        User::factory()->employee()->create();

        $this->actingAs($admin)->getJson(self::ADMIN_URL)
            ->assertOk()
            ->assertExactJson(['pending_users' => 2]);
    }

    public function test_employee_summary_counts_only_own_active_tickets(): void
    {
        $me = User::factory()->employee()->create();
        $other = User::factory()->employee()->create();

        $this->makeTicket($me, 'TST00001', 'DD 1001 AA');
        $this->makeTicket($me, 'TST00002', 'DD 1002 AA');
        $this->makeTicket($me, 'TST00003', 'DD 1003 AA', ParkingTransaction::STATUS_COMPLETED);
        $this->makeTicket($other, 'TST00004', 'DD 1004 AA');

        $this->actingAs($me)->getJson(self::EMPLOYEE_URL)
            ->assertOk()
            ->assertExactJson(['active_tickets' => 2]);
    }

    public function test_employee_with_special_access_still_only_counts_own_tickets(): void
    {
        $me = User::factory()->employee()->withAllTransactionAccess()->create();
        $other = User::factory()->employee()->create();

        $this->makeTicket($me, 'TST00010', 'DD 2001 AA');
        $this->makeTicket($other, 'TST00011', 'DD 2002 AA');

        $this->actingAs($me)->getJson(self::EMPLOYEE_URL)
            ->assertOk()
            ->assertExactJson(['active_tickets' => 1]);
    }
}
