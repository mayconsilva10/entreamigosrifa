<?php

namespace App\Http\Controllers\Website;

use App\Models\Customer;
use App\Models\NumberPayment;
use App\Models\PlatformSetting;
use App\Models\Raffle;
use App\Services\Gateways\GatewayPaymentStatus;
use App\Services\Gateways\PaymentGateway;
use App\Services\Gateways\PaymentGateways;
use App\Services\Gateways\StripeGateway;
use App\Services\MercadoPago;
use App\Services\NumberPaymentSync;
use App\Support\Cpf;
use App\Support\LegacyView;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Pagamento dos números pelo colaborador, direto na conta do dono da rifa, no gateway ativo dele (PaymentGateways).
 *
 * Pix: QR Code na própria página + consulta do status (polling); a baixa chega pelo webhook do dono.
 * Checkout Pro: cartão/saldo (só gateways com link de pagamento), com retorno em /checkoutFinish e o mesmo webhook.
 * /checkoutFinish também recebe o "Já paguei" do Pix: mostra o último pagamento do comprador (qualquer método).
 * Um pagamento vivo por comprador e rifa: ao gerar outro, o anterior é cancelado no gateway em que foi criado.
 */
class CheckoutController extends SiteController
{
    /** Validade do Checkout Pro (a preferência expira junto). */
    private const CHECKOUT_PRO_HOURS = 24;

    /** Duração máxima do lock por comprador e rifa (criação da cobrança no gateway). */
    private const LOCK_SECONDS = 30;

    /** Intervalo da atualização automática da página de finalização enquanto o pagamento aguarda confirmação. */
    private const FINISH_REFRESH_SECONDS = 8;

    /** Validade mínima do Pix exigida pelo Mercado Pago (minutos). */
    private const PIX_MIN_MINUTES = 30;

    /**
     * Gera (ou reaproveita) o Pix dos números reservados pelo colaborador. Gateways que exigem documento (Asaas)
     * recebem o CPF em "document"; sem ele, 422 com code document_required|document_invalid para a página pedir.
     */
    public function pix(Request $request, string $shareCode, NumberPaymentSync $sync, PaymentGateways $gateways): JsonResponse
    {
        $visitor = $this->visitor();
        $raffle = $this->payableRaffle($shareCode);
        $gateway = $gateways->forRaffle($raffle);

        if (! $raffle || ! $gateway) {
            return response()->json(['message' => __('raffle.not_found')], 404);
        }

        // Fora do lock: a consulta pode encerrar o pagamento e liberar a reserva (que usa o mesmo lock)
        if ($this->checkoutProInReview($raffle, $visitor, $sync)) {
            return response()->json(['message' => __('raffle.pix_blocked_in_review'), 'code' => 'checkout_in_review'], 409);
        }

        try {
            return $this->buyerLock($raffle, $visitor->id)->block(
                $this->lockWaitSeconds(),
                fn () => $this->createPix($raffle, $visitor, $gateway, $sync, (string) $request->input('document', '')),
            );
        } catch (LockTimeoutException) {
            return response()->json(['message' => __('raffle.payment_in_progress')], 409);
        }
    }

    /** Status do Pix para a página (polling): consulta a API no máximo a cada poucos segundos. */
    public function pixStatus(string $shareCode, int $paymentId, NumberPaymentSync $sync): JsonResponse
    {
        $visitor = $this->visitor();
        $payment = NumberPayment::query()
            ->whereKey($paymentId)
            ->where('customer_id', $visitor->id)
            ->whereHas('raffle', fn ($raffle) => $raffle->where('share_code', $shareCode))
            ->firstOrFail();

        $payment = $sync->syncIfStale($payment);
        $mine = $payment->raffle->numbersOfCustomer($visitor->id);

        return response()->json([
            'status' => $payment->status,
            'expires_at' => $payment->expires_at?->toIso8601String(),
            'issue' => $payment->issue,
            'issue_numbers' => $payment->issue_numbers ?? [],
            'issue_message' => $this->issueMessage($payment->raffle, $payment),
            'confirmed' => $this->confirmedNumbers($payment, $mine['paid']),
            'paid' => $mine['paid'],
            'reserved' => $mine['reserved'],
        ]);
    }

    /**
     * Checkout Pro (cartão, saldo) na conta do dono, quando o gateway ativo tem link de pagamento.
     * Reaproveita o link pendente com os mesmos números e valor; senão substitui o pagamento anterior.
     */
    public function mercadoPago(string $shareCode, NumberPaymentSync $sync, PaymentGateways $gateways): RedirectResponse
    {
        $raffle = $this->payableRaffle($shareCode);
        $visitor = $this->visitor();
        $gateway = $gateways->forRaffle($raffle);

        if (! $raffle || ! $gateway?->supportsCheckout()) {
            return redirect('/share/'.$shareCode);
        }

        try {
            return $this->buyerLock($raffle, $visitor->id)->block(
                $this->lockWaitSeconds(),
                fn () => $this->createCheckoutPro($raffle, $visitor, $gateway, $sync),
            );
        } catch (LockTimeoutException) {
            return redirect('/share/'.$shareCode);
        }
    }

    /** Retorno do Checkout Pro do dono da rifa e página de agradecimento. */
    public function finish(Request $request, string $shareCode, NumberPaymentSync $sync): RedirectResponse|string
    {
        $status = $request->query('status_sys');

        if ($status === 'mp_failure') {
            return redirect('/share/'.$shareCode.'?status=payment_failed');
        }

        if (in_array($status, ['mp_success', 'mp_pending'], true)) {
            $payment = NumberPayment::query()
                ->whereKey((int) $request->query('number_payment'))
                ->whereHas('raffle', fn ($raffle) => $raffle->where('share_code', $shareCode))
                ->first();

            // Confere na API do dono; o payment_id da query string só indica qual pagamento consultar
            if ($payment) {
                $hint = (string) $request->query('payment_id', '');
                $sync->sync($payment, $this->checkoutHint($payment, $hint));
            }

            return redirect('/checkoutFinish/'.$shareCode.'?type_payment=mp');
        }

        $raffle = Raffle::query()->where('share_code', $shareCode)->first();
        $result = $this->finishResult($raffle, $sync);

        return LegacyView::render('website/payments/finish_payment', [
            'shared' => e($shareCode),
            'state' => $result['state'],
            'icon' => $result['icon'],
            'title' => e($result['title']),
            'text' => e($result['text']),
            'numbers' => $result['numbers'],
            'raffle' => $raffle ? $this->raffleSummary($raffle) : '',
            'refresh' => $result['refresh'] ? '<meta http-equiv="refresh" content="'.self::FINISH_REFRESH_SECONDS.';url='.e($request->fullUrlWithQuery(['refreshed' => 1])).'">' : '',
            'motion' => $request->boolean('refreshed') ? 'rf-finish--still' : '',
            'celebrate' => $result['celebrate'] ? 'data-celebrate' : '',
            'refreshNote' => $result['refresh'] ? '<p class="rf-finish__note"><i class="bi bi-arrow-repeat" aria-hidden="true"></i> '.e(__('raffle.finish_auto_refresh')).'</p>' : '',
            'back' => e(__($result['retry'] ? 'raffle.finish_retry' : 'raffle.finish_back')),
            'viteAssets' => $this->viteTags(['resources/css/raffle.css', 'resources/js/finish.js']),
        ]);
    }

    /**
     * Resultado do último pagamento (Pix ou Checkout Pro) do colaborador logado nesta rifa, a partir do registro
     * local conferido na API do dono: confirmado, recebido com ocorrência, em análise, aguardando, expirado,
     * estornado ou recusado. Sem pagamento (ou sem login), só o agradecimento.
     *
     * @return array{state: string, icon: string, title: string, text: string, numbers: string, refresh: bool, retry: bool, celebrate: bool}
     */
    private function finishResult(?Raffle $raffle, NumberPaymentSync $sync): array
    {
        $visitor = $this->visitor();
        $payment = $raffle && $visitor ? NumberPayment::query()
            ->where('raffle_id', $raffle->id)
            ->where('customer_id', $visitor->id)
            ->where('status', '!=', NumberPayment::STATUS_SUPERSEDED)
            ->latest('id')
            ->first() : null;

        $result = ['numbers' => '', 'refresh' => false, 'retry' => false, 'celebrate' => false];

        if (! $payment) {
            return $result + ['state' => 'success', 'icon' => 'bi-heart-fill', 'title' => __('raffle.finish_thanks_title'), 'text' => __('raffle.finish_thanks_text')];
        }

        $payment = $sync->syncIfStale($payment);
        $inReview = $payment->isPending() && $payment->gatewayStatus()?->isOpen() === true
            && $payment->method === NumberPayment::METHOD_CHECKOUT_PRO;

        $result = match (true) {
            $payment->isApproved() && $payment->hasIssue() => ['state' => 'warning', 'icon' => 'bi-exclamation-circle-fill', 'title' => __('raffle.finish_received_title'), 'text' => (string) $this->issueMessage($raffle, $payment)] + $result,
            $payment->isApproved() => ['state' => 'success', 'icon' => 'bi-check-circle-fill', 'title' => __('raffle.finish_approved_title'), 'text' => __('raffle.finish_approved_text'), 'celebrate' => true] + $result,
            $inReview => ['state' => 'pending', 'icon' => 'bi-hourglass-split', 'title' => __('raffle.finish_review_title'), 'text' => __('raffle.finish_review_text'), 'refresh' => true] + $result,
            $payment->isPending() => ['state' => 'pending', 'icon' => 'bi-clock-history', 'title' => __('raffle.finish_waiting_title'), 'text' => __('raffle.finish_waiting_text'), 'refresh' => true] + $result,
            $payment->isRefunded() => ['state' => 'danger', 'icon' => 'bi-arrow-counterclockwise', 'title' => __('raffle.finish_refunded_title'), 'text' => __('raffle.finish_refunded_text')] + $result,
            $payment->status === NumberPayment::STATUS_EXPIRED => ['state' => 'danger', 'icon' => 'bi-clock', 'title' => __('raffle.finish_expired_title'), 'text' => __('raffle.finish_expired_text'), 'retry' => true] + $result,
            default => ['state' => 'danger', 'icon' => 'bi-x-circle-fill', 'title' => __('raffle.finish_failed_title'), 'text' => __('raffle.finish_failed_text'), 'retry' => true] + $result,
        };

        $confirmed = $this->confirmedNumbers($payment, $raffle->numbersOfCustomer($visitor->id)['paid']);
        if ($confirmed !== []) {
            $chips = implode('', array_map(
                fn (int $number, int $index) => '<li class="rf-finish__number" style="--i:'.$index.'">'.e($raffle->label($number)).'</li>',
                $confirmed,
                array_keys($confirmed),
            ));
            $result['numbers'] = '<div class="rf-finish__numbers"><p class="rf-label">'.e(__('raffle.finish_numbers_title')).'</p><ul>'.$chips.'</ul></div>';
        }

        return $result;
    }

    /**
     * Números deste pagamento que estão confirmados para o comprador (vazio enquanto não aprovado).
     *
     * @param  list<int>  $paid
     * @return list<int>
     */
    private function confirmedNumbers(NumberPayment $payment, array $paid): array
    {
        if (! $payment->isApproved()) {
            return [];
        }

        return array_values(array_intersect(array_map('intval', $payment->numbers), $paid));
    }

    /** Aviso ao colaborador quando o dinheiro chegou mas algo precisa ser resolvido pelo dono; null sem ocorrência. */
    private function issueMessage(Raffle $raffle, NumberPayment $payment): ?string
    {
        if (! $payment->hasIssue()) {
            return null;
        }

        $numbers = implode(', ', array_map(fn ($number) => $raffle->label((int) $number), $payment->issue_numbers ?? []));
        $key = 'raffle.payment_issue.'.$payment->issue;

        return __(trans()->has($key) ? $key : 'raffle.payment_issue.other', ['numbers' => $numbers]);
    }

    /** Executado com o lock do comprador nesta rifa: cliques repetidos esperam e reaproveitam o mesmo Pix. */
    private function createPix(Raffle $raffle, Customer $visitor, PaymentGateway $gateway, NumberPaymentSync $sync, string $document = ''): JsonResponse
    {
        $reserved = $raffle->numbersOfCustomer($visitor->id)['reserved'];
        if (! $reserved) {
            return response()->json(['message' => __('raffle.status_not_selected')], 422);
        }

        $existing = $this->pendingOf($raffle, $visitor, NumberPayment::METHOD_PIX);
        if ($existing?->isReusableFor($reserved, $this->amountFor($raffle, $reserved))) {
            return response()->json($this->pixPayload($raffle, $existing));
        }

        // CPF conferido antes de cancelar a cobrança anterior; só segue para o gateway, nunca é guardado nem logado
        $buyerDocument = null;
        if ($gateway->requiresBuyerDocument($visitor)) {
            $buyerDocument = Cpf::digits($document);
            if (! Cpf::isValid($buyerDocument)) {
                $code = $buyerDocument === '' ? 'document_required' : 'document_invalid';

                return response()->json(['message' => __('raffle.pix_'.$code), 'code' => $code], 422);
            }
        }

        // As cobranças anteriores deixam de valer; se uma já tinha sido paga, os números reservados mudam
        $sync->supersedePending($raffle->id, $visitor->id);
        $reserved = $raffle->numbersOfCustomer($visitor->id)['reserved'];
        if (! $reserved) {
            return response()->json(['message' => __('raffle.payment_already_confirmed')], 409);
        }

        $payment = NumberPayment::query()->create([
            'raffle_id' => $raffle->id,
            'customer_id' => $visitor->id,
            'method' => NumberPayment::METHOD_PIX,
            'gateway' => $gateway->key(),
            'gateway_collector_id' => $gateway->accountId(),
            'amount' => $this->amountFor($raffle, $reserved),
            'numbers' => $reserved,
            'expires_at' => $this->pixExpiresAt(),
        ]);

        $pix = $gateway->createPix($payment, $raffle, $visitor, $buyerDocument);

        // O QR Code não chegou ao colaborador, então este Pix não tem como ser pago
        if ($pix === null) {
            $payment->delete();
            $gateway->flagRejectedCredentials();

            return response()->json(['message' => __('raffle.pix_unavailable')], 502);
        }

        $payment->update([
            'gateway_payment_id' => $pix->id,
            'qr_code' => $pix->qrCode,
            'qr_code_base64' => $pix->qrCodeBase64,
            'expires_at' => $pix->expiresAt ?? $payment->expires_at,
        ]);

        return response()->json($this->pixPayload($raffle, $payment));
    }

    /**
     * Validade do Pix (PlatformSetting::pixReservationMinutes(), mínimo 30 exigido pelo Mercado Pago),
     * com 1 minuto de folga para o pedido chegar ao Mercado Pago ainda dentro do mínimo.
     */
    private function pixExpiresAt(): Carbon
    {
        return now()->addMinutes(max(self::PIX_MIN_MINUTES, PlatformSetting::pixReservationMinutes()) + 1);
    }

    /**
     * Checkout Pro do comprador nesta rifa ainda em análise no Mercado Pago (cartão, boleto): pode aprovar,
     * então um Pix agora seria cobrança em dobro. Consulta a API antes (no máximo a cada poucos segundos).
     */
    private function checkoutProInReview(Raffle $raffle, Customer $visitor, NumberPaymentSync $sync): bool
    {
        $payment = NumberPayment::query()
            ->where('raffle_id', $raffle->id)
            ->where('customer_id', $visitor->id)
            ->pending()
            ->where('method', NumberPayment::METHOD_CHECKOUT_PRO)
            ->gatewayStatusIn(GatewayPaymentStatus::openStatuses())
            ->latest('id')
            ->first();

        if (! $payment) {
            return false;
        }

        $payment = $sync->syncIfStale($payment);

        return $payment->isPending() && $payment->gatewayStatus()?->isOpen() === true;
    }

    /** Executado com o lock do comprador nesta rifa. */
    private function createCheckoutPro(Raffle $raffle, Customer $visitor, PaymentGateway $gateway, NumberPaymentSync $sync): RedirectResponse
    {
        $shareCode = $raffle->share_code;
        $reserved = $raffle->numbersOfCustomer($visitor->id)['reserved'];
        if (! $reserved) {
            return redirect('/share/'.$shareCode.'?status=not_selected_number');
        }

        $existing = $this->pendingOf($raffle, $visitor, NumberPayment::METHOD_CHECKOUT_PRO);
        if ($existing?->isReusableFor($reserved, $this->amountFor($raffle, $reserved))) {
            return redirect()->away($existing->checkout_url);
        }

        $sync->supersedePending($raffle->id, $visitor->id);
        $reserved = $raffle->numbersOfCustomer($visitor->id)['reserved'];
        if (! $reserved) {
            return redirect('/share/'.$shareCode);
        }

        $payment = NumberPayment::query()->create([
            'raffle_id' => $raffle->id,
            'customer_id' => $visitor->id,
            'method' => NumberPayment::METHOD_CHECKOUT_PRO,
            'gateway' => $gateway->key(),
            'gateway_collector_id' => $gateway->accountId(),
            'amount' => $this->amountFor($raffle, $reserved),
            'numbers' => $reserved,
            'expires_at' => now()->addHours(self::CHECKOUT_PRO_HOURS),
        ]);

        $checkout = $gateway->createCheckout($payment, $raffle);

        // Credencial recusada avisa o dono no painel; o colaborador só volta para a página
        if ($checkout === null) {
            $payment->delete();
            $gateway->flagRejectedCredentials();

            return redirect('/share/'.$shareCode.'?status=not_selected_number');
        }

        $payment->update(['gateway_reference_id' => $checkout->id, 'checkout_url' => $checkout->url]);

        return redirect()->away($checkout->url);
    }

    /**
     * Id devolvido no retorno do link de pagamento, só no formato do gateway do pagamento (Mercado Pago: número;
     * Stripe: Checkout Session cs_). É apenas uma dica de qual pagamento consultar: o status vem sempre da API.
     */
    private function checkoutHint(NumberPayment $payment, string $hint): ?string
    {
        return match (true) {
            ctype_digit($hint) => $hint,
            $payment->gateway === StripeGateway::KEY && preg_match('/^cs_[A-Za-z0-9_]{1,250}$/', $hint) === 1 => $hint,
            default => null,
        };
    }

    private function pendingOf(Raffle $raffle, Customer $visitor, string $method): ?NumberPayment
    {
        return NumberPayment::query()
            ->where('raffle_id', $raffle->id)
            ->where('customer_id', $visitor->id)
            ->pending()
            ->where('method', $method)
            ->latest('id')
            ->first();
    }

    /** @param  list<int>  $numbers */
    private function amountFor(Raffle $raffle, array $numbers): float
    {
        return round($raffle->number_price * count($numbers), 2);
    }

    /** Lock por comprador e rifa: dois cliques (ou Pix + Checkout Pro) nunca geram duas cobranças ao mesmo tempo. */
    private function buyerLock(Raffle $raffle, int $customerId): Lock
    {
        return Cache::lock(NumberPayment::buyerLockKey($raffle->id, $customerId), self::LOCK_SECONDS);
    }

    /** Quanto um clique repetido espera o anterior terminar antes de desistir (config rifa.checkout_lock_wait_seconds). */
    private function lockWaitSeconds(): int
    {
        return max(0, (int) config('rifa.checkout_lock_wait_seconds', 10));
    }

    /** Rifa em andamento e em reais (o Pix e o Checkout Pro do dono só cobram em BRL). */
    private function payableRaffle(string $shareCode): ?Raffle
    {
        $raffle = Raffle::query()->with('customer')->where('share_code', $shareCode)->where('status', Raffle::STATUS_ACTIVE)->first();

        return MercadoPago::isPayableRaffle($raffle) ? $raffle : null;
    }

    /**
     * @return array{id: int, status: string, qr_code: string, qr_code_base64: string, expires_at: ?string, numbers: list<int>, total_pay_label: string, status_url: string}
     */
    private function pixPayload(Raffle $raffle, NumberPayment $payment): array
    {
        return [
            'id' => $payment->id,
            'status' => $payment->status,
            'qr_code' => (string) $payment->qr_code,
            'qr_code_base64' => (string) $payment->qr_code_base64,
            'expires_at' => $payment->expires_at?->toIso8601String(),
            'numbers' => $payment->numbers,
            'total_pay_label' => $raffle->formatMoney($payment->amount),
            'status_url' => url('/checkout/'.$raffle->share_code.'/pix/'.$payment->id),
        ];
    }
}
