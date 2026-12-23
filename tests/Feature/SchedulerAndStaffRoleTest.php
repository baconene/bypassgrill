<?php

namespace Tests\Feature;

use App\Http\Middleware\ReadOnlyStaff;
use App\Models\Category;
use App\Models\Order;
use App\Models\Product;
use App\Models\StaffSchedule;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class SchedulerAndStaffRoleTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('x', 32))]);
        foreach (['create orders', 'update orders', 'view orders', 'view reports'] as $p) {
            Permission::findOrCreate($p, 'web');
        }
        Role::findOrCreate('admin', 'web')->syncPermissions(Permission::all());
        Role::findOrCreate('cashier', 'web')->syncPermissions(['create orders', 'update orders', 'view orders']);
        $this->admin = User::factory()->create(['name' => 'Ada Admin']);
        $this->admin->assignRole('admin');
        $this->staff = User::factory()->create(['name' => 'Sam Staff']);
        $this->staff->assignRole('staff');
    }

    private function order(): Order
    {
        $category = Category::create(['name' => 'Grill', 'slug' => 'grill']);
        $product = Product::create(['name' => 'Ribs', 'category_id' => $category->id, 'price' => 100, 'is_active' => true]);

        $id = $this->actingAs($this->admin)->postJson('/api/v1/orders', [
            'order_type' => 'takeout', 'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ])->assertCreated()->json('id');

        return Order::findOrFail($id);
    }

    public function test_the_staff_role_is_created_by_migration_with_view_permissions_only(): void
    {
        $role = Role::findByName('staff', 'web');
        $this->assertEqualsCanonicalizing(['view orders', 'view reports'], $role->permissions->pluck('name')->all());
        $this->assertTrue(ReadOnlyStaff::isReadOnly($this->staff));
        $this->assertFalse(ReadOnlyStaff::isReadOnly($this->admin));
    }

    public function test_staff_can_look_at_orders_and_reports_but_change_nothing(): void
    {
        $order = $this->order();
        $this->actingAs($this->staff);

        $this->getJson('/api/v1/orders/queue')->assertOk();
        $this->getJson('/api/v1/reports/daily-sales')->assertOk();

        $this->patchJson("/api/v1/orders/{$order->id}/status", ['status' => 'preparing'])
            ->assertForbidden()->assertJsonPath('message', ReadOnlyStaff::MESSAGE);
        $this->postJson("/api/v1/orders/{$order->id}/cancel")->assertForbidden();
        $this->postJson('/api/v1/orders', ['order_type' => 'takeout', 'items' => []])->assertForbidden();
        $this->postJson('/api/v1/categories', ['name' => 'New'])->assertForbidden();
        $this->assertSame('pending', $order->fresh()->status);

        // The Reports page reads the ledger for its financial tab, but the Financial, Bills,
        // Inventory and POS pages stay closed to staff
        $this->getJson('/api/v1/financial-transactions')->assertOk();
        $this->postJson('/api/v1/financial-transactions', ['type' => 'expense', 'amount' => 1, 'description' => 'x'])->assertForbidden();
        $this->get('/financial')->assertForbidden();
        $this->get('/bills')->assertForbidden();
        $this->get('/inventory')->assertForbidden();
        $this->get('/pos')->assertForbidden();

        // The kitchen monitor and scheduler pages let staff in
        $this->assertContains('role_or_permission:update orders|staff', Route::getRoutes()->getByName('kitchen.index')->middleware());
        $this->assertNotContains('role:admin', Route::getRoutes()->getByName('schedule.index')->middleware());
    }

    public function test_staff_who_also_hold_another_role_keep_that_roles_rights(): void
    {
        $order = $this->order();
        $this->staff->assignRole('cashier');

        $this->assertFalse(ReadOnlyStaff::isReadOnly($this->staff->fresh()));
        $this->actingAs($this->staff->fresh())->patchJson("/api/v1/orders/{$order->id}/status", ['status' => 'preparing'])->assertOk();
    }

    public function test_staff_plot_their_own_leave_out_and_shifts(): void
    {
        $this->actingAs($this->staff);

        $leave = $this->postJson('/api/v1/schedule/entries', [
            'type' => 'leave', 'start_date' => '2027-01-04', 'end_date' => '2027-01-06', 'note' => 'Family trip',
            'user_id' => $this->admin->id, // ignored: staff only plot for themselves
        ])->assertCreated()->assertJsonPath('user_id', $this->staff->id)->assertJsonPath('user_name', 'Sam Staff')->json();

        $this->postJson('/api/v1/schedule/entries', [
            'type' => 'out', 'start_date' => '2027-01-08', 'end_date' => '2027-01-08', 'start_time' => '13:00', 'end_time' => '15:30',
        ])->assertCreated()->assertJsonPath('start_time', '13:00');

        // A working shift needs hours, and hours must run forwards
        $this->postJson('/api/v1/schedule/entries', ['type' => 'shift', 'start_date' => '2027-01-09', 'end_date' => '2027-01-09'])
            ->assertJsonValidationErrors('start_time');
        $this->postJson('/api/v1/schedule/entries', [
            'type' => 'shift', 'start_date' => '2027-01-09', 'end_date' => '2027-01-09', 'start_time' => '17:00', 'end_time' => '10:00',
        ])->assertJsonValidationErrors('end_time');
        $this->postJson('/api/v1/schedule/entries', ['type' => 'leave', 'start_date' => '2027-01-09', 'end_date' => '2027-01-02'])
            ->assertJsonValidationErrors('end_date');

        $this->putJson("/api/v1/schedule/entries/{$leave['id']}", [
            'type' => 'leave', 'start_date' => '2027-01-04', 'end_date' => '2027-01-05',
        ])->assertOk()->assertJsonPath('end_date', '2027-01-05');

        $month = $this->getJson('/api/v1/schedule?month=2027-01')->assertOk();
        $month->assertJsonCount(2, 'entries')->assertJsonPath('can_manage_days', false)->assertJsonPath('from', '2026-12-27');

        $this->deleteJson("/api/v1/schedule/entries/{$leave['id']}")->assertNoContent();
        $this->assertSame(1, StaffSchedule::count());
    }

    public function test_only_admins_set_operating_days_and_edit_other_peoples_entries(): void
    {
        $mine = $this->actingAs($this->staff)->postJson('/api/v1/schedule/entries', [
            'type' => 'leave', 'start_date' => '2027-01-04', 'end_date' => '2027-01-04',
        ])->json('id');
        $this->putJson('/api/v1/schedule/days/2027-01-01', ['is_open' => false])->assertForbidden();

        $theirs = $this->actingAs($this->admin)->postJson('/api/v1/schedule/entries', [
            'type' => 'shift', 'start_date' => '2027-01-05', 'end_date' => '2027-01-05', 'start_time' => '10:00', 'end_time' => '18:00',
        ])->assertCreated()->json('id');
        $this->actingAs($this->staff)->deleteJson("/api/v1/schedule/entries/{$theirs}")->assertForbidden();
        $this->putJson("/api/v1/schedule/entries/{$theirs}", ['type' => 'leave', 'start_date' => '2027-01-05', 'end_date' => '2027-01-05'])->assertForbidden();

        // Admin: closed on New Year's Day, open on the 2nd, then cleared; and can plot for and edit anyone
        $this->actingAs($this->admin);
        $this->putJson('/api/v1/schedule/days/2027-01-01', ['is_open' => false, 'note' => "New Year's Day"])
            ->assertOk()->assertJson(['is_open' => false, 'note' => "New Year's Day"]);
        $this->putJson('/api/v1/schedule/days/2027-01-02', ['is_open' => true])->assertOk();
        $this->putJson('/api/v1/schedule/days/2027-13-40', ['is_open' => true])->assertNotFound();

        $days = $this->getJson('/api/v1/schedule?month=2027-01')->assertJsonPath('can_manage_days', true)->json('days');
        $this->assertFalse($days['2027-01-01']['is_open']);
        $this->assertTrue($days['2027-01-02']['is_open']);
        $this->deleteJson('/api/v1/schedule/days/2027-01-02')->assertNoContent();
        $this->assertArrayNotHasKey('2027-01-02', $this->getJson('/api/v1/schedule?month=2027-01')->json('days'));

        $this->postJson('/api/v1/schedule/entries', [
            'user_id' => $this->staff->id, 'type' => 'out', 'start_date' => '2027-01-07', 'end_date' => '2027-01-07',
        ])->assertCreated()->assertJsonPath('user_id', $this->staff->id);
        $this->deleteJson("/api/v1/schedule/entries/{$mine}")->assertNoContent();
    }

    public function test_admins_get_a_seven_day_team_summary_and_staff_do_not(): void
    {
        $this->travelTo('2027-03-15 09:00:00');
        $cook = User::factory()->create(['name' => 'Cora Cook']);
        $cook->assignRole(Role::findOrCreate('kitchen', 'web'));
        $outsider = User::factory()->create(['name' => 'No Role']);

        $this->actingAs($this->staff)->postJson('/api/v1/schedule/entries', [
            'type' => 'shift', 'start_date' => '2027-03-15', 'end_date' => '2027-03-15', 'start_time' => '10:00', 'end_time' => '18:00',
        ])->assertCreated();
        // Outside the seven days: left out of the summary
        $this->postJson('/api/v1/schedule/entries', [
            'type' => 'leave', 'start_date' => '2027-03-25', 'end_date' => '2027-03-26',
        ])->assertCreated();
        $this->assertNull($this->getJson('/api/v1/schedule')->json('summary'));

        $this->actingAs($this->admin)->putJson('/api/v1/schedule/days/2027-03-16', ['is_open' => false, 'note' => 'Repairs'])->assertOk();
        // The calendar can show another month; the summary still covers today onwards
        $summary = $this->getJson('/api/v1/schedule?month=2027-06')->assertOk()->json('summary');

        $this->assertSame(['2027-03-15', '2027-03-21'], [$summary['from'], $summary['to']]);
        $this->assertFalse($summary['days']['2027-03-16']['is_open']);
        $this->assertCount(1, $summary['entries']);
        $this->assertSame('shift', $summary['entries'][0]['type']);
        $this->assertSame(['Cora Cook', 'Sam Staff'], array_column($summary['roster'], 'name'));
        $this->assertNotContains($outsider->id, array_column($summary['roster'], 'id'));
    }

    public function test_all_staff_schedule_types_require_explicit_admin_approval(): void
    {
        $date = now()->toDateString();
        $this->actingAs($this->staff);
        $ids = [];
        foreach (['shift', 'leave', 'out'] as $type) {
            $response = $this->postJson('/api/v1/schedule/entries', [
                'type' => $type, 'start_date' => $date, 'end_date' => $date,
                'start_time' => '10:00', 'end_time' => '18:00',
                'approval_status' => 'approved', 'reviewed_by' => $this->admin->id,
            ])->assertCreated()->assertJsonPath('approval_status', 'pending')->assertJsonPath('reviewed_by', null);
            $ids[$type] = $response->json('id');
            $this->patchJson("/api/v1/schedule/entries/{$ids[$type]}/decision", [
                'approval_status' => 'approved', 'approval_version' => 1,
            ])->assertForbidden();
        }
        // The cashier role must not grant scheduler approval either.
        $this->staff->assignRole('cashier');
        $this->actingAs($this->staff->fresh())->patchJson("/api/v1/schedule/entries/{$ids['shift']}/decision", [
            'approval_status' => 'approved', 'approval_version' => 1,
        ])->assertForbidden();
        $this->getJson('/api/v1/schedule')->assertJsonCount(0, 'pending_approvals');
        $this->withoutVite()->get('/my-pay')->assertInertia(fn ($page) => $page
            ->component('MyPay')->where('schedule.0.approval_status', 'pending'));
        $this->actingAs($this->admin)->getJson('/api/v1/schedule')->assertJsonCount(3, 'pending_approvals');
        $this->withoutVite()->get('/dashboard')->assertInertia(fn ($page) => $page
            ->component('Dashboard')->where('scheduleToday.entries', []));

        $this->patchJson("/api/v1/schedule/entries/{$ids['shift']}/decision", [
            'approval_status' => 'approved', 'approval_version' => 1,
        ])->assertOk()->assertJsonPath('approval_status', 'approved')->assertJsonPath('reviewed_by', $this->admin->id);
        $this->patchJson("/api/v1/schedule/entries/{$ids['leave']}/decision", [
            'approval_status' => 'rejected', 'approval_version' => 1,
        ])->assertOk()->assertJsonPath('approval_status', 'rejected');
        $this->getJson('/api/v1/schedule')->assertJsonCount(1, 'pending_approvals');
        $this->withoutVite()->get('/dashboard')->assertInertia(fn ($page) => $page
            ->component('Dashboard')->has('scheduleToday.entries', 1)->where('scheduleToday.entries.0.type', 'shift'));

        $this->actingAs($this->staff)->deleteJson("/api/v1/schedule/entries/{$ids['shift']}")->assertForbidden();
        $this->putJson("/api/v1/schedule/entries/{$ids['shift']}", [
            'type' => 'shift', 'start_date' => $date, 'end_date' => $date,
            'start_time' => '12:00', 'end_time' => '18:00', 'approval_status' => 'approved',
        ])->assertOk()->assertJsonPath('approval_status', 'pending')->assertJsonPath('approval_version', 2)->assertJsonPath('reviewed_by', null);
        $this->actingAs($this->admin)->patchJson("/api/v1/schedule/entries/{$ids['shift']}/decision", [
            'approval_status' => 'approved', 'approval_version' => 1,
        ])->assertConflict();
        $this->patchJson("/api/v1/schedule/entries/{$ids['shift']}/decision", [
            'approval_status' => 'approved', 'approval_version' => 2,
        ])->assertOk()->assertJsonPath('approval_status', 'approved');
        $this->patchJson("/api/v1/schedule/entries/{$ids['shift']}/decision", [
            'approval_status' => 'rejected', 'approval_version' => 2,
        ])->assertConflict();
    }

    public function test_pending_queue_includes_requests_outside_the_viewed_month_and_admin_entries_require_review(): void
    {
        $this->actingAs($this->admin)->postJson('/api/v1/schedule/entries', [
            'user_id' => $this->staff->id, 'type' => 'leave',
            'start_date' => '2027-09-02', 'end_date' => '2027-09-03',
        ])->assertCreated()->assertJsonPath('approval_status', 'pending');
        $this->getJson('/api/v1/schedule?month=2027-01')->assertJsonCount(0, 'entries')->assertJsonCount(1, 'pending_approvals');
    }

    public function test_guests_cannot_see_the_schedule(): void
    {
        $this->getJson('/api/v1/schedule')->assertUnauthorized();
    }
}
