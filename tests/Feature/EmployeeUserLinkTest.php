<?php

namespace Tests\Feature;

use App\Http\Controllers\MyPayPageController;
use App\Models\Employee;
use App\Models\PayrollRecord;
use App\Models\StaffSchedule;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class EmployeeUserLinkTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $sam;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('x', 32))]);
        Role::findOrCreate('admin', 'web');
        Role::findOrCreate('cashier', 'web');
        $this->admin = User::factory()->create();
        $this->admin->assignRole('admin');
        $this->sam = User::factory()->create(['name' => 'Sam Staff']);
        $this->sam->assignRole('staff');
    }

    /** The My Pay page props, read without rendering (page rendering is not testable in this environment). */
    private function myPay(User $user): array
    {
        $this->actingAs($user);
        $response = app(MyPayPageController::class)->index();

        return (fn () => $this->props)->call($response);
    }

    public function test_admins_link_one_login_to_several_employee_records(): void
    {
        $this->actingAs($this->admin);
        $grill = $this->postJson('/api/v1/hris/employees', [
            'user_id' => $this->sam->id, 'name' => 'Sam Staff', 'position' => 'Grill cook', 'salary_type' => 'daily', 'base_rate' => 650,
        ])->assertCreated()->assertJsonPath('data.user_id', $this->sam->id)->assertJsonPath('data.user_name', 'Sam Staff')->json('data.id');
        $this->postJson('/api/v1/hris/employees', [
            'user_id' => $this->sam->id, 'name' => 'Sam Staff', 'position' => 'Weekend cashier', 'salary_type' => 'hourly', 'base_rate' => 80,
        ])->assertCreated();

        $this->assertSame(2, $this->sam->employees()->count());

        // Unlinking keeps the record
        $this->putJson("/api/v1/hris/employees/{$grill}", ['user_id' => null])->assertOk()->assertJsonPath('data.user_id', null);
        $this->assertSame(1, $this->sam->employees()->count());
        $this->putJson("/api/v1/hris/employees/{$grill}", ['user_id' => 999999])->assertJsonValidationErrors('user_id');

        // Deleting the login leaves the employee and its payroll history unlinked, not deleted
        $this->sam->delete();
        $this->assertSame(2, Employee::count());
        $this->assertSame(0, Employee::whereNotNull('user_id')->count());
    }

    public function test_hris_salaries_and_payroll_are_admin_only(): void
    {
        $cashier = User::factory()->create();
        $cashier->assignRole('cashier');

        foreach ([$cashier, $this->sam] as $user) {
            $this->actingAs($user);
            $this->getJson('/api/v1/hris/employees')->assertForbidden();
            $this->getJson('/api/v1/hris/payroll')->assertForbidden();
            $this->postJson('/api/v1/hris/employees', ['name' => 'Ghost'])->assertForbidden();
        }
        $this->assertSame(0, Employee::count());
    }

    public function test_my_pay_shows_only_my_records_payslips_and_schedule(): void
    {
        $this->travelTo(now()->setDate(2027, 3, 15)); // keep the paid slip inside this year
        $cook = Employee::create(['user_id' => $this->sam->id, 'name' => 'Sam Staff', 'position' => 'Grill cook', 'salary_type' => 'daily', 'base_rate' => 650]);
        $cashier = Employee::create(['user_id' => $this->sam->id, 'name' => 'Sam Staff', 'position' => 'Weekend cashier', 'salary_type' => 'hourly', 'base_rate' => 80]);
        $other = Employee::create(['name' => 'Someone Else', 'base_rate' => 20000]);

        PayrollRecord::create(['employee_id' => $cook->id, 'period_start' => now()->subDays(20), 'period_end' => now()->subDays(6),
            'days_worked' => 12, 'gross_pay' => 7800, 'deductions' => 300, 'net_pay' => 7500, 'status' => 'paid', 'paid_at' => now()->subDays(5)]);
        PayrollRecord::create(['employee_id' => $cashier->id, 'period_start' => now()->subDays(5), 'period_end' => now(),
            'days_worked' => 2, 'gross_pay' => 1280, 'deductions' => 0, 'net_pay' => 1280, 'status' => 'pending']);
        PayrollRecord::create(['employee_id' => $other->id, 'period_start' => now()->subDays(5), 'period_end' => now(),
            'days_worked' => 5, 'gross_pay' => 9999, 'deductions' => 0, 'net_pay' => 9999, 'status' => 'paid', 'paid_at' => now()]);

        StaffSchedule::create(['user_id' => $this->sam->id, 'type' => 'shift', 'start_date' => now()->addDay()->toDateString(),
            'end_date' => now()->addDay()->toDateString(), 'start_time' => '10:00', 'end_time' => '18:00']);
        StaffSchedule::create(['user_id' => $this->admin->id, 'type' => 'leave', 'start_date' => now()->toDateString(), 'end_date' => now()->toDateString()]);

        $props = $this->myPay($this->sam);

        $this->assertEqualsCanonicalizing(['Grill cook', 'Weekend cashier'], collect($props['employees'])->pluck('position')->all());
        $this->assertCount(2, $props['payroll']);
        $this->assertNotContains(9999.0, collect($props['payroll'])->pluck('net_pay')->all());
        $this->assertEquals(7500, $props['totals']['year_net_paid']);
        $this->assertEquals(1280, $props['totals']['pending_net']);
        $this->assertCount(1, $props['schedule']);
        $this->assertSame('shift', $props['schedule'][0]['type']);
        $this->assertSame('10:00', $props['schedule'][0]['start_time']);
    }

    public function test_an_unlinked_login_sees_an_empty_page_not_someone_elses(): void
    {
        Employee::create(['name' => 'Someone Else', 'base_rate' => 20000]);
        $props = $this->myPay($this->admin);

        $this->assertCount(0, $props['employees']);
        $this->assertCount(0, $props['payroll']);
    }
}
