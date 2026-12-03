<?php

namespace Tests\Feature;

use App\Mail\PasswordResetCodeMail;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\PurchaseFlows;
use Tests\Feature\Audit\AuditTestCase;

/**
 * Part 29 Item 3:
 * - Only 4 login roles remain; existing drivers stay 'active' in DB for assignment/history, but can never log in,
 *   reset password, or hold a session.
 * - Drivers tab in User Management is a non-login roster (no password/login fields, email optional).
 * - Lift progression, receipt upload/delete, and Deliveries tab live in Dispatch (and Admin).
 * - /driver/* URLs redirect to /login.
 * - Driver names remain in Fuel Lifting dropdown, lifts, sales, Stock Out, Ledger, and CSV exports.
 */
class Part29Item3Test extends AuditTestCase
{
    use PurchaseFlows;

    public function test_driver_cannot_log_in_reset_password_or_keep_a_session_and_stays_active_in_db(): void
    {
        Mail::fake();
        $driver = User::factory()->create([
            'name' => 'No Login Driver',
            'email' => 'nologin-driver@example.test',
            'role' => 'driver',
            'status' => 'active',
            'approval_status' => 'approved',
            'password' => 'Password123!',
        ]);
        DB::table('driver_profiles')->insert([
            'user_id' => $driver->id,
            'driver_code' => 'DRV-NOLOGIN',
            'status' => 'available',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // 1. Login blocked for driver role without deactivating the DB record.
        $this->from(route('login'))
            ->post(route('login.store'), ['username' => $driver->email, 'password' => 'Password123!'])
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors('username');
        $this->assertGuest();

        // 2. Forgot password sends no code for drivers, and reset-password rejects even with an existing token.
        $this->post(route('password.email'), ['email' => $driver->email])
            ->assertRedirect(route('password.reset'));
        Mail::assertNothingSent();
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $driver->email]);

        DB::table('password_reset_tokens')->insert([
            'email' => $driver->email,
            'token' => Hash::make('654321'),
            'created_at' => now(),
        ]);
        $this->from(route('password.reset'))
            ->post(route('password.update'), [
                'email' => $driver->email,
                'code' => '654321',
                'password' => 'NewPassword123!',
                'password_confirmation' => 'NewPassword123!',
            ])
            ->assertSessionHasErrors('code');

        // 3. An active session belonging to a driver is invalidated on protected routes, /dashboard, and /driver/*.
        $this->actingAs($driver)->get(route('dispatch.fuel-lifting'))->assertForbidden();
        $this->assertGuest();

        $this->actingAs($driver)->get('/dashboard')->assertRedirect(route('login'));
        $this->assertGuest();

        $this->actingAs($driver)->get('/driver')->assertRedirect('/login');
        $this->actingAs($driver)->get('/driver/fuel-lifting')->assertRedirect(route('login'));
        $this->actingAs($driver)->get('/driver/fuel-lifting/deliveries')->assertRedirect(route('login'));

        // Driver account remains active/available in the database for lift assignment & historical display.
        $this->assertSame('active', $driver->fresh()->status);
        $this->assertSame('available', DB::table('driver_profiles')->where('user_id', $driver->id)->value('status'));
    }

    public function test_user_management_staff_excludes_driver_and_drivers_tab_is_non_login_roster(): void
    {
        $a = $this->actors();
        $html = $this->actingAs($a['admin'])->get(route('admin.user-management'))->assertOk()->getContent();
        $staffModal = substr($html, strpos($html, 'id="staff-add"'), 8000);
        $this->assertStringNotContainsString('value="driver"', $staffModal);

        $driversPanel = $this->tabPanel($html, 'drivers');
        $this->assertStringContainsString('<th>Driver ID</th><th>Name</th><th>Contact Number</th><th>License No.</th><th>Status</th><th>Actions</th>', $driversPanel);
        $this->assertStringNotContainsString('Approval Status', $driversPanel);

        $driverAddStart = strpos($html, 'id="driver-add"');
        $staffEditStart = strpos($html, 'id="staff-edit-', $driverAddStart);
        $driverAddModal = substr($html, $driverAddStart, $staffEditStart - $driverAddStart);
        $this->assertStringNotContainsString('type="password"', $driverAddModal);
        $this->assertStringNotContainsString('type="email"', $driverAddModal);

        // Create non-login driver without email or password.
        $this->actingAs($a['admin'])
            ->from(route('admin.user-management', ['tab' => 'drivers']))
            ->post(route('admin.user-management.drivers.store'), [
                'name' => 'Pedro Roster',
                'phone' => '09171112233',
                'license_number' => 'DL-998877',
                'status' => 'active',
            ])
            ->assertRedirect(route('admin.user-management', ['tab' => 'drivers']))
            ->assertSessionHasNoErrors();

        $created = User::where('name', 'Pedro Roster')->firstOrFail();
        $this->assertSame('driver', $created->role);
        $this->assertSame('active', $created->status);
        $this->assertDatabaseHas('driver_profiles', [
            'user_id' => $created->id,
            'license_number' => 'DL-998877',
            'status' => 'available',
        ]);

        // Export CSV has non-login roster columns.
        $csv = $this->actingAs($a['admin'])->get(route('admin.user-management.export', ['tab' => 'drivers']))->assertOk()->getContent();
        $this->assertStringContainsString('"Driver ID",Name,"Contact Number","License No.",Status', $csv);
        $this->assertStringContainsString('"Pedro Roster"', $csv);
    }

    public function test_dispatch_performs_all_moved_actions_and_driver_names_appear_everywhere(): void
    {
        Storage::fake('local');
        $a = $this->actors();
        $diesel = $this->purchaseLine($a, 'DSL', 25000);
        $premium = $this->purchaseLine($a, 'PREM', 15000);

        // Fuel Lifting driver dropdown still lists active drivers.
        $dispatchPage = $this->actingAs($a['dispatch'])->get(route('dispatch.fuel-lifting'))->assertOk()->getContent();
        $this->assertStringContainsString($a['driver']->name, $dispatchPage);

        // Depot to Client order -> Scheduled -> In Transit -> Lifted -> Receipt upload/delete -> Completed.
        $this->recordOrder($a, ['purchase_item_id' => $diesel, 'quantity_liters' => 5000, 'unit_price' => 65], [
            'delivery_type' => 'depot_to_client',
            'delivery_driver_user_id' => $a['driver']->id,
        ])->assertSessionHasNoErrors();
        $depotSaleId = $this->lastSaleId();

        $this->scheduleLift($a, [['purchase_item_id' => $diesel, 'quantity_liters' => 5000, 'atl_number' => 'ATL-29']], [$depotSaleId])->assertSessionHasNoErrors();
        $haulId = $this->lastHaulId();

        foreach (['in_transit', 'lifted', 'completed'] as $status) {
            $this->actingAs($a['dispatch'])
                ->patch(route('dispatch.fuel-lifting.hauls.status', $haulId), ['idempotency_key' => (string) Str::uuid(), 'status' => $status])
                ->assertSessionHasNoErrors();
        }
        $haul = DB::table('hauls')->where('id', $haulId)->first();
        $this->assertSame('completed', $haul->status);
        $this->assertNotNull($haul->hauled_at);
        $this->assertSame('delivered', DB::table('sales')->where('id', $depotSaleId)->value('delivery_status'));

        // Dispatch uploads and deletes withdrawal receipt in Fuel Lifting.
        $this->actingAs($a['dispatch'])
            ->post(route('dispatch.fuel-lifting.hauls.withdrawal-receipt.store', $haulId), [
                'withdrawal_receipt' => UploadedFile::fake()->image('p29-receipt.png'),
                'withdrawal_notes' => 'Dispatch uploaded receipt',
            ])
            ->assertRedirect(route('dispatch.fuel-lifting.hauled'))
            ->assertSessionHasNoErrors();
        $this->actingAs($a['dispatch'])->get(route('withdrawal-receipts.show', $haulId))->assertOk();
        $this->actingAs($a['dispatch'])->delete(route('dispatch.fuel-lifting.hauls.withdrawal-receipt.destroy', $haulId))
            ->assertRedirect(route('dispatch.fuel-lifting.hauled'))
            ->assertSessionHasNoErrors();
        $this->assertNull(DB::table('hauls')->where('id', $haulId)->value('withdrawal_receipt_path'));

        // Standard order on Dispatch Deliveries tab -> Out for Delivery -> Delivered.
        $this->recordOrder($a, ['purchase_item_id' => $premium, 'quantity_liters' => 2000, 'unit_price' => 70], [
            'delivery_truck_id' => $a['truck'],
            'delivery_driver_user_id' => $a['driver']->id,
        ])->assertSessionHasNoErrors();
        $stdSaleId = $this->lastSaleId();

        $deliveriesHtml = $this->actingAs($a['dispatch'])->get(route('dispatch.fuel-lifting.deliveries'))->assertOk()->getContent();
        $this->assertStringContainsString($a['driver']->name, $deliveriesHtml);
        $this->assertStringContainsString('Update Delivery', $deliveriesHtml);

        $this->actingAs($a['dispatch'])
            ->patch(route('dispatch.fuel-lifting.deliveries.status', $stdSaleId), ['delivery_status' => 'delivered'])
            ->assertRedirect(route('dispatch.fuel-lifting.deliveries'))
            ->assertSessionHasNoErrors();
        $this->assertSame('delivered', DB::table('sales')->where('id', $stdSaleId)->value('delivery_status'));

        // Driver names continue showing across Lifts, Sales, Stock Out, and Ledger.
        $this->actingAs($a['dispatch'])->get(route('dispatch.fuel-lifting.hauled'))->assertOk()->assertSee($a['driver']->name);
        $this->actingAs($a['sales'])->get(route('sales-officer.sales'))->assertOk()->assertSee($a['driver']->name);
        $this->actingAs($a['inventory'])->get(route('inventory-officer.inventory.stock-out'))->assertOk()->assertSee($a['driver']->name);
        $this->actingAs($a['inventory'])->get(route('inventory-officer.ledger.transactions'))->assertOk()->assertSee($a['driver']->name);
    }
}
