<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\ModuleActivityService;
use Illuminate\Support\Facades\File;
use Tests\Feature\Audit\AuditTestCase;

class Part29Items1And2Test extends AuditTestCase
{
    public function test_dashboard_expected_sales_revenue_and_margin_use_full_width_tall_rows(): void
    {
        $a = $this->actors();

        $this->actingAs($a['admin'])->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSee('Expected Sales Revenue')
            ->assertSee('Stock Out V.S Receivables Margin')
            ->assertSee('dash-revenue-row')
            ->assertSee('dash-chart-canvas dash-chart-canvas-tall')
            ->assertSee('dash-margin-panel')
            ->assertSee('dash-chart-canvas-compact');

        $css = File::get(resource_path('css/dashboard.css'));
        $this->assertMatchesRegularExpression('/\.dash-revenue-row\s*\{[^}]*grid-template-columns:\s*minmax\(0,\s*1fr\);/s', $css);
        $this->assertStringContainsString('min-height: 400px;', $css);

        $js = File::get(resource_path('js/dashboard.js'));
        $this->assertStringContainsString('pointRadius: 4', $js);
        $this->assertStringContainsString('borderWidth: 2.5', $js);
    }

    public function test_account_requests_tab_red_dot_and_alerts_are_removed_while_db_rows_stay(): void
    {
        $a = $this->actors();
        $pending = User::factory()->create([
            'name' => 'Kept Pending User',
            'email' => 'kept-pending@example.test',
            'role' => 'driver',
            'status' => 'active',
            'approval_status' => 'pending',
        ]);

        // No Account Requests module or red-dot alert tracked for admin.
        $this->assertNotContains('account-requests', ModuleActivityService::ROLE_MODULES['admin']);
        $this->assertNotContains('account-requests', app(ModuleActivityService::class)->unseenModules($a['admin']));

        // Old /account-requests URL redirects cleanly to User Management.
        $this->actingAs($a['admin'])->get(route('admin.account-requests'))
            ->assertRedirect(route('admin.user-management'));

        // User Management renders without the Account Requests tab/panel, even if ?tab=account-requests is requested.
        $this->actingAs($a['admin'])->get(route('admin.user-management', ['tab' => 'account-requests']))
            ->assertOk()
            ->assertSee('Office Staff')
            ->assertSee('Drivers')
            ->assertDontSee('Account Requests')
            ->assertDontSee('data-tab-target="account-requests"', false)
            ->assertDontSee('data-tab-panel="account-requests"', false);

        // Existing pending row remains untouched in the database.
        $this->assertDatabaseHas('users', [
            'id' => $pending->id,
            'email' => 'kept-pending@example.test',
            'approval_status' => 'pending',
        ]);
    }
}
