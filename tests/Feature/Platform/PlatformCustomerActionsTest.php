<?php

namespace Tests\Feature\Platform;

use App\Models\Customer;
use App\Models\NumberPayment;
use App\Models\PlatformAdmin;
use App\Models\PlatformAuditLog;
use App\Models\Raffle;
use App\Models\Transaction;
use App\Notifications\CustomerResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * Detalhe do dono e ações da gestão: Gates por papel, motivo obrigatório nas destrutivas e auditoria com antes/depois.
 */
class PlatformCustomerActionsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    private function owner(array $attributes = []): Customer
    {
        $owner = Customer::factory()
            ->withMercadoPago(['access_token' => 'APP_USR-super-secret', 'refresh_token' => 'TG-refresh-secret'], ['external_account_id' => '998877'])
            ->create(array_merge(['name' => 'Maria Souza', 'email' => 'maria@gmail.com', 'phone' => '18991234115'], $attributes));
        $raffle = Raffle::factory()->for($owner)->create(['title' => 'Rifa da Moto']);
        Transaction::factory()->for($raffle)->amount(12.5)->create();
        NumberPayment::factory()->for($raffle)->for(Customer::factory()->create(['name' => 'Comprador Um']))->approved()->create(['amount' => 40]);

        return $owner;
    }

    private function latestAudit(): PlatformAuditLog
    {
        return PlatformAuditLog::query()->latest('id')->firstOrFail();
    }

    public function test_detail_shows_full_data_without_tokens(): void
    {
        $owner = $this->owner();

        $html = $this->actingAs(PlatformAdmin::factory()->create(), 'platform')
            ->get(route('platform.customers.show', $owner->id))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('maria@gmail.com', $html);
        $this->assertStringContainsString('(18) 99123-4115', $html);
        $this->assertStringContainsString('998877', $html);
        $this->assertStringContainsString('Rifa da Moto', $html);
        $this->assertStringContainsString('Comprador Um', $html);
        $this->assertStringContainsString('12,50', $html);
        $this->assertStringContainsString('Entrar como dono', $html);
        $this->assertStringContainsString('Bloquear dono', $html);
        $this->assertStringNotContainsString('APP_USR', $html);
        $this->assertStringNotContainsString('TG-refresh', $html);
    }

    public function test_support_manages_without_money_or_impersonation_and_finance_only_reads(): void
    {
        $owner = $this->owner();

        $support = $this->actingAs(PlatformAdmin::factory()->support()->create(), 'platform')
            ->get(route('platform.customers.show', $owner->id))->assertOk()->getContent();
        $this->assertStringContainsString('Bloquear dono', $support);
        $this->assertStringNotContainsString('Entrar como dono', $support);
        $this->assertStringNotContainsString('12,50', $support);
        $this->assertStringNotContainsString('Comprador Um', $support);

        $this->post(route('platform.customers.impersonate', $owner->id))->assertForbidden();
        $this->assertGuest('admin');

        $finance = $this->actingAs(PlatformAdmin::factory()->finance()->create(), 'platform')
            ->get(route('platform.customers.show', $owner->id))->assertOk()->getContent();
        $this->assertStringContainsString('12,50', $finance);
        $this->assertStringNotContainsString('Bloquear dono', $finance);

        $this->post(route('platform.customers.block', $owner->id), ['reason' => 'Fraude'])->assertForbidden();
        $this->assertFalse($owner->fresh()->isBlocked());
    }

    public function test_block_requires_reason_and_is_audited(): void
    {
        $owner = $this->owner();
        $admin = PlatformAdmin::factory()->support()->create();

        $this->actingAs($admin, 'platform')
            ->post(route('platform.customers.block', $owner->id), ['reason' => ' '])
            ->assertRedirect(route('platform.customers.show', $owner->id))
            ->assertSessionHas('toast', ['danger', 'Informe o motivo (pelo menos 3 caracteres).']);
        $this->assertFalse($owner->fresh()->isBlocked());

        $this->post(route('platform.customers.block', $owner->id), ['reason' => 'Fraude reportada'])
            ->assertSessionHas('toast', ['success', 'Dono bloqueado. A sessão dele no painel foi encerrada.']);

        $this->assertTrue($owner->fresh()->isBlocked());
        $log = $this->latestAudit();
        $this->assertSame('customer.blocked', $log->action);
        $this->assertSame($admin->id, $log->platform_admin_id);
        $this->assertSame($owner->id, (int) $log->subject_id);
        $this->assertSame(['blocked' => false], $log->changes['before']);
        $this->assertSame(['blocked' => true, 'reason' => 'Fraude reportada'], $log->changes['after']);

        $this->post(route('platform.customers.unblock', $owner->id))->assertRedirect();
        $this->assertFalse($owner->fresh()->isBlocked());
        $log = $this->latestAudit();
        $this->assertSame('customer.unblocked', $log->action);
        $this->assertSame('Fraude reportada', $log->changes['before']['reason']);
        $this->assertSame(['blocked' => false], $log->changes['after']);

        $html = $this->get(route('platform.customers.show', $owner->id))->getContent();
        $this->assertStringNotContainsString('Histórico na gestão', $html);
    }

    public function test_owner_sees_audit_timeline(): void
    {
        $owner = $this->owner();
        $admin = PlatformAdmin::factory()->create(['name' => 'Carlos Equipe']);

        $this->actingAs($admin, 'platform')->post(route('platform.customers.block', $owner->id), ['reason' => 'Fraude <script>']);

        $html = $this->get(route('platform.customers.show', $owner->id))->getContent();
        $this->assertStringContainsString('Histórico na gestão', $html);
        $this->assertStringContainsString('Dono bloqueado', $html);
        $this->assertStringContainsString('Carlos Equipe', $html);
        $this->assertStringContainsString('Motivo: Fraude &lt;script&gt;', $html);
    }

    public function test_edit_audits_only_changed_fields(): void
    {
        $owner = $this->owner();
        Customer::factory()->create(['email' => 'ocupado@example.com']);
        $admin = PlatformAdmin::factory()->create();

        $this->actingAs($admin, 'platform')
            ->post(route('platform.customers.update', $owner->id), ['name' => 'Maria Souza', 'email' => 'ocupado@example.com', 'phone' => '18991234115'])
            ->assertSessionHas('toast');
        $this->assertSame('maria@gmail.com', $owner->fresh()->email);
        $this->assertSame(0, PlatformAuditLog::query()->where('action', 'customer.updated')->count());

        $this->post(route('platform.customers.update', $owner->id), ['name' => 'Maria S. Lima', 'email' => 'MARIA@gmail.com', 'phone' => '(18) 98888-7777'])
            ->assertSessionHas('toast', ['success', 'Dados do dono atualizados.']);

        $owner->refresh();
        $this->assertSame('Maria S. Lima', $owner->name);
        $this->assertSame('18988887777', $owner->phone);
        $log = $this->latestAudit();
        $this->assertSame('customer.updated', $log->action);
        $this->assertSame(['name' => 'Maria Souza', 'phone' => '18991234115'], $log->changes['before']);
        $this->assertSame(['name' => 'Maria S. Lima', 'phone' => '18988887777'], $log->changes['after']);
    }

    public function test_disconnect_mercado_pago_requires_reason_and_hides_tokens_in_audit(): void
    {
        $owner = $this->owner();

        $this->actingAs(PlatformAdmin::factory()->create(), 'platform')
            ->post(route('platform.customers.mercadopago.disconnect', $owner->id), ['reason' => ''])
            ->assertSessionHas('toast', ['danger', 'Informe o motivo (pelo menos 3 caracteres).']);
        $this->assertTrue($owner->fresh()->hasMercadoPagoConnected());

        $this->post(route('platform.customers.mercadopago.disconnect', $owner->id), ['reason' => 'Pedido do dono'])
            ->assertSessionHas('toast', ['success', 'Mercado Pago desconectado.']);

        $this->assertFalse($owner->fresh()->hasMercadoPagoConnected());
        $log = $this->latestAudit();
        $this->assertSame('customer.mp_disconnected', $log->action);
        $this->assertTrue($log->changes['before']['mp_connected']);
        $this->assertSame('Pedido do dono', $log->changes['reason']);
        $this->assertStringNotContainsString('APP_USR', json_encode($log->changes));
    }

    public function test_password_reset_link_is_sent_and_audited(): void
    {
        Notification::fake();
        $owner = $this->owner();

        $this->actingAs(PlatformAdmin::factory()->support()->create(), 'platform')
            ->post(route('platform.customers.password', $owner->id))
            ->assertSessionHas('toast', ['success', 'Link de redefinição enviado para ma***@gmail.com.']);

        Notification::assertSentTo($owner, CustomerResetPassword::class);
        $log = $this->latestAudit();
        $this->assertSame('customer.password_reset_sent', $log->action);
        $this->assertSame(['email' => 'ma***@gmail.com'], $log->changes);
    }

    public function test_non_owner_customer_and_non_numeric_id_are_404(): void
    {
        $buyer = Customer::factory()->create();
        $this->actingAs(PlatformAdmin::factory()->create(), 'platform');

        $this->get(route('platform.customers.show', $buyer->id))->assertNotFound();
        $this->get(route('platform.customers.index').'/abc')->assertNotFound();
    }
}
