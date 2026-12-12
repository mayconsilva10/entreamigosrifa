<?php

namespace Tests\Feature\Platform;

use App\Models\Customer;
use App\Models\PlatformAdmin;
use App\Models\PlatformAuditLog;
use App\Models\Raffle;
use App\Services\Platform\CustomerImpersonation;
use App\Support\PlatformArea;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * "Entrar como dono" (só Owner): faixa no /admin, dinheiro e senha bloqueados, início e fim auditados,
 * sessão cai quando o usuário da gestão sai.
 */
class CustomerImpersonationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    private function owner(): Customer
    {
        $owner = Customer::factory()->create(['name' => 'Maria Souza', 'email' => 'maria@gmail.com']);
        Raffle::factory()->for($owner)->create();

        return $owner;
    }

    public function test_owner_role_enters_as_owner_with_banner_and_audit(): void
    {
        $owner = $this->owner();
        $admin = PlatformAdmin::factory()->create();

        $this->actingAs($admin, 'platform')
            ->post(route('platform.customers.impersonate', $owner->id), ['reason' => 'Suporte ao dono'])
            ->assertRedirect('/admin');

        $this->assertAuthenticatedAs($owner, 'admin');
        $log = PlatformAuditLog::query()->latest('id')->firstOrFail();
        $this->assertSame('customer.impersonation_started', $log->action);
        $this->assertSame($admin->id, $log->platform_admin_id);
        $this->assertSame(['reason' => 'Suporte ao dono'], $log->changes);

        $html = $this->get('/admin')->assertOk()->getContent();
        $this->assertStringContainsString('Você está vendo como Maria Souza', $html);
        $this->assertStringContainsString('Voltar para a gestão', $html);
        $this->assertStringContainsString('action="'.route('admin.impersonation.leave').'"', $html);
        $this->assertStringNotContainsString('/'.PlatformArea::path().'/', $html);
        $this->assertNull($owner->fresh()->last_login_at);
    }

    public function test_money_and_password_actions_are_blocked_while_impersonating(): void
    {
        $owner = $this->owner();
        $this->actingAs(PlatformAdmin::factory()->create(), 'platform')
            ->post(route('platform.customers.impersonate', $owner->id));

        $this->get('/admin/customer/getPassword')->assertRedirect()->assertSessionHas('toast');
        $this->post('/admin/customer/setPassword', ['password' => 'x'])->assertRedirect();
        $this->post('/admin/customer/setPayments', [])->assertRedirect();
        $this->get('/admin/customer/mercadopago/connect')->assertRedirect();
        $this->postJson('/admin/customer/mercadopago/disconnect')->assertForbidden();
        $this->get('/admin/1/checkout')->assertRedirect();
        $this->assertTrue($owner->fresh()->password === null);

        $this->get('/admin/customer/profile')->assertOk();
    }

    public function test_leaving_ends_session_audits_and_returns_to_detail(): void
    {
        $owner = $this->owner();
        $admin = PlatformAdmin::factory()->create();
        $this->actingAs($admin, 'platform')->post(route('platform.customers.impersonate', $owner->id));

        $this->post(route('admin.impersonation.leave'))->assertRedirect(route('platform.customers.show', $owner->id));

        $this->assertGuest('admin');
        $this->assertAuthenticatedAs($admin, 'platform');
        $log = PlatformAuditLog::query()->latest('id')->firstOrFail();
        $this->assertSame('customer.impersonation_ended', $log->action);
        $this->assertSame($admin->id, $log->platform_admin_id);
        $this->assertArrayHasKey('duration_seconds', $log->changes);
        $this->assertNull(session(CustomerImpersonation::SESSION_KEY));
    }

    public function test_session_ends_when_platform_admin_logs_out(): void
    {
        $owner = $this->owner();
        $this->actingAs(PlatformAdmin::factory()->create(), 'platform')->post(route('platform.customers.impersonate', $owner->id));

        $this->post(route('platform.logout'))->assertRedirect(route('platform.login'));

        $this->assertGuest('admin');
        $this->assertSame(1, PlatformAuditLog::query()->where('action', 'customer.impersonation_ended')->count());
    }

    public function test_session_ends_when_platform_admin_is_disabled(): void
    {
        $owner = $this->owner();
        $admin = PlatformAdmin::factory()->create();
        $this->actingAs($admin, 'platform')->post(route('platform.customers.impersonate', $owner->id));

        $admin->forceFill(['disabled_at' => now()])->save();

        $this->get('/admin')->assertRedirect('/admin/login');
        $this->assertGuest('admin');
    }

    public function test_finance_and_support_cannot_impersonate(): void
    {
        $owner = $this->owner();

        foreach ([PlatformAdmin::factory()->finance()->create(), PlatformAdmin::factory()->support()->create()] as $admin) {
            $this->actingAs($admin, 'platform')->post(route('platform.customers.impersonate', $owner->id))->assertForbidden();
        }

        $this->assertGuest('admin');
        $this->assertSame(0, PlatformAuditLog::query()->where('action', 'customer.impersonation_started')->count());
    }

    public function test_regular_owner_session_has_no_banner(): void
    {
        $owner = $this->owner();

        $html = $this->actingAs($owner, 'admin')->get('/admin')->assertOk()->getContent();

        $this->assertStringNotContainsString('adm-impersonation', $html);
        $this->get('/admin/customer/getPassword')->assertOk();
    }
}
