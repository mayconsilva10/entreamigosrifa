<?php

namespace Tests\Feature\Platform;

use App\Models\Customer;
use App\Models\PlatformAdmin;
use App\Models\PlatformAuditLog;
use App\Models\PlatformGatewayAccount;
use App\Models\Raffle;
use App\Models\Transaction;
use App\Services\Platform\PlatformFinance;
use App\Services\ReleaseFee;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Financeiro da gestão: lista com filtros e totais, detalhe resumido, conferência e estorno no gateway da tarifa
 * (Mercado Pago e Asaas, Http::fake, conta salva na gestão ou .env como reserva), estorno manual auditado, CSV do filtro
 * e Gates (Support recebe 403).
 */
class PlatformFinanceTest extends TestCase
{
    use RefreshDatabase;

    private Customer $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
        config(['services.mercadopago.access_token' => 'PLATFORM-TOKEN']);
        $this->owner = Customer::factory()->withMercadoPago(['access_token' => 'APP_USR-super-secret'])->create(['name' => 'Maria Souza', 'email' => 'maria@gmail.com']);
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

    private function awaitingRaffle(array $attributes = []): Raffle
    {
        return Raffle::factory()->awaitingPayment()->for($this->owner)->create($attributes);
    }

    /** Pagamento do Mercado Pago como a API devolve; $amount = null usa a taxa atual da rifa. */
    private function mpPayment(string $id, string $status, Raffle|int $raffle, ?string $reference = null, ?float $amount = null): array
    {
        $raffleId = $raffle instanceof Raffle ? $raffle->id : $raffle;
        $amount ??= $raffle instanceof Raffle ? max(ReleaseFee::amount($raffle), 0.01) : 15.0;

        return [
            'id' => (int) $id,
            'status' => $status,
            'external_reference' => $reference ?? (string) $raffleId,
            'payment_method_id' => 'pix',
            'transaction_amount' => $amount,
            'currency_id' => 'BRL',
            'date_approved' => $status === 'approved' ? '2026-11-20T10:00:00.000-03:00' : null,
            'transaction_details' => ['total_paid_amount' => $amount, 'net_received_amount' => 14.5],
            'payer' => ['email' => 'segredo@exemplo.com'],
        ];
    }

    private function fakePayment(string $id, string $status, Raffle|int $raffle, ?string $reference = null, ?float $amount = null): void
    {
        Http::fake(['api.mercadopago.com/v1/payments/'.$id => Http::response($this->mpPayment($id, $status, $raffle, $reference, $amount))]);
    }

    /** Cobrança do Asaas como a API devolve. */
    private function asaasPayment(string $id, string $status, Raffle $raffle, array $overrides = []): array
    {
        return array_merge([
            'id' => $id,
            'status' => $status,
            'externalReference' => ReleaseFee::reference($raffle),
            'value' => max(ReleaseFee::amount($raffle), 5),
            'netValue' => 4.01,
            'billingType' => 'PIX',
            'confirmedDate' => '2026-11-20',
            'customer' => 'cus_segredo',
        ], $overrides);
    }

    public function test_support_gets_403_on_every_finance_route(): void
    {
        $transaction = Transaction::factory()->create();

        $this->asRole('support');
        $this->get(route('platform.finance.index'))->assertForbidden();
        $this->get(route('platform.finance.show', $transaction->id))->assertForbidden();
        $this->get(route('platform.finance.export'))->assertForbidden();
        $this->post(route('platform.finance.check', $transaction->id))->assertForbidden();
        $this->post(route('platform.finance.refund', $transaction->id), ['reason' => 'Teste'])->assertForbidden();

        $this->assertSame('approved', $transaction->fresh()->status);
    }

    public function test_guest_gets_404(): void
    {
        $this->get(route('platform.finance.index'))->assertNotFound();
    }

    public function test_list_shows_totals_masked_owner_and_no_tokens(): void
    {
        $raffle = Raffle::factory()->for($this->owner)->create(['title' => 'Rifa da Moto']);
        Transaction::factory()->for($raffle)->amount(12.5)->create(['gateway_reference' => '111']);
        Transaction::factory()->for($raffle)->amount(7.25)->create(['gateway_reference' => '112']);
        Transaction::factory()->for($raffle)->amount(3)->pending()->create(['gateway_reference' => '113']);
        Transaction::factory()->for($raffle)->amount(4)->create(['gateway_reference' => '114', 'status' => 'refunded']);

        $html = $this->asRole('finance')->get(route('platform.finance.index'))->assertOk()->getContent();

        $this->assertStringContainsString('Rifa da Moto', $html);
        $this->assertStringContainsString('ma***@gmail.com', $html);
        $this->assertStringNotContainsString('maria@gmail.com', $html);
        $this->assertStringNotContainsString('APP_USR', $html);
        $this->assertStringContainsString('19,75', $html);
        $this->assertStringContainsString('data-finance-totals', $html);
        $this->assertStringContainsString('Exportar CSV', $html);
    }

    public function test_search_filters_by_status_gateway_period_and_query(): void
    {
        $moto = Raffle::factory()->for($this->owner)->create(['title' => 'Rifa da Moto']);
        $carro = Raffle::factory()->create(['title' => 'Rifa do Carro']);
        $old = Transaction::factory()->for($moto)->create(['gateway_reference' => '900']);
        $old->forceFill(['created_at' => now()->subDays(40)])->save();
        $pending = Transaction::factory()->for($moto)->pending()->create(['gateway_reference' => '901']);
        $manual = Transaction::factory()->for($carro)->create(['gateway' => 'manual', 'gateway_reference' => 'manual-1']);
        $rejected = Transaction::factory()->for($carro)->create(['status' => 'rejected', 'gateway_reference' => '902']);

        $finance = app(PlatformFinance::class);
        $ids = fn (array $query) => $finance->search($query)['items']->pluck('id')->sort()->values()->all();

        $this->assertSame([$pending->id], $ids(['status' => 'pending']));
        $this->assertSame([$rejected->id], $ids(['status' => 'failed']));
        $this->assertSame([$manual->id], $ids(['gateway' => 'manual']));
        $this->assertSame([$old->id], $ids(['q' => '900']));
        $this->assertSame([$old->id, $pending->id], $ids(['q' => 'maria']));
        $this->assertSame([$old->id], $ids(['to' => now()->subDays(30)->format('Y-m-d')]));
        $this->assertNotContains($old->id, $ids(['from' => now()->subDays(7)->format('Y-m-d')]));

        $result = $finance->search([]);
        $this->assertSame(4, $result['counts']['all']);
        $this->assertSame(2, $result['counts']['approved']);
        $this->assertSame(1, $result['counts']['failed']);
        $this->assertSame(2, $result['totals']['approved']['count']);
    }

    public function test_detail_shows_summary_without_raw_payload(): void
    {
        $raffle = Raffle::factory()->for($this->owner)->create(['title' => 'Rifa da Moto']);
        $transaction = Transaction::factory()->for($raffle)->create([
            'gateway_reference' => '555',
            'payload' => json_encode(['total_paid_amount' => 15, 'net_received_amount' => 14.5, 'payer_secret' => 'nao-mostrar']),
        ]);

        $html = $this->asRole('finance')->get(route('platform.finance.show', $transaction->id))->assertOk()->getContent();

        $this->assertStringContainsString('Rifa da Moto', $html);
        $this->assertStringContainsString('maria@gmail.com', $html);
        $this->assertStringContainsString('14,50', $html);
        $this->assertStringContainsString('data-finance-check', $html);
        $this->assertStringContainsString('Conferir no Mercado Pago', $html);
        $this->assertStringContainsString('Estornar no Mercado Pago', $html);
        $this->assertStringNotContainsString('nao-mostrar', $html);
        $this->assertStringNotContainsString('APP_USR', $html);
    }

    public function test_check_approved_releases_awaiting_raffle_and_audits(): void
    {
        $raffle = $this->awaitingRaffle();
        $transaction = Transaction::factory()->for($raffle)->pending()->create(['gateway_reference' => '777']);
        $this->fakePayment('777', 'approved', $raffle);

        $this->asRole('finance')->post(route('platform.finance.check', $transaction->id))
            ->assertRedirect(route('platform.finance.show', $transaction->id))
            ->assertSessionHas('toast', ['success', __('platform.finance.flash.check_released')]);

        $this->assertSame('approved', $transaction->fresh()->status);
        $this->assertSame(Raffle::STATUS_ACTIVE, $raffle->fresh()->status);
        $payload = json_decode($transaction->fresh()->payload, true);
        $this->assertSame('pix', $payload['payment_method_id']);
        $this->assertArrayNotHasKey('payer', $payload);
        Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer PLATFORM-TOKEN'));

        $log = PlatformAuditLog::query()->latest('id')->firstOrFail();
        $this->assertSame('transaction.checked', $log->action);
        $this->assertSame('pending', data_get($log->changes, 'before.status'));
        $this->assertTrue(data_get($log->changes, 'after.released'));
    }

    public function test_check_rejected_changes_nothing_on_the_raffle(): void
    {
        $raffle = $this->awaitingRaffle();
        $transaction = Transaction::factory()->for($raffle)->pending()->create(['gateway_reference' => '778']);
        $this->fakePayment('778', 'rejected', $raffle);

        $this->asRole()->post(route('platform.finance.check', $transaction->id))->assertRedirect();

        $this->assertSame(Raffle::STATUS_AWAITING_PAYMENT, $raffle->fresh()->status);
        $this->assertSame('rejected', $transaction->fresh()->status);
    }

    public function test_check_approved_keeps_suspended_raffle_suspended_and_awaiting(): void
    {
        $raffle = Raffle::factory()->awaitingPayment()->suspended('Golpe')->for($this->owner)->create();
        $transaction = Transaction::factory()->for($raffle)->pending()->create(['gateway_reference' => '779']);
        $this->fakePayment('779', 'approved', $raffle);

        $this->asRole()->post(route('platform.finance.check', $transaction->id))
            ->assertSessionHas('toast', ['success', __('platform.finance.flash.check_approved_suspended')]);

        $this->assertSame('approved', $transaction->fresh()->status);
        $this->assertSame(Raffle::STATUS_AWAITING_PAYMENT, $raffle->fresh()->status);
        $this->assertTrue($raffle->fresh()->isSuspended());
        $this->assertTrue(data_get(PlatformAuditLog::query()->latest('id')->first()->changes, 'after.kept_suspended'));

        $html = $this->get(route('platform.finance.show', $transaction->id))->getContent();
        $this->assertStringContainsString(e(__('platform.finance.detail.kept_suspended')), $html);
    }

    public function test_check_api_failure_changes_nothing(): void
    {
        $raffle = $this->awaitingRaffle();
        $transaction = Transaction::factory()->for($raffle)->pending()->create(['gateway_reference' => '780']);

        Http::fake(['api.mercadopago.com/*' => Http::response(['message' => 'error'], 500)]);
        $this->asRole()->post(route('platform.finance.check', $transaction->id))
            ->assertSessionHas('toast', ['danger', __('platform.finance.flash.check_unavailable', ['gateway' => 'Mercado Pago'])]);
        $this->assertSame('pending', $transaction->fresh()->status);
        $this->assertSame(0, PlatformAuditLog::query()->count());
    }

    public function test_check_payment_of_other_raffle_changes_nothing(): void
    {
        $raffle = $this->awaitingRaffle();
        $transaction = Transaction::factory()->for($raffle)->pending()->create(['gateway_reference' => '780']);

        $this->fakePayment('780', 'approved', $raffle->id + 999);
        $this->asRole()->post(route('platform.finance.check', $transaction->id))
            ->assertSessionHas('toast', ['danger', __('platform.finance.flash.check_mismatch')]);
        $this->assertSame('pending', $transaction->fresh()->status);
        $this->assertSame(Raffle::STATUS_AWAITING_PAYMENT, $raffle->fresh()->status);
        $this->assertSame(0, PlatformAuditLog::query()->count());
    }

    public function test_manual_transaction_cannot_be_checked(): void
    {
        $transaction = Transaction::factory()->create(['gateway' => 'manual', 'gateway_reference' => 'manual-1']);

        $this->asRole()->post(route('platform.finance.check', $transaction->id))
            ->assertSessionHas('toast', ['danger', __('platform.finance.flash.not_checkable')]);
        Http::assertNothingSent();
    }

    public function test_refund_requires_reason_and_is_audited(): void
    {
        $raffle = Raffle::factory()->for($this->owner)->create();
        $transaction = Transaction::factory()->for($raffle)->amount(20)->create(['gateway' => 'manual', 'gateway_reference' => 'manual-7']);

        $this->asRole('finance')->post(route('platform.finance.refund', $transaction->id), ['reason' => ''])
            ->assertSessionHas('toast', ['danger', __('platform.raffles.flash.reason_required')]);
        $this->assertSame('approved', $transaction->fresh()->status);

        $this->post(route('platform.finance.refund', $transaction->id), ['reason' => 'Devolvido por PIX'])
            ->assertSessionHas('toast', ['success', __('platform.finance.flash.refunded')]);

        $this->assertSame('refunded', $transaction->fresh()->status);
        $this->assertSame(Raffle::STATUS_ACTIVE, $raffle->fresh()->status);
        $this->assertSame(20.0, app(PlatformFinance::class)->search([])['totals']['refunded']['amount']);

        $log = PlatformAuditLog::query()->latest('id')->firstOrFail();
        $this->assertSame('transaction.refunded_manually', $log->action);
        $this->assertSame('Devolvido por PIX', data_get($log->changes, 'after.reason'));

        $this->post(route('platform.finance.refund', $transaction->id), ['reason' => 'De novo'])
            ->assertSessionHas('toast', ['danger', __('platform.finance.flash.not_refundable')]);
        Http::assertNothingSent();
    }

    public function test_check_uses_the_saved_account_of_the_transaction_gateway_not_the_env(): void
    {
        PlatformGatewayAccount::factory()->inactive()->create(['credentials' => ['access_token' => 'APP_USR-SALVO', 'webhook_secret' => 'x']]);
        PlatformGatewayAccount::factory()->asaas()->create();
        $raffle = $this->awaitingRaffle();
        $transaction = Transaction::factory()->for($raffle)->pending()->create(['gateway' => Transaction::LEGACY_MERCADOPAGO_GATEWAY, 'gateway_reference' => '781']);
        $this->fakePayment('781', 'approved', $raffle, ReleaseFee::reference($raffle));

        $this->asRole()->post(route('platform.finance.check', $transaction->id))
            ->assertSessionHas('toast', ['success', __('platform.finance.flash.check_released')]);

        $this->assertSame(Raffle::STATUS_ACTIVE, $raffle->fresh()->status);
        $this->assertSame(1, Transaction::query()->count());
        Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer APP_USR-SALVO'));
        Http::assertNotSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer PLATFORM-TOKEN'));
    }

    public function test_check_does_not_release_when_the_payment_does_not_cover_the_fee(): void
    {
        $raffle = $this->awaitingRaffle(['total_numbers' => 1000, 'number_price' => 10]);
        $this->assertGreaterThan(1, ReleaseFee::amount($raffle));
        $transaction = Transaction::factory()->for($raffle)->pending()->create(['gateway_reference' => '782']);
        $this->fakePayment('782', 'approved', $raffle, amount: 0.5);

        $this->asRole()->post(route('platform.finance.check', $transaction->id))
            ->assertSessionHas('toast', ['danger', __('platform.finance.flash.check_approved_not_covering')]);

        $this->assertSame('approved', $transaction->fresh()->status);
        $this->assertSame(Raffle::STATUS_AWAITING_PAYMENT, $raffle->fresh()->status);
        $this->assertTrue(data_get(PlatformAuditLog::query()->latest('id')->first()->changes, 'after.not_covering'));
    }

    public function test_check_payment_missing_from_the_account_changes_nothing(): void
    {
        $raffle = $this->awaitingRaffle();
        $transaction = Transaction::factory()->for($raffle)->pending()->create(['gateway_reference' => '783']);
        Http::fake(['api.mercadopago.com/*' => Http::response(['message' => 'not found'], 404)]);

        $this->asRole()->post(route('platform.finance.check', $transaction->id))
            ->assertSessionHas('toast', ['danger', __('platform.finance.flash.check_not_found', ['gateway' => 'Mercado Pago'])]);
        $this->assertSame('pending', $transaction->fresh()->status);
        $this->assertSame(0, PlatformAuditLog::query()->count());
    }

    public function test_check_asaas_fee_uses_the_asaas_account_and_releases(): void
    {
        PlatformGatewayAccount::factory()->asaas()->inactive()->create(['credentials' => ['api_key' => '$aact_hmlg_CHAVE', 'webhook_token' => 'tok']]);
        $raffle = $this->awaitingRaffle();
        $transaction = Transaction::factory()->for($raffle)->pending()->create(['gateway' => 'asaas', 'gateway_reference' => 'pay_1']);
        Http::fake(['api-sandbox.asaas.com/v3/payments/pay_1' => Http::response($this->asaasPayment('pay_1', 'RECEIVED', $raffle))]);

        $html = $this->asRole()->get(route('platform.finance.show', $transaction->id))->getContent();
        $this->assertStringContainsString('Conferir no Asaas', $html);

        $this->post(route('platform.finance.check', $transaction->id))
            ->assertSessionHas('toast', ['success', __('platform.finance.flash.check_released')]);

        $fresh = $transaction->fresh();
        $this->assertSame('approved', $fresh->status);
        $this->assertSame('approved', $fresh->gateway_status);
        $this->assertSame(Raffle::STATUS_ACTIVE, $raffle->fresh()->status);
        $this->assertSame(1, Transaction::query()->count());
        $payload = json_decode($fresh->payload, true);
        $this->assertSame('pix', $payload['payment_method_id']);
        $this->assertSame(4.01, $payload['net_received_amount']);
        $this->assertArrayNotHasKey('customer', $payload);
        Http::assertSent(fn ($request) => $request->hasHeader('access_token', '$aact_hmlg_CHAVE'));
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'mercadopago'));
    }

    public function test_check_asaas_fee_without_connected_account_calls_nothing(): void
    {
        $raffle = $this->awaitingRaffle();
        $transaction = Transaction::factory()->for($raffle)->pending()->create(['gateway' => 'asaas', 'gateway_reference' => 'pay_2']);

        $this->asRole()->post(route('platform.finance.check', $transaction->id))
            ->assertSessionHas('toast', ['danger', __('platform.finance.flash.not_connected', ['gateway' => 'Asaas'])]);
        $this->assertSame('pending', $transaction->fresh()->status);
        Http::assertNothingSent();
    }

    public function test_check_asaas_does_not_accept_the_pure_raffle_id_reference(): void
    {
        PlatformGatewayAccount::factory()->asaas()->create();
        $raffle = $this->awaitingRaffle();
        $transaction = Transaction::factory()->for($raffle)->pending()->create(['gateway' => 'asaas', 'gateway_reference' => 'pay_3']);
        Http::fake(['api-sandbox.asaas.com/v3/payments/pay_3' => Http::response($this->asaasPayment('pay_3', 'RECEIVED', $raffle, ['externalReference' => (string) $raffle->id]))]);

        $this->asRole()->post(route('platform.finance.check', $transaction->id))
            ->assertSessionHas('toast', ['danger', __('platform.finance.flash.check_mismatch')]);
        $this->assertSame(Raffle::STATUS_AWAITING_PAYMENT, $raffle->fresh()->status);
    }

    public function test_refund_mercadopago_fee_refunds_on_the_api_and_is_audited(): void
    {
        $raffle = Raffle::factory()->for($this->owner)->create();
        $transaction = Transaction::factory()->for($raffle)->create(['gateway_reference' => '790']);
        $refunded = false;
        Http::fake(function (HttpRequest $request) use ($raffle, &$refunded) {
            if ($request->method() === 'POST' && str_ends_with($request->url(), '/v1/payments/790/refunds')) {
                $refunded = true;

                return Http::response(['id' => 1, 'status' => 'approved']);
            }

            return Http::response($this->mpPayment('790', $refunded ? 'refunded' : 'approved', $raffle->id, 'rl:'.$raffle->id));
        });

        $html = $this->asRole('finance')->get(route('platform.finance.show', $transaction->id))->getContent();
        $this->assertStringContainsString('Estornar no Mercado Pago', $html);

        $this->post(route('platform.finance.refund', $transaction->id), ['reason' => 'Pedido do dono'])
            ->assertSessionHas('toast', ['success', __('platform.finance.flash.refund_refunded', ['gateway' => 'Mercado Pago'])]);

        $fresh = $transaction->fresh();
        $this->assertSame('refunded', $fresh->status);
        $this->assertSame('refunded', $fresh->gateway_status);
        $this->assertSame('Pedido do dono', data_get(json_decode($fresh->payload, true), 'refund.reason'));
        $this->assertSame(Raffle::STATUS_ACTIVE, $raffle->fresh()->status);
        Http::assertSentCount(3);
        Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer PLATFORM-TOKEN'));

        $log = PlatformAuditLog::query()->latest('id')->firstOrFail();
        $this->assertSame('transaction.refunded', $log->action);
        $this->assertSame('mercadopago', data_get($log->changes, 'after.gateway'));

        $this->post(route('platform.finance.refund', $transaction->id), ['reason' => 'De novo'])
            ->assertSessionHas('toast', ['danger', __('platform.finance.flash.not_refundable')]);
        Http::assertSentCount(3);
    }

    public function test_refund_asaas_fee_refunds_with_the_asaas_account(): void
    {
        PlatformGatewayAccount::factory()->asaas()->create(['credentials' => ['api_key' => '$aact_hmlg_CHAVE', 'webhook_token' => 'tok']]);
        $raffle = Raffle::factory()->for($this->owner)->create();
        $transaction = Transaction::factory()->for($raffle)->create(['gateway' => 'asaas', 'gateway_reference' => 'pay_5']);
        $refunded = false;
        Http::fake(function (HttpRequest $request) use ($raffle, &$refunded) {
            if ($request->method() === 'POST' && str_ends_with($request->url(), '/v3/payments/pay_5/refund')) {
                $refunded = true;

                return Http::response(['id' => 'pay_5', 'status' => 'REFUND_REQUESTED']);
            }

            return Http::response($this->asaasPayment('pay_5', $refunded ? 'REFUNDED' : 'RECEIVED', $raffle));
        });

        $this->asRole('finance')->post(route('platform.finance.refund', $transaction->id), ['reason' => 'Pedido do dono'])
            ->assertSessionHas('toast', ['success', __('platform.finance.flash.refund_refunded', ['gateway' => 'Asaas'])]);

        $this->assertSame('refunded', $transaction->fresh()->status);
        Http::assertSent(fn ($request) => $request->method() === 'POST' && $request->hasHeader('access_token', '$aact_hmlg_CHAVE'));
        $this->assertSame((float) max(ReleaseFee::amount($raffle), 5), app(PlatformFinance::class)->search([])['totals']['refunded']['amount']);
    }

    public function test_refund_already_refunded_on_the_gateway_only_records_it(): void
    {
        $raffle = Raffle::factory()->for($this->owner)->create();
        $transaction = Transaction::factory()->for($raffle)->create(['gateway_reference' => '791']);
        $this->fakePayment('791', 'refunded', $raffle->id);

        $this->asRole()->post(route('platform.finance.refund', $transaction->id), ['reason' => 'Estornado no painel'])
            ->assertSessionHas('toast', ['success', __('platform.finance.flash.refund_already_refunded', ['gateway' => 'Mercado Pago'])]);

        $this->assertSame('refunded', $transaction->fresh()->status);
        Http::assertNotSent(fn ($request) => $request->method() === 'POST');
        $this->assertTrue(data_get(PlatformAuditLog::query()->latest('id')->first()->changes, 'after.already_refunded'));
    }

    public function test_refund_api_failure_or_refusal_changes_nothing(): void
    {
        $raffle = Raffle::factory()->for($this->owner)->create();
        $transaction = Transaction::factory()->for($raffle)->create(['gateway_reference' => '792']);

        Http::fake(['api.mercadopago.com/*' => Http::response(['message' => 'error'], 500)]);
        $this->asRole()->post(route('platform.finance.refund', $transaction->id), ['reason' => 'Pedido do dono'])
            ->assertSessionHas('toast', ['danger', __('platform.finance.flash.refund_unavailable', ['gateway' => 'Mercado Pago'])]);
        $this->assertSame('approved', $transaction->fresh()->status);
        $this->assertSame(0, PlatformAuditLog::query()->count());
    }

    public function test_refund_payment_of_other_raffle_is_not_refunded(): void
    {
        $raffle = Raffle::factory()->for($this->owner)->create();
        $transaction = Transaction::factory()->for($raffle)->create(['gateway_reference' => '793']);
        $this->fakePayment('793', 'approved', $raffle->id + 999);

        $this->asRole()->post(route('platform.finance.refund', $transaction->id), ['reason' => 'Pedido do dono'])
            ->assertSessionHas('toast', ['danger', __('platform.finance.flash.refund_mismatch', ['gateway' => 'Mercado Pago'])]);
        $this->assertSame('approved', $transaction->fresh()->status);
        Http::assertNotSent(fn ($request) => $request->method() === 'POST');
    }

    public function test_gateway_filter_lists_registry_gateways_and_labels(): void
    {
        $raffle = Raffle::factory()->for($this->owner)->create(['title' => 'Rifa da Moto']);
        $mp = Transaction::factory()->for($raffle)->create(['gateway' => Transaction::LEGACY_MERCADOPAGO_GATEWAY, 'gateway_reference' => '800']);
        $asaas = Transaction::factory()->for($raffle)->create(['gateway' => 'asaas', 'gateway_reference' => 'pay_800']);

        $finance = app(PlatformFinance::class);
        $this->assertSame([$asaas->id], $finance->search(['gateway' => 'asaas'])['items']->pluck('id')->all());
        $this->assertSame([$mp->id], $finance->search(['gateway' => 'mercadopago'])['items']->pluck('id')->all());
        $this->assertSame('', $finance->filters(['gateway' => 'MP'])['gateway']);

        $html = $this->asRole('finance')->get(route('platform.finance.index'))->getContent();
        $this->assertStringContainsString('<option value="asaas"', $html);
        $this->assertStringContainsString('>Asaas<span', $html);
    }

    public function test_csv_export_has_translated_header_and_filtered_rows(): void
    {
        $raffle = Raffle::factory()->for($this->owner)->create(['title' => '=HYPERLINK("x")']);
        $approved = Transaction::factory()->for($raffle)->amount(12.5)->create(['gateway_reference' => '321']);
        Transaction::factory()->for($raffle)->amount(3)->pending()->create(['gateway_reference' => '322']);

        $response = $this->asRole('finance')->get(route('platform.finance.export', ['status' => 'approved']));
        $response->assertOk();
        $this->assertStringContainsString('text/csv', (string) $response->headers->get('Content-Type'));
        $this->assertStringContainsString('financeiro-', (string) $response->headers->get('Content-Disposition'));

        $lines = array_values(array_filter(explode("\n", ltrim($response->streamedContent(), "\xEF\xBB\xBF"))));
        $this->assertCount(2, $lines);
        $this->assertSame('ID,Data,"Status no gateway",Situação,Gateway,"Id no gateway","ID da rifa",Rifa,"ID do dono",Dono,Valor,Moeda', $lines[0]);

        $row = str_getcsv($lines[1]);
        $this->assertSame((string) $approved->id, $row[0]);
        $this->assertSame('approved', $row[2]);
        $this->assertSame('Aprovada', $row[3]);
        $this->assertSame('321', $row[5]);
        $this->assertSame("'=HYPERLINK(\"x\")", $row[7]);
        $this->assertSame('Maria Souza', $row[9]);
        $this->assertSame('12.50', $row[10]);
        $this->assertSame('BRL', $row[11]);

        $this->assertSame('finance.exported', PlatformAuditLog::query()->latest('id')->first()->action);
    }

    public function test_menu_shows_finance_only_for_roles_with_access(): void
    {
        $this->asRole('finance')->get(route('platform.dashboard'))->assertSee(route('platform.finance.index'), false);
        $this->asRole('support')->get(route('platform.dashboard'))->assertDontSee(route('platform.finance.index'), false);
    }
}
