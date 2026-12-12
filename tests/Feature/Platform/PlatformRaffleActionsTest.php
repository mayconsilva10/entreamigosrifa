<?php

namespace Tests\Feature\Platform;

use App\Models\Customer;
use App\Models\NumberPayment;
use App\Models\PlatformAdmin;
use App\Models\PlatformAuditLog;
use App\Models\Raffle;
use App\Models\Transaction;
use App\Services\Platform\PlatformDashboard;
use App\Services\Platform\PlatformRaffleDetail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Detalhe e ações da gestão sobre rifas: Gates por papel, motivo obrigatório, auditoria com antes/depois,
 * liberação manual no financeiro e exclusão protegida quando há dinheiro recebido.
 */
class PlatformRaffleActionsTest extends TestCase
{
    use RefreshDatabase;

    private Customer $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->owner = Customer::factory()->withMercadoPago(['access_token' => 'APP_USR-super-secret'])->create(['name' => 'Maria Souza']);
    }

    private function latestAudit(): PlatformAuditLog
    {
        return PlatformAuditLog::query()->latest('id')->firstOrFail();
    }

    private function asRole(string $role = 'owner'): static
    {
        $factory = PlatformAdmin::factory();
        $admin = match ($role) {
            'finance' => $factory->finance()->create(),
            'support' => $factory->support()->create(),
            default => $factory->create(),
        };

        return $this->actingAs($admin, 'platform');
    }

    public function test_detail_shows_map_payments_fees_winners_and_actions_without_tokens(): void
    {
        $buyer = Customer::factory()->create(['name' => 'Comprador Um']);
        $raffle = Raffle::factory()->for($this->owner)
            ->withNumbers([1, 2], Raffle::UNAVAILABLE, $buyer->id)
            ->withNumbers([50], Raffle::RESERVED, $buyer->id)
            ->create(['title' => 'Rifa da Moto', 'winners' => json_encode([['number' => 2, 'name' => 'Comprador Um']])]);
        Transaction::factory()->for($raffle)->amount(12.5)->create();
        NumberPayment::factory()->for($raffle)->for($buyer)->approved()->create(['amount' => 20, 'numbers' => [1, 2]]);

        $html = $this->asRole()->get(route('platform.raffles.show', $raffle->id))->assertOk()->getContent();

        $this->assertStringContainsString('Rifa da Moto', $html);
        $this->assertStringContainsString('adm-numap__cell', $html);
        $this->assertStringContainsString('Comprador Um', $html);
        $this->assertStringContainsString('12,50', $html);
        $this->assertStringContainsString('Ganhadores', $html);
        $this->assertStringContainsString(url('/share/'.$raffle->share_code), $html);
        $this->assertStringContainsString('Entrar como dono nesta rifa', $html);
        $this->assertStringContainsString('Suspender rifa', $html);
        $this->assertStringContainsString('data-delete-blocked', $html);
        $this->assertStringNotContainsString('APP_USR', $html);
    }

    public function test_detail_map_groups_large_raffles_into_segments(): void
    {
        $raffle = Raffle::factory()->for($this->owner)->withNumbers([1, 2, 3], Raffle::UNAVAILABLE, $this->owner->id)->create(['total_numbers' => 1000]);

        $map = app(PlatformRaffleDetail::class)->map($raffle);

        $this->assertCount(100, $map);
        $this->assertSame(['from' => 1, 'to' => 10, 'paid' => 3, 'reserved' => 0, 'free' => 7], $map[0]);
        $this->assertSame(10, $map[99]['free']);
    }

    public function test_support_sees_no_money_nor_release_or_delete(): void
    {
        $raffle = Raffle::factory()->for($this->owner)->awaitingPayment()->create();
        Transaction::factory()->for($raffle)->amount(12.5)->create();

        $html = $this->asRole('support')->get(route('platform.raffles.show', $raffle->id))->assertOk()->getContent();

        $this->assertStringContainsString('Suspender rifa', $html);
        $this->assertStringNotContainsString('Liberar manualmente', $html);
        $this->assertStringNotContainsString('Excluir rifa', $html);
        $this->assertStringNotContainsString('Entrar como dono', $html);
        $this->assertStringNotContainsString('12,50', $html);

        $this->post(route('platform.raffles.release', $raffle->id), ['kind' => 'courtesy', 'reason' => 'Parceiro'])->assertForbidden();
        $this->post(route('platform.raffles.destroy', $raffle->id), ['reason' => 'Teste'])->assertForbidden();
        $this->assertSame(Raffle::STATUS_AWAITING_PAYMENT, $raffle->fresh()->status);
    }

    public function test_finance_releases_but_cannot_suspend(): void
    {
        $raffle = Raffle::factory()->for($this->owner)->create();

        $this->asRole('finance')->post(route('platform.raffles.suspend', $raffle->id), ['reason' => 'Denúncia'])->assertForbidden();
        $this->assertFalse($raffle->fresh()->isSuspended());
    }

    public function test_suspend_and_reactivate_are_audited_and_require_reason(): void
    {
        $raffle = Raffle::factory()->for($this->owner)->create();

        $this->asRole('support')->post(route('platform.raffles.suspend', $raffle->id), ['reason' => ''])
            ->assertRedirect(route('platform.raffles.show', $raffle->id));
        $this->assertFalse($raffle->fresh()->isSuspended());
        $this->assertSame(0, PlatformAuditLog::query()->count());

        $this->post(route('platform.raffles.suspend', $raffle->id), ['reason' => 'Denúncia de golpe'])->assertRedirect();
        $this->assertTrue($raffle->fresh()->isSuspended());
        $audit = $this->latestAudit();
        $this->assertSame('raffle.suspended', $audit->action);
        $this->assertSame($raffle->id, (int) $audit->subject_id);
        $this->assertSame(['suspended' => false], $audit->changes['before']);
        $this->assertSame('Denúncia de golpe', $audit->changes['after']['reason']);

        $this->post(route('platform.raffles.reactivate', $raffle->id), ['reason' => 'Verificado'])->assertRedirect();
        $this->assertFalse($raffle->fresh()->isSuspended());
        $audit = $this->latestAudit();
        $this->assertSame('raffle.reactivated', $audit->action);
        $this->assertSame('Denúncia de golpe', $audit->changes['before']['reason']);
        $this->assertFalse($audit->changes['after']['suspended']);
    }

    public function test_manual_release_activates_the_raffle_and_shows_up_in_finance(): void
    {
        $raffle = Raffle::factory()->for($this->owner)->awaitingPayment()->create();

        $this->asRole('finance')->post(route('platform.raffles.release', $raffle->id), [
            'kind' => 'external', 'amount' => '35,90', 'reason' => 'Pagou por transferência',
        ])->assertRedirect(route('platform.raffles.show', $raffle->id));

        $this->assertSame(Raffle::STATUS_ACTIVE, $raffle->fresh()->status);
        $transaction = Transaction::query()->sole();
        $this->assertSame('manual', $transaction->gateway);
        $this->assertSame('approved', $transaction->status);
        $payload = json_decode($transaction->payload, true);
        $this->assertSame('Pagou por transferência', $payload['reason']);
        $this->assertEquals(35.9, $payload['transaction_amount']);

        $audit = $this->latestAudit();
        $this->assertSame('raffle.released_manually', $audit->action);
        $this->assertSame(Raffle::STATUS_AWAITING_PAYMENT, $audit->changes['before']['status']);
        $this->assertSame($transaction->id, $audit->changes['after']['transaction_id']);

        $summary = app(PlatformDashboard::class)->summary(7);
        $this->assertEquals(35.9, $summary['revenue']['current']);
        $this->assertSame(1, $summary['raffles']['released']['current']);

        $this->get(route('platform.raffles.show', $raffle->id))->assertOk()->assertSee('35,90')->assertSee('Liberação manual pela gestão');
    }

    public function test_courtesy_release_has_zero_amount_and_only_awaiting_raffles_can_be_released(): void
    {
        $raffle = Raffle::factory()->for($this->owner)->awaitingPayment()->create();
        $this->asRole()->post(route('platform.raffles.release', $raffle->id), ['kind' => 'courtesy', 'amount' => '99', 'reason' => 'Parceiro'])->assertRedirect();

        $this->assertSame(0.0, (float) json_decode(Transaction::query()->sole()->payload, true)['transaction_amount']);

        $this->post(route('platform.raffles.release', $raffle->id), ['kind' => 'courtesy', 'reason' => 'De novo'])->assertRedirect();
        $this->assertSame(1, Transaction::query()->count());

        $other = Raffle::factory()->for($this->owner)->awaitingPayment()->create();
        $this->post(route('platform.raffles.release', $other->id), ['kind' => 'external', 'amount' => '', 'reason' => 'Sem valor'])->assertRedirect();
        $this->assertSame(Raffle::STATUS_AWAITING_PAYMENT, $other->fresh()->status);
    }

    public function test_force_finish_releases_reservations_and_is_audited(): void
    {
        $buyer = Customer::factory()->create();
        $raffle = Raffle::factory()->for($this->owner)->withNumbers([5], Raffle::RESERVED, $buyer->id)->create();

        $this->asRole('support')->post(route('platform.raffles.finish', $raffle->id), ['reason' => 'Dono pediu'])->assertRedirect();

        $this->assertSame(Raffle::STATUS_FINISHED, $raffle->fresh()->status);
        $this->assertSame('raffle.finished', $this->latestAudit()->action);
        $this->assertSame(Raffle::STATUS_ACTIVE, $this->latestAudit()->changes['before']['status']);
    }

    public function test_delete_is_blocked_with_approved_payments(): void
    {
        $raffle = Raffle::factory()->for($this->owner)->create();
        NumberPayment::factory()->for($raffle)->for(Customer::factory())->approved()->create();

        $this->asRole()->post(route('platform.raffles.destroy', $raffle->id), ['reason' => 'Limpeza'])
            ->assertRedirect(route('platform.raffles.show', $raffle->id))
            ->assertSessionHas('toast', fn (array $toast) => $toast[0] === 'danger');

        $this->assertNotNull($raffle->fresh());
        $this->assertSame(0, PlatformAuditLog::query()->count());
    }

    public function test_owner_deletes_raffle_without_money_and_keeps_fee_history(): void
    {
        $raffle = Raffle::factory()->for($this->owner)->withNumbers([3], Raffle::RESERVED, $this->owner->id)->create(['title' => 'Rifa Teste']);
        $fee = Transaction::factory()->for($raffle)->amount(10)->create();

        $this->asRole()->post(route('platform.raffles.destroy', $raffle->id), ['reason' => 'Rifa duplicada'])
            ->assertRedirect(route('platform.raffles.index'));

        $this->assertNull($raffle->fresh());
        $this->assertNotNull($fee->fresh());
        $audit = $this->latestAudit();
        $this->assertSame('raffle.deleted', $audit->action);
        $this->assertSame('Rifa Teste', $audit->changes['before']['title']);
        $this->assertSame('Rifa duplicada', $audit->changes['after']['reason']);
    }

    public function test_impersonate_from_raffle_opens_its_admin_page(): void
    {
        $raffle = Raffle::factory()->for($this->owner)->create();
        $foreign = Raffle::factory()->create();

        $this->asRole()->post(route('platform.customers.impersonate', $this->owner->id), ['raffle' => $raffle->id])
            ->assertRedirect('/admin/sortition/'.$raffle->id.'/listSortition');
        $this->assertAuthenticatedAs($this->owner, 'admin');

        $this->post(route('platform.customers.impersonate', $this->owner->id), ['raffle' => $foreign->id])
            ->assertRedirect('/admin');
    }

    public function test_unknown_raffle_is_404(): void
    {
        $this->asRole()->get(route('platform.raffles.show', 999))->assertNotFound();
        $this->post(route('platform.raffles.suspend', 999), ['reason' => 'Teste'])->assertNotFound();
    }
}
