<?php

namespace App\Services\Gateways\Platform;

use App\Models\PlatformGatewayAccount;
use App\Models\PlatformSetting;
use App\Models\Raffle;
use App\Services\Gateways\CheckoutLink;
use App\Services\Gateways\GatewayPayment;
use App\Services\Gateways\GatewayPaymentStatus;
use App\Services\Gateways\InvalidWebhookSignatureException;
use App\Services\Gateways\PixCharge;
use App\Services\Gateways\StripeApi;
use App\Services\ReleaseFee;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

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
    public const MIN_CHARGE_VALUE = 0.50;

    /** Eventos que avisam de mudança no pagamento (o status vem sempre da API). */
    public const WEBHOOK_EVENTS = [
        'payment_intent.succeeded',
        'payment_intent.processing',
        'payment_intent.payment_failed',
        'payment_intent.canceled',
        'charge.refunded',
        'charge.dispute.created',
    ];

    /** Tolerância do carimbo de tempo do Stripe-Signature (contra reenvio de notificação antiga). */
    public const SIGNATURE_TOLERANCE_SECONDS = 300;

    /** Validade do Pix (o QR expira e o PaymentIntent deixa de aceitar pagamento). */
    private const PIX_EXPIRES_SECONDS = 3600;

    /** Um Pix pendente só é reaproveitado se ainda tiver pelo menos este tempo de validade. */
    private const PIX_REUSE_MARGIN_SECONDS = 120;

    private const SEARCH_LIMIT = 100;

    /** Maior imagem do QR aceita no download (a página mostra em base64). */
    private const QR_IMAGE_MAX_BYTES = 512000;

    private StripeApi $api;

    public function __construct(string $secretKey = '', private string $webhookSecret = '')
    {
        $this->api = new StripeApi($secretKey);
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

        $reference = ReleaseFee::reference($raffle);
        $cents = self::cents($amount);
        $existing = $this->searchByReference($reference);

        if ($existing === null) {
            return null;
        }

        $reusable = null;
        foreach ($existing as $intent) {
            if (($intent['status'] ?? null) !== 'requires_action' || data_get($intent, 'next_action.type') !== 'pix_display_qr_code') {
                continue;
            }

            $expiresAt = (int) data_get($intent, 'next_action.pix_display_qr_code.expires_at', 0);
            if ($reusable === null && (int) ($intent['amount'] ?? 0) === $cents
                && strtolower((string) ($intent['currency'] ?? '')) === 'brl'
                && $expiresAt > time() + self::PIX_REUSE_MARGIN_SECONDS) {
                $reusable = $intent;

                continue;
            }

            if ($this->api->send('POST', '/payment_intents/'.rawurlencode((string) $intent['id']).'/cancel') === null) {
                return null;
            }
        }

        $intent = $reusable ?? $this->createPixIntent($raffle, $reference, $cents, $existing);

        return $intent !== null ? $this->pixCharge($intent) : null;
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
                    'unit_amount' => self::cents($amount),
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
        $paymentIntentId = $gatewayPaymentId;

        if (str_starts_with($gatewayPaymentId, 'cs_')) {
            $session = $this->api->send('GET', '/checkout/sessions/'.rawurlencode($gatewayPaymentId));
            $paymentIntentId = data_get($session, 'payment_intent');
            $paymentIntentId = is_array($paymentIntentId) ? ($paymentIntentId['id'] ?? null) : $paymentIntentId;

            if (! is_string($paymentIntentId) || $paymentIntentId === '') {
                return null;
            }
        }

        $data = $this->api->send('GET', '/payment_intents/'.rawurlencode($paymentIntentId), ['expand' => ['latest_charge']]);

        return is_array($data) && isset($data['id']) ? self::toPayment($data) : null;
    }

    /** Só a referência "rl:{id}" (busca por metadata); cada PaymentIntent pago é reconsultado para ver estorno e disputa. */
    public function findApprovedByReference(Raffle $raffle): ?GatewayPayment
    {
        $intents = $this->searchByReference(ReleaseFee::reference($raffle));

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
        $payload = (string) $request->getContent();

        if (! StripeApi::hasValidSignature($payload, (string) $request->header('Stripe-Signature', ''), $this->webhookSecret, self::SIGNATURE_TOLERANCE_SECONDS)) {
            throw new InvalidWebhookSignatureException('Assinatura do webhook do Stripe (plataforma) inválida');
        }

        $event = json_decode($payload, true);

        if (! is_array($event) || ! in_array($event['type'] ?? null, self::WEBHOOK_EVENTS, true)) {
            return null;
        }

        $object = (array) data_get($event, 'data.object', []);
        $paymentIntentId = ($object['object'] ?? null) === 'payment_intent' ? ($object['id'] ?? null) : ($object['payment_intent'] ?? null);
        $paymentIntentId = is_array($paymentIntentId) ? ($paymentIntentId['id'] ?? null) : $paymentIntentId;

        return is_string($paymentIntentId) && str_starts_with($paymentIntentId, 'pi_') ? $paymentIntentId : null;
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
        $rawStatus = (string) ($data['status'] ?? '');
        $charge = is_array($data['latest_charge'] ?? null) ? $data['latest_charge'] : [];
        $errorCode = data_get($data, 'last_payment_error.code');
        $expired = $errorCode === 'payment_intent_payment_attempt_expired';

        $status = match ($rawStatus) {
            'succeeded' => match (true) {
                (bool) ($charge['disputed'] ?? false) => GatewayPaymentStatus::ChargedBack,
                (bool) ($charge['refunded'] ?? false) || (int) ($charge['amount_refunded'] ?? 0) > 0 => GatewayPaymentStatus::Refunded,
                default => GatewayPaymentStatus::Approved,
            },
            'processing' => GatewayPaymentStatus::InReview,
            'canceled' => GatewayPaymentStatus::Cancelled,
            'requires_payment_method' => $errorCode !== null ? GatewayPaymentStatus::Rejected : GatewayPaymentStatus::Pending,
            default => GatewayPaymentStatus::Pending,
        };

        $cents = $rawStatus === 'succeeded' && (int) ($data['amount_received'] ?? 0) > 0 ? (int) $data['amount_received'] : (int) ($data['amount'] ?? 0);
        $reference = data_get($data, 'metadata.reference');
        $currency = (string) ($data['currency'] ?? '');

        return new GatewayPayment(
            id: (string) $data['id'],
            status: $status,
            rawStatus: $rawStatus,
            statusDetail: is_string($errorCode) ? $errorCode : (isset($data['cancellation_reason']) ? (string) $data['cancellation_reason'] : null),
            externalReference: is_string($reference) ? $reference : null,
            amount: round($cents / 100, 2),
            currency: $currency !== '' ? strtoupper($currency) : null,
            collectorId: null,
            raw: $data,
            expired: $expired,
        );
    }

    /**
     * PaymentIntents com a referência ([] = nenhum; null = a API falhou). A busca do Stripe pode levar alguns segundos
     * para indexar um PaymentIntent novo.
     *
     * @return list<array<string, mixed>>|null
     */
    private function searchByReference(string $reference): ?array
    {
        $data = $this->api->send('GET', '/payment_intents/search', [
            'query' => "metadata['reference']:'".$reference."'",
            'limit' => self::SEARCH_LIMIT,
        ]);

        if ($data === null) {
            return null;
        }

        $intents = array_values(array_filter(
            (array) data_get($data, 'data', []),
            fn ($item): bool => is_array($item) && isset($item['id']) && data_get($item, 'metadata.reference') === $reference,
        ));
        usort($intents, fn (array $a, array $b): int => (int) ($b['created'] ?? 0) <=> (int) ($a['created'] ?? 0));

        return $intents;
    }

    /**
     * POST /payment_intents com Pix, confirmado na hora; null quando a API falhou ou não devolveu o QR.
     *
     * @param  list<array<string, mixed>>  $seen  PaymentIntents já encontrados com a referência (entram na Idempotency-Key)
     * @return array<string, mixed>|null
     */
    private function createPixIntent(Raffle $raffle, string $reference, int $cents, array $seen): ?array
    {
        $seenIds = array_map(fn (array $intent): string => (string) $intent['id'], $seen);
        sort($seenIds);

        $params = [
            'amount' => $cents,
            'currency' => strtolower(PlatformSetting::FEE_CURRENCY),
            'payment_method_types' => ['pix'],
            'payment_method_data' => ['type' => 'pix'],
            'payment_method_options' => ['pix' => ['expires_after_seconds' => self::PIX_EXPIRES_SECONDS]],
            'confirm' => 'true',
            'description' => Str::limit('Liberação da rifa '.$raffle->title, 250, ''),
            'metadata' => ['reference' => $reference],
        ];

        $intent = $this->api->send('POST', '/payment_intents', $params, 'rl-pix-'.hash('sha256', json_encode($params).'|'.implode(',', $seenIds)));

        if ($intent === null) {
            return null;
        }

        if (($intent['status'] ?? null) !== 'requires_action' || data_get($intent, 'next_action.type') !== 'pix_display_qr_code') {
            Log::warning('Stripe (plataforma): PaymentIntent Pix sem QR Code', ['raffle' => $raffle->id, 'status' => $intent['status'] ?? null]);

            return null;
        }

        return $intent;
    }

    /**
     * Pix a exibir: copia-e-cola (data), validade e a imagem PNG do QR baixada de image_url_png (vazia se o download falhar;
     * o copia-e-cola continua valendo).
     *
     * @param  array<string, mixed>  $intent
     */
    private function pixCharge(array $intent): ?PixCharge
    {
        $qr = (array) data_get($intent, 'next_action.pix_display_qr_code', []);
        $code = (string) ($qr['data'] ?? '');

        if ($code === '') {
            return null;
        }

        $expiresAt = (int) ($qr['expires_at'] ?? 0);

        return new PixCharge(
            id: (string) $intent['id'],
            status: GatewayPaymentStatus::Pending,
            qrCode: $code,
            qrCodeBase64: self::downloadQrImage((string) ($qr['image_url_png'] ?? '')),
            expiresAt: $expiresAt > 0 ? CarbonImmutable::createFromTimestamp($expiresAt) : null,
        );
    }

    /** PNG do QR em base64; vazio quando a URL não é https ou o download falhou. */
    private static function downloadQrImage(string $url): string
    {
        if (! str_starts_with($url, 'https://')) {
            return '';
        }

        try {
            $response = Http::timeout(10)->get($url);
            $body = $response->body();

            if (! $response->successful() || $body === '' || strlen($body) > self::QR_IMAGE_MAX_BYTES || ! str_starts_with($body, "\x89PNG")) {
                return '';
            }

            return base64_encode($body);
        } catch (Throwable $e) {
            Log::warning('Stripe (plataforma): imagem do QR Code indisponível: '.class_basename($e));

            return '';
        }
    }

    private static function cents(float $amount): int
    {
        return (int) round($amount * 100);
    }
}
