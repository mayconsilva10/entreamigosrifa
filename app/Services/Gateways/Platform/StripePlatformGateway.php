<?php

namespace App\Services\Gateways\Platform;

use App\Models\PlatformGatewayAccount;
use App\Models\PlatformSetting;
use App\Models\Raffle;
use App\Services\Gateways\CheckoutLink;
use App\Services\Gateways\GatewayPayment;
use App\Services\Gateways\GatewayPaymentStatus;
use App\Services\Gateways\PixCharge;
use App\Services\Gateways\StripeApi;
use App\Services\Gateways\StripePaymentIntents;
use App\Services\ReleaseFee;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Stripe da plataforma (taxa de liberação), via HTTP sem SDK, com a chave secreta e o segredo do webhook da conta salva.
 *
 * Pix: PaymentIntent (payment_method_types pix) confirmado no servidor, QR em next_action.pix_display_qr_code. Cartão:
 * Checkout Session (mode=payment). Os dois levam metadata.reference = "rl:{raffle_id}" no PaymentIntent, que é o
 * pagamento consultado (GatewayPayment.id = pi_...). Valores em centavos de BRL; o Stripe cobra a partir de R$ 0,50.
 */
class StripePlatformGateway implements PlatformGateway
{
    public const KEY = 'stripe';

    /** Menor cobrança do Stripe em BRL. */
    public const MIN_CHARGE_VALUE = StripePaymentIntents::MIN_CHARGE_VALUE;

    /** Eventos que avisam de mudança no pagamento (o status vem sempre da API). */
    public const WEBHOOK_EVENTS = StripePaymentIntents::WEBHOOK_EVENTS;

    /** Tolerância do carimbo de tempo do Stripe-Signature (contra reenvio de notificação antiga). */
    public const SIGNATURE_TOLERANCE_SECONDS = StripePaymentIntents::SIGNATURE_TOLERANCE_SECONDS;

    /** Validade do Pix (o QR expira e o PaymentIntent deixa de aceitar pagamento). */
    private const PIX_EXPIRES_SECONDS = 3600;

    private StripeApi $api;

    private StripePaymentIntents $intents;

    public function __construct(string $secretKey = '', private string $webhookSecret = '')
    {
        $this->api = new StripeApi($secretKey);
        $this->intents = new StripePaymentIntents($this->api, 'Stripe (plataforma)');
    }

    /** Chave secreta e segredo do webhook da conta salva (credentials secret_key e webhook_secret); sem conta = sem configuração. */
    public static function fromAccount(?PlatformGatewayAccount $account): self
    {
        return new self((string) $account?->credential('secret_key'), (string) $account?->credential('webhook_secret'));
    }

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'Stripe';
    }

    public function isConfigured(): bool
    {
        return $this->api->configured();
    }

    public function supportsCheckout(): bool
    {
        return true;
    }

    public function minimumAmount(): float
    {
        return self::MIN_CHARGE_VALUE;
    }

    /** O Pix do Stripe não pede documento do pagador. */
    public function requiresPayerDocument(Raffle $raffle): bool
    {
        return false;
    }

    /**
     * Reaproveita o Pix pendente da rifa com o mesmo valor e ainda válido; os outros pendentes (valor diferente ou quase
     * vencidos) são cancelados antes de criar um novo, para o dono nunca ter dois Pix válidos. A Idempotency-Key leva os
     * PaymentIntents já vistos: se a busca (que demora a indexar) ainda não mostra o Pix recém-criado, o Stripe devolve
     * o mesmo em vez de criar outro.
     */
    public function createReleasePix(Raffle $raffle, float $amount, ?string $payerDocument = null): ?PixCharge
    {
        $amount = round($amount, 2);

        if (! $this->isConfigured() || $amount < self::MIN_CHARGE_VALUE) {
            return null;
        }

        $intent = $this->intents->pixIntent(
            ReleaseFee::reference($raffle),
            StripePaymentIntents::cents($amount),
            self::PIX_EXPIRES_SECONDS,
            Str::limit('Liberação da rifa '.$raffle->title, 250, ''),
            ['type' => 'pix'],
            'rl-pix-',
        );

        return $intent !== null ? $this->intents->pixCharge($intent) : null;
    }

    /**
     * Checkout Session (cartão) no valor total. O retorno volta para $backUrl com payment_id={CHECKOUT_SESSION_ID}
     * (fetchPayment resolve a sessão no PaymentIntent); cancelar também volta para $backUrl.
     */
    public function createReleaseCheckout(Raffle $raffle, float $amount, string $backUrl): ?CheckoutLink
    {
        $amount = round($amount, 2);

        if (! $this->isConfigured() || $amount < self::MIN_CHARGE_VALUE) {
            return null;
        }

        $reference = ReleaseFee::reference($raffle);
        $description = Str::limit('Liberação da rifa '.$raffle->title, 250, '');
        $separator = str_contains($backUrl, '?') ? '&' : '?';

        $data = $this->api->send('POST', '/checkout/sessions', [
            'mode' => 'payment',
            'payment_method_types' => ['card'],
            'line_items' => [[
                'quantity' => 1,
                'price_data' => [
                    'currency' => strtolower(PlatformSetting::FEE_CURRENCY),
                    'unit_amount' => StripePaymentIntents::cents($amount),
                    'product_data' => ['name' => $description],
                ],
            ]],
            'success_url' => $backUrl.$separator.'payment_id={CHECKOUT_SESSION_ID}',
            'cancel_url' => $backUrl,
            'metadata' => ['reference' => $reference],
            'payment_intent_data' => [
                'description' => $description,
                'metadata' => ['reference' => $reference],
            ],
        ]);

        $url = (string) data_get($data, 'url', '');

        return $url !== '' ? new CheckoutLink(id: isset($data['id']) ? (string) $data['id'] : null, url: $url) : null;
    }

    /**
     * PaymentIntent (pi_...) com a última cobrança expandida, para enxergar estorno e disputa. Aceita também o id da
     * Checkout Session (cs_..., retorno do cartão): consulta a sessão e segue para o PaymentIntent dela.
     */
    public function fetchPayment(string $gatewayPaymentId): ?GatewayPayment
    {
        $data = $this->intents->fetch($gatewayPaymentId);

        return $data !== null ? self::toPayment($data) : null;
    }

    /** Só a referência "rl:{id}" (busca por metadata); cada PaymentIntent pago é reconsultado para ver estorno e disputa. */
    public function findApprovedByReference(Raffle $raffle): ?GatewayPayment
    {
        $intents = $this->intents->search(ReleaseFee::reference($raffle));

        foreach ($intents ?? [] as $intent) {
            if (($intent['status'] ?? null) !== 'succeeded') {
                continue;
            }

            $payment = $this->fetchPayment((string) $intent['id']);

            if ($payment === null) {
                if ($this->lastCallFailed()) {
                    return null;
                }

                continue;
            }

            if (ReleaseFee::isPaidBy($raffle, $payment)) {
                return $payment;
            }
        }

        return null;
    }

    /**
     * POST /refunds do PaymentIntent inteiro (Idempotency-Key por pagamento: nunca estorna duas vezes) e reconsulta. Um
     * estorno aceito (succeeded ou pending) já conta como estornado, mesmo que a cobrança ainda não reflita.
     */
    public function refund(string $gatewayPaymentId): ?GatewayPayment
    {
        $refund = $this->api->send('POST', '/refunds', ['payment_intent' => $gatewayPaymentId], 'refund-'.$gatewayPaymentId);

        if ($refund === null) {
            return null;
        }

        $payment = $this->fetchPayment($gatewayPaymentId);

        if ($payment === null || $payment->status->reversesApproval() || ! in_array($refund['status'] ?? null, ['succeeded', 'pending'], true)) {
            return $payment;
        }

        return new GatewayPayment(
            id: $payment->id,
            status: GatewayPaymentStatus::Refunded,
            rawStatus: 'refunded',
            statusDetail: (string) $refund['status'],
            externalReference: $payment->externalReference,
            amount: $payment->amount,
            currency: $payment->currency,
            collectorId: $payment->collectorId,
            raw: $payment->raw,
        );
    }

    /**
     * Exige o Stripe-Signature válido (HMAC-SHA256 de "t.corpo" com o segredo do webhook, até 5 minutos de diferença).
     * Eventos de PaymentIntent trazem o id no objeto; de cobrança e disputa, em payment_intent.
     */
    public function parseWebhook(Request $request): ?string
    {
        return StripePaymentIntents::paymentIntentIdFromWebhook($request, $this->webhookSecret, 'Assinatura do webhook do Stripe (plataforma) inválida');
    }

    public function lastCallFailed(): bool
    {
        $status = $this->api->lastStatus();

        return $status !== null && ($status < 200 || $status >= 300) && ! $this->api->lastCallWasNotFound();
    }

    /** Chave secreta obrigatória; o segredo do webhook (whsec_..., painel do Stripe) é opcional, mas sem ele o webhook é recusado. */
    public static function credentialFields(): array
    {
        return ['secret_key' => true, 'webhook_secret' => false];
    }

    /** O endpoint e o segredo do webhook são criados no painel do Stripe. */
    public static function managesWebhook(): bool
    {
        return false;
    }

    /** Conta dona da chave (GET /account). */
    public function verifyAccount(): ?string
    {
        if (! $this->isConfigured()) {
            return null;
        }

        $accountId = (string) data_get($this->api->send('GET', '/account'), 'id', '');

        return $accountId !== '' ? $accountId : null;
    }

    public function configureWebhook(array $known): array
    {
        return [];
    }

    public function removeWebhook(array $credentials): void {}

    /**
     * PaymentIntent do Stripe no formato comum. Pago com estorno (total ou parcial) = estornado; com disputa = contestado.
     *
     * @param  array<string, mixed>  $data
     */
    public static function toPayment(array $data): GatewayPayment
    {
        return StripePaymentIntents::toPayment($data);
    }
}
