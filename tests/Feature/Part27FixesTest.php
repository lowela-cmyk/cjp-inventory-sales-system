<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\PurchaseFlows;
use Tests\Feature\Audit\AuditTestCase;

class Part27FixesTest extends AuditTestCase
{
    use PurchaseFlows;

    public function test_register_routes_redirect_to_login_and_login_page_has_no_sign_up_link(): void
    {
        $this->get(route('login'))
            ->assertOk()
            ->assertDontSee('Click Here.')
            ->assertDontSee(route('register'));

        $this->get(route('register'))->assertRedirect(route('login'));

        $this->post(route('register.store'), [
            'full_name' => 'Public Signup',
            'email' => 'public-signup@example.test',
            'contact_number' => '09171234567',
            'role' => 'driver',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
        ])->assertRedirect(route('login'));

        $this->assertDatabaseMissing('users', ['email' => 'public-signup@example.test']);
    }

    public function test_admin_can_create_every_role_in_user_management(): void
    {
        $a = $this->actors();
        $roles = ['admin', 'inventory_officer', 'sales_officer', 'dispatch_officer'];

        foreach ($roles as $index => $role) {
            $email = "p27-{$role}@example.test";
            $this->actingAs($a['admin'])->post(route('admin.user-management.staff.store'), [
                'name' => "Part27 {$role}",
                'email' => $email,
                'phone' => '0917000001'.$index,
                'role' => $role,
                'status' => 'active',
                'password' => 'Password123!',
                'password_confirmation' => 'Password123!',
            ])->assertSessionHasNoErrors();

            $this->assertDatabaseHas('users', [
                'email' => $email,
                'role' => $role,
                'status' => 'active',
                'approval_status' => 'approved',
            ]);
        }

        // Driver role is retired from Office Staff and managed as a non-login record in the Drivers tab.
        $this->actingAs($a['admin'])->post(route('admin.user-management.staff.store'), [
            'name' => 'Part27 driver',
            'email' => 'p27-driver@example.test',
            'phone' => '09170000019',
            'role' => 'driver',
            'status' => 'active',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
        ])->assertSessionHasErrors('role');
    }

    public function test_sales_breakdown_shows_ordered_quantity_and_line_total_only_unless_order_has_f1(): void
    {
        $a = $this->actors();
        $dsl = $this->purchaseLine($a, 'DSL', 20000);

        $html = $this->actingAs($a['sales'])->get(route('sales-officer.sales'))->assertOk()->getContent();
        $recordForm = substr($html, strpos($html, 'id="record-sale-form"'), 30000);
        $this->assertStringContainsString('>Ordered Quantity<', $recordForm);
        $this->assertStringContainsString('>Line Total<', $recordForm);
        foreach (['>Ordered Amount<', '>Fuel Amount<', '>Total Amount<', '>Fuel Total<', '>F1 Amount<', '>F1 Total<'] as $removed) {
            $this->assertStringNotContainsString($removed, $recordForm);
        }

        // Standard sale without F1 also hides redundant boxes in Edit Sales.
        $this->actingAs($a['sales'])->post(route('sales-officer.sales.store'), [
            'idempotency_key' => (string) Str::uuid(),
            'form_context' => 'record-sale',
            'delivery_type' => 'depot_to_client',
            'customer_id' => $a['customer'],
            'sale_date' => '2026-11-23',
            'items' => [['purchase_item_id' => $dsl, 'quantity_liters' => 1000, 'unit_price' => 62]],
            'payment_method' => 'cash_on_delivery',
            'payment_terms' => 'installment',
        ])->assertSessionHasNoErrors();
        $saleId = $this->lastSaleId();

        $editHtml = $this->actingAs($a['sales'])->get(route('sales-officer.sales'))->assertOk()->getContent();
        $modalStart = strpos($editHtml, 'id="so-sales-edit-'.$saleId.'"');
        $modal = substr($editHtml, $modalStart, 25000);
        $this->assertStringContainsString('>Ordered Quantity<', $modal);
        $this->assertStringContainsString('>Line Total<', $modal);
        $this->assertStringNotContainsString('>Fuel Amount<', $modal);
        $this->assertStringNotContainsString('>Fuel Total<', $modal);
    }
}
