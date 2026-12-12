<?php

namespace Tests\Feature\Platform;

use App\Models\Customer;
use App\Models\NumberPayment;
use App\Models\PlatformAdmin;
use App\Models\PlatformAuditLog;
use App\Models\Raffle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Pagamentos de números na gestão: lista global com chips e filtros, fila "Precisa de atenção" (mais antiga primeiro),
 * sincronizar agora (Http::fake: aprova/expira, auditado), marcar ocorrência como resolvida (auditado) e Gates.
 */
class PlatformPaymentsTest extends TestCase
{
    use RefreshDatabase;

    private Customer $owner;

    private Customer $buyer;

    private Raffle $raffle;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();

        $this->owner = Customer::factory()->withMercadoPago()->create(['name' => 'Maria Souza', 'email' => 'maria@gmail.com']);
        $this->buyer = Customer::factory()->create(['name' => 'Ana Compradora', 'email' => 'ana.compradora@exemplo.com']);
        $this->raffle = Raffle::factory()
            ->withNumbers([3, 7], Raffle::RESERVED, $this->buyer->id)
            ->create(['customer_id' => $this->owner->id, 'title' => 'Rifa da Moto', 'number_price' => 10, 'total_numbers' => 100, 'share_code' => 'moto']);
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

    private function payment(array $attributes = []): NumberPayment
    {
        return NumberPayment::factory()->pending()->create($attributes + [
            'raffle_id' => $this->raffle->id,
            'customer_id' => $this->buyer->id,
            'numbers' => [3, 7],
            'amount' => 20,
            'gateway_payment_id' => '555',
        ]);
    }

    private function fakeMercadoPago(NumberPayment $payment, string $status, ?string $detail = null): void
    {
        Http::fake(['api.mercadopago.com/v1/payments/555' => Http::response([
            'id' => 555,
            'status' => $status,
            'status_detail' => $detail ?? $status,
            'external_reference' => 'np:'.$payment->id,
            'transaction_amount' => 20,
            'currency_id' => 'BRL',
            'collector_id' => 123,
        ])]);
    }

    public function test_guest_gets_404_and_support_gets_403_on_every_payment_route(): void
    {
        $payment = $this->payment(['issue' => NumberPayment::ISSUE_DUPLICATE]);

        $this->get(route('platform.payments.index'))->assertNotFound();

        $this->asRole('support');
        $this->get(route('platform.payments.index'))->assertForbidden();
        $this->get(route('platform.payments.show', $payment->id))->assertForbidden();
        $this->post(route('platform.payments.sync', $payment->id))->assertForbidden();
        $this->post(route('platform.payments.resolve', $payment->id), ['reason' => 'Teste'])->assertForbidden();

        $this->assertNull($payment->fresh()->issue_resolved_at);
        $this->assertSame(0, PlatformAuditLog::query()->count());
    }

    public function test_finance_sees_the_list_with_masked_personal_data_and_no_index_header(): void
    {
        $payment = $this->payment();

        $this->asRole('finance')
            ->get(route('platform.payments.index'))
            ->assertOk()
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive, nosnippet')
            ->assertSee(route('platform.payments.show', $payment->id), false)
            ->assertSee('Rifa da Moto')
            ->assertSee('Ana Compradora')
            ->assertSee('an***@exemplo.com')
            ->assertSee('ma***@gmail.com')
            ->assertDontSee('ana.compradora@exemplo.com')
            ->assertDontSee('maria@gmail.com')
            ->assertDontSee('OWNER-TOKEN');
    }

    public function test_status_chips_and_filters_narrow_the_list(): void
    {
        $other = Raffle::factory()->create(['title' => 'Rifa do Celular']);
        $pending = $this->payment();
        $approved = NumberPayment::factory()->approved()->create(['raffle_id' => $other->id, 'method' => NumberPayment::METHOD_CHECKOUT_PRO]);
        $expired = NumberPayment::factory()->create(['raffle_id' => $this->raffle->id, 'status' => NumberPayment::STATUS_EXPIRED, 'created_at' => now()->subDays(40)]);
        $refunded = NumberPayment::factory()->refunded()->create(['raffle_id' => $other->id]);

        $this->asRole();
        $see = fn (array $query) => $this->get(route('platform.payments.index', $query))->assertOk();

        $see(['status' => 'pending'])->assertSee('#'.$pending->id)->assertDontSee('#'.$approved->id)->assertDontSee('#'.$expired->id);
        $see(['status' => 'approved'])->assertSee('#'.$approved->id)->assertDontSee('#'.$pending->id);
        $see(['status' => 'expired'])->assertSee('#'.$expired->id)->assertDontSee('#'.$pending->id);
        $see(['status' => 'refunded'])->assertSee('#'.$refunded->id)->assertDontSee('#'.$approved->id);
        $see(['method' => 'checkout_pro'])->assertSee('#'.$approved->id)->assertDontSee('#'.$pending->id);
        $see(['owner' => $this->owner->id])->assertSee('#'.$pending->id)->assertSee('#'.$expired->id)->assertDontSee('#'.$approved->id)->assertSee('Dono: Maria Souza');
        $see(['raffle' => $other->id])->assertSee('#'.$approved->id)->assertSee('#'.$refunded->id)->assertDontSee('#'.$pending->id);
        $see(['from' => now()->subDays(41)->format('Y-m-d'), 'to' => now()->subDays(39)->format('Y-m-d')])->assertSee('#'.$expired->id)->assertDontSee('#'.$pending->id);
        $see(['q' => 'Celular'])->assertSee('#'.$approved->id)->assertDontSee('#'.$pending->id);
        $see(['q' => 'ana.compradora'])->assertSee('#'.$pending->id)->assertDontSee('#'.$approved->id);
    }

    public function test_attention_queue_lists_open_issues_oldest_first_with_the_admin_explanation(): void
    {
        $newer = $this->payment(['gateway_payment_id' => '801', 'status' => NumberPayment::STATUS_APPROVED, 'issue' => NumberPayment::ISSUE_DUPLICATE, 'issue_numbers' => [3, 7], 'created_at' => now()->subDay()]);
        $older = $this->payment(['gateway_payment_id' => '802', 'status' => NumberPayment::STATUS_APPROVED, 'issue' => NumberPayment::ISSUE_RAFFLE_CLOSED, 'issue_numbers' => [3], 'created_at' => now()->subDays(5)]);
        $resolved = $this->payment(['gateway_payment_id' => '803', 'issue' => NumberPayment::ISSUE_CHARGEBACK, 'issue_resolved_at' => now()]);
        $fine = $this->payment(['gateway_payment_id' => '804']);

        $response = $this->asRole()->get(route('platform.payments.index', ['issue' => 'open']))->assertOk();

        $response->assertSee('Pago em dobro')
            ->assertSee('Pago com a rifa já encerrada')
            ->assertSee(__('platform.payments.queue_note'))
            ->assertDontSee('#'.$resolved->id.'<', false)
            ->assertDontSee('#'.$fine->id.'<', false);
        $response->assertSeeInOrder(['#'.$older->id.'<', '#'.$newer->id.'<'], false);
    }

    public function test_stale_review_alias_shows_only_old_checkout_pro_under_review(): void
    {
        $stale = $this->payment(['gateway_payment_id' => '901', 'method' => NumberPayment::METHOD_CHECKOUT_PRO, 'gateway_status' => 'in_process', 'created_at' => now()->subDays(10)]);
        $recent = $this->payment(['gateway_payment_id' => '902', 'method' => NumberPayment::METHOD_CHECKOUT_PRO, 'gateway_status' => 'in_process', 'created_at' => now()->subDay()]);

        $this->asRole()
            ->get(route('platform.payments.index', ['review' => 'stale', 'days' => 7]))
            ->assertOk()
            ->assertSee('#'.$stale->id.'<', false)
            ->assertDontSee('#'.$recent->id.'<', false);
    }

    public function test_detail_shows_full_buyer_data_and_the_issue_explanation(): void
    {
        $payment = $this->payment(['status' => NumberPayment::STATUS_APPROVED, 'issue' => NumberPayment::ISSUE_DUPLICATE, 'issue_numbers' => [3, 7]]);

        $this->asRole('finance')
            ->get(route('platform.payments.show', $payment->id))
            ->assertOk()
            ->assertSee('ana.compradora@exemplo.com')
            ->assertSee('Pago em dobro')
            ->assertSee(route('platform.payments.resolve', $payment->id), false)
            ->assertDontSee(route('platform.payments.sync', $payment->id), false)
            ->assertDontSee('OWNER-TOKEN');
    }

    public function test_sync_now_approves_the_payment_and_is_audited(): void
    {
        $payment = $this->payment();
        $this->fakeMercadoPago($payment, 'approved', 'accredited');

        $this->asRole('finance')
            ->post(route('platform.payments.sync', $payment->id))
            ->assertRedirect(route('platform.payments.show', $payment->id))
            ->assertSessionHas('toast', ['success', __('platform.payments.flash.sync_approved')]);

        $this->assertSame(NumberPayment::STATUS_APPROVED, $payment->fresh()->status);
        $this->assertSame(Raffle::UNAVAILABLE, $this->raffle->takenNumbers()->where('number', 3)->value('situation'));

        $log = PlatformAuditLog::query()->where('action', 'number_payment.synced')->sole();
        $this->assertSame($payment->id, $log->subject_id);
        $this->assertSame('pending', data_get($log->changes, 'before.status'));
        $this->assertSame('approved', data_get($log->changes, 'after.status'));
    }

    public function test_sync_now_expires_a_pix_cancelled_at_the_gateway(): void
    {
        $payment = $this->payment(['expires_at' => now()->subHour()]);
        $this->fakeMercadoPago($payment, 'cancelled', 'expired');

        $this->asRole()
            ->post(route('platform.payments.sync', $payment->id))
            ->assertSessionHas('toast', ['success', __('platform.payments.flash.sync_updated', ['status' => __('admin.status.expired')])]);

        $this->assertSame(NumberPayment::STATUS_EXPIRED, $payment->fresh()->status);
        $this->assertSame('expired', data_get(PlatformAuditLog::query()->sole()->changes, 'after.status'));
    }

    public function test_sync_refuses_an_approved_payment_without_calling_the_gateway(): void
    {
        $payment = $this->payment(['status' => NumberPayment::STATUS_APPROVED]);

        $this->asRole()
            ->post(route('platform.payments.sync', $payment->id))
            ->assertSessionHas('toast', ['danger', __('platform.payments.flash.sync_not_checkable')]);

        Http::assertNothingSent();
        $this->assertSame(0, PlatformAuditLog::query()->count());
    }

    public function test_resolving_an_issue_requires_a_reason_and_writes_the_audit_log(): void
    {
        $payment = $this->payment(['status' => NumberPayment::STATUS_APPROVED, 'issue' => NumberPayment::ISSUE_DUPLICATE, 'issue_numbers' => [3, 7]]);
        $this->asRole('finance');

        $this->post(route('platform.payments.resolve', $payment->id), ['reason' => ''])
            ->assertSessionHas('toast', ['danger', __('platform.raffles.flash.reason_required')]);
        $this->assertNull($payment->fresh()->issue_resolved_at);

        $this->post(route('platform.payments.resolve', $payment->id), ['reason' => 'Dono estornou no Mercado Pago'])
            ->assertRedirect(route('platform.payments.show', $payment->id))
            ->assertSessionHas('toast', ['success', __('platform.payments.flash.resolved')]);

        $payment->refresh();
        $this->assertNotNull($payment->issue_resolved_at);
        $this->assertNull($payment->issue_resolved_by);
        $this->assertSame(NumberPayment::ISSUE_DUPLICATE, $payment->issue);

        $log = PlatformAuditLog::query()->where('action', 'number_payment.issue_resolved')->sole();
        $this->assertSame($payment->id, $log->subject_id);
        $this->assertSame('Dono estornou no Mercado Pago', data_get($log->changes, 'after.reason'));

        // Já resolvida: nada muda e nada é auditado de novo
        $this->post(route('platform.payments.resolve', $payment->id), ['reason' => 'De novo'])
            ->assertSessionHas('toast', ['danger', __('platform.payments.flash.not_open')]);
        $this->assertSame(1, PlatformAuditLog::query()->count());

        $this->get(route('platform.payments.index', ['status' => 'issue']))->assertSee(__('platform.payments.empty.queue_title'));
    }
}
