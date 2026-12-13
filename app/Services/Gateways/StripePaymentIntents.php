<?php

namespace App\Services\Gateways;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * PaymentIntents do Stripe, comuns ao Stripe do dono (números) e ao da plataforma (taxa de liberação): busca pela
 * referência em metadata, consulta com a última cobrança, Pix reaproveitado ou criado, QR Code, tradução de status
 * e leitura do webhook assinado. Valores em centavos de BRL; o Stripe cobra a partir de R$ 0,50.
 *
 * Status crus: os do PaymentIntent, mais os nossos "refunded" e "disputed" (pago com estorno ou disputa na cobrança),
 * "payment_failed" (tentativa recusada) e "expired" (Pix não pago no prazo), para o status salvo bater com o comum.
 */
class StripePaymentIntents
{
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

    /** Limites do payment_method_options[pix][expires_after_seconds] (60 s a 14 dias). */
    public const PIX_MIN_EXPIRES_SECONDS = 60;

    public const PIX_MAX_EXPIRES_SECONDS = 1209600;

    /** Código do Stripe para o Pix que venceu sem pagamento. */
    public const PIX_EXPIRED_CODE = 'payment_intent_payment_attempt_expired';

    public const RAW_STATUSES = [
        'requires_payment_method', 'requires_confirmation', 'requires_action', 'requires_capture', 'processing',
        'succeeded', 'canceled', 'refunded', 'disputed', 'payment_failed', 'expired',
    ];

    /** Um Pix pendente só é reaproveitado se ainda tiver pelo menos este tempo de validade. */
    private const PIX_REUSE_MARGIN_SECONDS = 120;

    private const SEARCH_LIMIT = 100;

    /** Maior imagem do QR aceita no download (a página mostra em base64). */
    private const QR_IMAGE_MAX_BYTES = 512000;

    /** @param  string  $logContext  quem chama, só para o log (ex.: "Stripe (plataforma)") */
    public function __construct(private StripeApi $api, private string $logContext = 'Stripe') {}

    public function api(): StripeApi
    {
        return $this->api;
    }

    /**
     * PaymentIntents com a referência, do mais recente para o mais antigo ([] = nenhum; null = a API falhou). A busca
     * do Stripe pode levar alguns segundos para indexar um PaymentIntent novo.
     *
     * @param  bool  $expandCharge  traz a última cobrança de cada um (para enxergar estorno e disputa)
     * @return list<array<string, mixed>>|null
     */
    public function search(string $reference, bool $expandCharge = false): ?array
    {
        $query = ['query' => "metadata['reference']:'".$reference."'", 'limit' => self::SEARCH_LIMIT];
        if ($expandCharge) {
            $query['expand'] = ['data.latest_charge'];
        }

        $data = $this->api->send('GET', '/payment_intents/search', $query);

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
     * PaymentIntent (pi_...) com a última cobrança expandida. Aceita também o id da Checkout Session (cs_..., retorno do
     * cartão): consulta a sessão e segue para o PaymentIntent dela. null = não existe, sessão ainda sem pagamento ou falha.
     *
     * @return array<string, mixed>|null
     */
    public function fetch(string $id): ?array
    {
        $paymentIntentId = $id;

        if (str_starts_with($id, 'cs_')) {
            $session = $this->api->send('GET', '/checkout/sessions/'.rawurlencode($id));
            $paymentIntentId = data_get($session, 'payment_intent');
            $paymentIntentId = is_array($paymentIntentId) ? ($paymentIntentId['id'] ?? null) : $paymentIntentId;

            if (! is_string($paymentIntentId) || $paymentIntentId === '') {
                return null;
            }
        }

        $data = $this->api->send('GET', '/payment_intents/'.rawurlencode($paymentIntentId), ['expand' => ['latest_charge']]);

        return is_array($data) && isset($data['id']) ? $data : null;
    }

    /**
     * Cancela um PaymentIntent ainda não pago (o Stripe recusa cancelar um pago); null = recusado ou falha.
     *
     * @return array<string, mixed>|null
     */
    public function cancel(string $paymentIntentId): ?array
    {
        $data = $this->api->send('POST', '/payment_intents/'.rawurlencode($paymentIntentId).'/cancel');

        return is_array($data) && isset($data['id']) ? $data : null;
    }

    /**
     * Pix da referência: reaproveita o PaymentIntent pendente com o mesmo valor e ainda válido; os outros pendentes (valor
     * diferente ou quase vencidos) são cancelados antes de criar um novo, para nunca haver dois Pix válidos. A
     * Idempotency-Key leva os PaymentIntents já vistos: se a busca ainda não mostra o recém-criado, o Stripe devolve o
     * mesmo em vez de criar outro. null = a API falhou ou não devolveu o QR.
     *
     * @param  array<string, mixed>  $paymentMethodData  payment_method_data (type pix e, se pedido, billing_details)
     * @return array<string, mixed>|null
     */
    public function pixIntent(string $reference, int $cents, int $expiresSeconds, string $description, array $paymentMethodData, string $idempotencyPrefix): ?array
    {
        $existing = $this->search($reference);

        if ($existing === null) {
            return null;
        }

        $reusable = null;
        foreach ($existing as $intent) {
            if (! self::isPixAwaitingPayment($intent)) {
                continue;
            }

            $expiresAt = (int) data_get($intent, 'next_action.pix_display_qr_code.expires_at', 0);
            if ($reusable === null && (int) ($intent['amount'] ?? 0) === $cents
                && strtolower((string) ($intent['currency'] ?? '')) === 'brl'
                && $expiresAt > time() + self::PIX_REUSE_MARGIN_SECONDS) {
                $reusable = $intent;

                continue;
            }

            if ($this->cancel((string) $intent['id']) === null) {
                return null;
            }
        }

        return $reusable ?? $this->createPixIntent($reference, $cents, $expiresSeconds, $description, $paymentMethodData, $idempotencyPrefix, $existing);
    }

    /**
     * Pix a exibir: copia-e-cola (data), validade e a imagem PNG do QR baixada de image_url_png (vazia se o download falhar;
     * o copia-e-cola continua valendo).
     *
     * @param  array<string, mixed>  $intent
     */
    public function pixCharge(array $intent): ?PixCharge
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
            qrCodeBase64: $this->downloadQrImage((string) ($qr['image_url_png'] ?? '')),
            expiresAt: $expiresAt > 0 ? CarbonImmutable::createFromTimestamp($expiresAt) : null,
        );
    }

    /**
     * Status cru (ver RAW_STATUSES) do PaymentIntent: pago com disputa = disputed; com estorno total ou parcial = refunded;
     * recusado = payment_failed; Pix vencido = expired.
     *
     * @param  array<string, mixed>  $data
     */
    public static function rawStatusOf(array $data): string
    {
        $status = (string) ($data['status'] ?? '');
        $charge = is_array($data['latest_charge'] ?? null) ? $data['latest_charge'] : [];
        $errorCode = data_get($data, 'last_payment_error.code');

        return match (true) {
            $status === 'succeeded' && (bool) ($charge['disputed'] ?? false) => 'disputed',
            $status === 'succeeded' && ((bool) ($charge['refunded'] ?? false) || (int) ($charge['amount_refunded'] ?? 0) > 0) => 'refunded',
            $status === 'requires_payment_method' && $errorCode === self::PIX_EXPIRED_CODE => 'expired',
            $status === 'requires_payment_method' && $errorCode !== null => 'payment_failed',
            default => $status,
        };
    }

    /** Status cru no formato comum; desconhecido conta como pendente (nunca aprova nem libera). */
    public static function mapStatus(string $status): GatewayPaymentStatus
    {
        return match ($status) {
            'succeeded' => GatewayPaymentStatus::Approved,
            'processing' => GatewayPaymentStatus::InReview,
            'canceled' => GatewayPaymentStatus::Cancelled,
            'refunded' => GatewayPaymentStatus::Refunded,
            'disputed' => GatewayPaymentStatus::ChargedBack,
            'payment_failed', 'expired' => GatewayPaymentStatus::Rejected,
            default => GatewayPaymentStatus::Pending,
        };
    }

    /**
     * PaymentIntent do Stripe no formato comum.
     *
     * @param  array<string, mixed>  $data
     * @param  ?string  $collectorId  conta (acct_) da chave que consultou: o PaymentIntent só é visível na conta em que nasceu
     */
    public static function toPayment(array $data, ?string $collectorId = null): GatewayPayment
    {
        $status = (string) ($data['status'] ?? '');
        $rawStatus = self::rawStatusOf($data);
        $errorCode = data_get($data, 'last_payment_error.code');
        $cents = $status === 'succeeded' && (int) ($data['amount_received'] ?? 0) > 0 ? (int) $data['amount_received'] : (int) ($data['amount'] ?? 0);
        $reference = data_get($data, 'metadata.reference');
        $currency = (string) ($data['currency'] ?? '');

        return new GatewayPayment(
            id: (string) $data['id'],
            status: self::mapStatus($rawStatus),
            rawStatus: $rawStatus,
            statusDetail: is_string($errorCode) ? $errorCode : (isset($data['cancellation_reason']) ? (string) $data['cancellation_reason'] : null),
            externalReference: is_string($reference) ? $reference : null,
            amount: round($cents / 100, 2),
            currency: $currency !== '' ? strtoupper($currency) : null,
            collectorId: $collectorId,
            raw: $data,
            expired: $rawStatus === 'expired',
        );
    }

    /**
     * Exige o Stripe-Signature válido (HMAC-SHA256 de "t.corpo" com o segredo do webhook, até 5 minutos de diferença) e
     * devolve o PaymentIntent a consultar: eventos de PaymentIntent trazem o id no objeto; de cobrança e disputa, em
     * payment_intent. null = evento que não é de pagamento.
     *
     * @throws InvalidWebhookSignatureException
     */
    public static function paymentIntentIdFromWebhook(Request $request, string $webhookSecret, string $failureMessage): ?string
    {
        $payload = (string) $request->getContent();

        if (! StripeApi::hasValidSignature($payload, (string) $request->header('Stripe-Signature', ''), $webhookSecret, self::SIGNATURE_TOLERANCE_SECONDS)) {
            throw new InvalidWebhookSignatureException($failureMessage);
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

    /**
     * PaymentIntent Pix aguardando pagamento (QR Code exibido).
     *
     * @param  array<string, mixed>  $intent
     */
    public static function isPixAwaitingPayment(array $intent): bool
    {
        return ($intent['status'] ?? null) === 'requires_action' && data_get($intent, 'next_action.type') === 'pix_display_qr_code';
    }

    /** Validade do Pix dentro dos limites do Stripe. */
    public static function pixExpiresSeconds(int $seconds): int
    {
        return max(self::PIX_MIN_EXPIRES_SECONDS, min(self::PIX_MAX_EXPIRES_SECONDS, $seconds));
    }

    public static function cents(float $amount): int
    {
        return (int) round($amount * 100);
    }

    /**
     * POST /payment_intents com Pix, confirmado na hora; null quando a API falhou ou não devolveu o QR.
     *
     * @param  array<string, mixed>  $paymentMethodData
     * @param  list<array<string, mixed>>  $seen  PaymentIntents já encontrados com a referência (entram na Idempotency-Key)
     * @return array<string, mixed>|null
     */
    private function createPixIntent(string $reference, int $cents, int $expiresSeconds, string $description, array $paymentMethodData, string $idempotencyPrefix, array $seen): ?array
    {
        $seenIds = array_map(fn (array $intent): string => (string) $intent['id'], $seen);
        sort($seenIds);

        $params = [
            'amount' => $cents,
            'currency' => 'brl',
            'payment_method_types' => ['pix'],
            'payment_method_data' => $paymentMethodData,
            'payment_method_options' => ['pix' => ['expires_after_seconds' => self::pixExpiresSeconds($expiresSeconds)]],
            'confirm' => 'true',
            'description' => $description,
            'metadata' => ['reference' => $reference],
        ];

        $intent = $this->api->send('POST', '/payment_intents', $params, $idempotencyPrefix.hash('sha256', json_encode($params).'|'.implode(',', $seenIds)));

        if ($intent === null) {
            return null;
        }

        if (! self::isPixAwaitingPayment($intent)) {
            Log::warning($this->logContext.': PaymentIntent Pix sem QR Code', ['reference' => $reference, 'status' => $intent['status'] ?? null]);

            return null;
        }

        return $intent;
    }

    /** PNG do QR em base64; vazio quando a URL não é https ou o download falhou. */
    private function downloadQrImage(string $url): string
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
            Log::warning($this->logContext.': imagem do QR Code indisponível: '.class_basename($e));

            return '';
        }
    }
}
