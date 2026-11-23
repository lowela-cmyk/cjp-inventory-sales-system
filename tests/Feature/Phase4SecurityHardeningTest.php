<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class Phase4SecurityHardeningTest extends TestCase
{
    use RefreshDatabase;

    public function test_application_timezone_is_asia_manila(): void
    {
        $this->assertSame('Asia/Manila', config('app.timezone'));
    }

    public function test_security_headers_are_present_on_web_responses(): void
    {
        $response = $this->get('/login');

        $response->assertHeader('X-Frame-Options', 'SAMEORIGIN');
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->assertHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');
        $this->assertStringContainsString("default-src 'self'", $response->headers->get('Content-Security-Policy'));
    }

    public function test_strict_transport_security_header_present_when_secure(): void
    {
        $response = $this->get('https://cjp-southern-star.example.com/login');

        $response->assertHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
    }

    public function test_public_registration_routes_are_disabled_and_redirect_to_login(): void
    {
        $this->get('/register')->assertRedirect('/login');

        foreach (['admin', 'driver', 'dispatch_officer', 'inventory_officer', 'sales_officer'] as $role) {
            $email = "blocked-{$role}@example.com";
            $this->post('/register', [
                'full_name' => "Blocked {$role}",
                'email' => $email,
                'contact_number' => '09171234567',
                'role' => $role,
                'password' => 'Password123!',
                'password_confirmation' => 'Password123!',
            ])->assertRedirect('/login');

            $this->assertDatabaseMissing('users', ['email' => $email]);
        }
    }

    public function test_login_rejects_ambiguous_names_and_requires_unique_email(): void
    {
        // Two active, approved users with identical full name
        $user1 = User::factory()->create([
            'name' => 'Duplicate Name',
            'email' => 'unique1@example.com',
            'password' => Hash::make('Password123!'),
            'role' => 'driver',
            'status' => 'active',
            'approval_status' => 'approved',
        ]);

        $user2 = User::factory()->create([
            'name' => 'Duplicate Name',
            'email' => 'unique2@example.com',
            'password' => Hash::make('Password123!'),
            'role' => 'driver',
            'status' => 'active',
            'approval_status' => 'approved',
        ]);

        // Attempt login with ambiguous full name
        $response = $this->from('/login')->post('/login', [
            'username' => 'Duplicate Name',
            'password' => 'Password123!',
        ]);

        $response->assertRedirect('/login');
        $response->assertSessionHasErrors(['username']);
        $this->assertGuest();

        // Successful login with unique email
        $successResponse = $this->post('/login', [
            'username' => 'unique1@example.com',
            'password' => 'Password123!',
        ]);

        $successResponse->assertRedirect(route('driver.fuel-lifting'));
        $this->assertAuthenticatedAs($user1);
    }

    public function test_csv_export_in_user_management_neutralizes_formula_triggers(): void
    {
        $admin = User::factory()->create([
            'role' => 'admin',
            'status' => 'active',
            'approval_status' => 'approved',
        ]);

        // Customers left User Management in Part 8 (#12); the staff export goes through the same sanitizer.
        User::factory()->create(['name' => '+InjectedStaff', 'role' => 'sales_officer', 'status' => 'active', 'approval_status' => 'approved', 'phone' => '@ManilaOffice']);
        User::factory()->create(['name' => '=1337', 'role' => 'inventory_officer', 'status' => 'active', 'approval_status' => 'approved']);

        $response = $this->actingAs($admin)->get('/admin/user-management/export?tab=office');

        $response->assertOk();
        $response->assertHeader('Content-Type', 'text/csv; charset=UTF-8');

        $content = $response->getContent();

        $this->assertStringContainsString("'+InjectedStaff", $content);
        $this->assertStringContainsString("'=1337", $content);
        $this->assertStringContainsString("'@ManilaOffice", $content);
    }

    public function test_withdrawal_receipt_authorization_enforced(): void
    {
        Storage::fake('local');
        $fakePath = 'withdrawal-receipts/sample-receipt.png';
        Storage::disk('local')->put($fakePath, 'fake-image-bytes');

        $depotId = DB::table('depots')->insertGetId([
            'depot_code' => 'DPT-01',
            'name' => 'Test Depot',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $fuelTypeId = DB::table('fuel_types')->where('code', 'DSL')->value('id')
            ?? DB::table('fuel_types')->insertGetId([
                'name' => 'DIESEL',
                'code' => 'DSL',
                'status' => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

        $truckId = DB::table('trucks')->insertGetId([
            'truck_code' => 'TRK-01',
            'plate_number' => 'ABC-1234',
            'capacity_liters' => 10000,
            'truck_type' => 'delivery',
            'status' => 'available',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $driverUser = User::factory()->create([
            'role' => 'driver',
            'status' => 'active',
            'approval_status' => 'approved',
        ]);

        $purchaseId = DB::table('purchases')->insertGetId([
            'purchase_code' => 'PO-RECEIPT-001',
            'depot_id' => $depotId,
            'purchase_date' => now()->toDateString(),
            'status' => 'hauled',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $purchaseItemId = DB::table('purchase_items')->insertGetId([
            'purchase_id' => $purchaseId,
            'fuel_type_id' => $fuelTypeId,
            'quantity_ordered_liters' => 5000,
            'unit_cost' => 50.00,
            'line_total' => 250000.00,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $haulId = DB::table('hauls')->insertGetId([
            'haul_code' => 'HL-RECEIPT-001',
            'purchase_id' => $purchaseId,
            'purchase_item_id' => $purchaseItemId,
            'depot_id' => $depotId,
            'fuel_type_id' => $fuelTypeId,
            'truck_id' => $truckId,
            'driver_user_id' => $driverUser->id,
            'quantity_liters' => 5000,
            'scheduled_at' => now(),
            'status' => 'completed',
            'withdrawal_receipt_path' => $fakePath,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // 1. Guest request -> redirected to login
        $guestResponse = $this->get('/withdrawal-receipts/'.$haulId);
        $guestResponse->assertRedirect('/login');

        // 2. Another driver -> 404 (Part 11: a driver may view only the receipts of their own lifts); sales -> 403
        $driver = User::factory()->create([
            'role' => 'driver',
            'status' => 'active',
            'approval_status' => 'approved',
        ]);
        $driverResponse = $this->actingAs($driver)->get('/withdrawal-receipts/'.$haulId);
        $driverResponse->assertNotFound();

        $salesOfficer = User::factory()->create([
            'role' => 'sales_officer',
            'status' => 'active',
            'approval_status' => 'approved',
        ]);
        $salesOfficerResponse = $this->actingAs($salesOfficer)->get('/withdrawal-receipts/'.$haulId);
        $salesOfficerResponse->assertForbidden();

        // 3. Authorized roles (admin, inventory_officer) -> 200 OK
        $admin = User::factory()->create([
            'role' => 'admin',
            'status' => 'active',
            'approval_status' => 'approved',
        ]);
        $adminResponse = $this->actingAs($admin)->get('/withdrawal-receipts/'.$haulId);
        $adminResponse->assertOk();
        $this->assertSame('fake-image-bytes', $adminResponse->getContent());

        $inventoryOfficer = User::factory()->create([
            'role' => 'inventory_officer',
            'status' => 'active',
            'approval_status' => 'approved',
        ]);
        $ioResponse = $this->actingAs($inventoryOfficer)->get('/withdrawal-receipts/'.$haulId);
        $ioResponse->assertOk();
        $this->assertSame('fake-image-bytes', $ioResponse->getContent());
    }
}
