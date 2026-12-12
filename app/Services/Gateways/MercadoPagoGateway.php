<?php

namespace App\Services\Gateways;

use App\Models\Customer;
use App\Models\GatewayAccount;
use App\Models\NumberPayment;
use App\Models\Raffle;
use App\Services\MercadoPago;
use App\Services\MercadoPagoOAuth;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Throwable;

/**
 * Mercado Pago no contrato comum. Só traduz: as chamadas HTTP continuam em App\Services\MercadoPago.
 */
class MercadoPagoGateway implements PaymentGateway
{
    public const KEY = 'mercadopago';

    /** Status de pagamento conhecidos do Mercado Pago (para consultas no banco por status comum). */
    private const RAW_STATUSES = ['pending', 'approved', 'authorized', 'in_process', 'in_mediation', 'rejected', 'cancelled', 'refunded', 'charged_back'];

    /** Janela aceita para o "ts" do x-signature (contra reenvio de notificações antigas capturadas). */
    private const SIGNATURE_TOLERANCE_SECONDS = 600;

    private MercadoPago $api;

    public function __construct(private Customer $owner)
    {
        $this->api = MercadoPago::forToken(MercadoPago::ownerToken($owner));
    }

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'Mercado Pago';
    }

    public function isConnected(): bool
    {
        return MercadoPago::ownerToken($this->owner) !== '';
    }

    public static function connection(): GatewayConnection
    {
        return GatewayConnection::OAuth;
    }

    public function connectUrl(): ?string
    {
        return app(MercadoPagoOAuth::class)->configured() ? route('admin.mercadopago.connect') : null;
    }

    /**
     * Access Token colado pelo dono (conexão sem OAuth, pelo formulário do Mercado Pago em Pagamentos): conferido em
     * /users/me (falha = não grava). Sem OAuth, a conta dona do token passa a ser o recebedor esperado e o aviso de token
     * recusado some; com o OAuth conectado, o OAuth continua cobrando e a conta dele não muda.
     */
    public function connectWithApiKey(string $apiKey): bool
    {
        $accountId = MercadoPago::forToken($apiKey)->currentUserId();
        if ($accountId === null) {
            return false;
        }

        GatewayAccount::saveMercadoPago(
            $this->owner,
            ['manual_access_token' => $apiKey],
            $this->owner->hasMercadoPagoConnected() ? [] : ['external_account_id' => $accountId, 'token_error_at' => null],
        );
        $this->api = MercadoPago::forToken(MercadoPago::ownerToken($this->owner));

        return true;
    }

    /**
     * Remove o Access Token colado. Sem OAuth, o Mercado Pago deixa de cobrar os novos pagamentos e a conta e o aviso de
     * token recusado somem; com OAuth, a conta dele continua.
     */
    public function forgetManualToken(): void
    {
        GatewayAccount::saveMercadoPago(
            $this->owner,
            ['manual_access_token' => null],
            $this->owner->hasMercadoPagoConnected() ? [] : ['external_account_id' => null, 'token_error_at' => null],
        );
        $this->api = MercadoPago::forToken(MercadoPago::ownerToken($this->owner));
    }

    public function disconnect(): void
    {
        $this->owner->disconnectMercadoPago();
        // Token manual que continua valendo: a conta dele passa a ser a do dono (pendentes da mesma conta seguem com baixa)
        MercadoPago::rememberManualAccount($this->owner);
    }

    public function accountId(): ?string
    {
        return $this->owner->mercadoPagoAccountId();
    }

    public function supportsCheckout(): bool
    {
        return true;
    }

    /** O Pix do Mercado Pago não pede documento do comprador. */
    public function requiresBuyerDocument(Customer $buyer): bool
    {
        return false;
    }

    public function createPix(NumberPayment $payment, Raffle $raffle, Customer $buyer, ?string $buyerDocument = null): ?PixCharge
    {
        $data = $this->api->pixForNumbers($payment, $raffle, $buyer);

        if ($data['id'] === null || $data['qr_code'] === '') {
            return null;
        }

        return new PixCharge(
            id: $data['id'],
            status: self::mapStatus((string) $data['status']),
            qrCode: $data['qr_code'],
            qrCodeBase64: $data['qr_code_base64'],
            expiresAt: self::parseDate($data['expires_at']),
        );
    }

    public function createCheckout(NumberPayment $payment, Raffle $raffle): ?CheckoutLink
    {
        $data = $this->api->checkoutProForNumbers($payment, $raffle);

        return $data['link'] ? new CheckoutLink(id: $data['id_preference'], url: (string) $data['link']) : null;
    }

    public function expireCheckout(string $referenceId): bool
    {
        return $this->api->expirePreference($referenceId);
    }

    public function fetchPayment(string $gatewayPaymentId): ?GatewayPayment
    {
        $data = $this->api->getPayment($gatewayPaymentId);

        return is_array($data) && isset($data['id']) ? self::toPayment($data) : null;
    }

    public function findByReference(string $externalReference): ?GatewayPayment
    {
        $data = $this->api->findPaymentByReference($externalReference);

        return is_array($data) && isset($data['id']) ? self::toPayment($data) : null;
    }

    public function searchByReference(string $externalReference): ?array
    {
        $results = $this->api->searchPaymentsByReference($externalReference);

        if ($results === null) {
            return null;
        }

        return array_values(array_map(
            fn (array $data): GatewayPayment => self::toPayment($data),
            array_filter($results, fn (array $data): bool => isset($data['id'])),
        ));
    }

    public function cancelPayment(string $gatewayPaymentId): ?GatewayPayment
    {
        $data = $this->api->cancelPayment($gatewayPaymentId);

        return is_array($data) && isset($data['id']) ? self::toPayment($data) : null;
    }

    /**
     * Notificação "payment" (type ou topic) com o id em data_id, data.id ou id. Pagamentos criados com o token OAuth
     * (aplicação da plataforma) vêm assinados com o nosso segredo e a assinatura é conferida; token manual não assina.
     */
    public function parseWebhook(Request $request): ?string
    {
        $type = $request->input('type', $request->input('topic'));
        $paymentId = (string) ($request->query('data_id') ?? $request->input('data.id') ?? $request->input('id', ''));

        if ($this->owner->hasMercadoPagoConnected() && ! self::hasValidSignature($request, $paymentId)) {
            throw new InvalidWebhookSignatureException('Assinatura do webhook do Mercado Pago inválida');
        }

        return $type === 'payment' && $paymentId !== '' ? $paymentId : null;
    }

    public function lastCallFailed(): bool
    {
        $status = $this->api->lastStatus();

        return $status !== null && ($status < 200 || $status >= 300) && ! $this->api->lastCallWasNotFound();
    }

    public function flagRejectedCredentials(): void
    {
        if ($this->api->lastCallWasUnauthorized()) {
            $this->owner->markMercadoPagoTokenError();
        }
    }

    /** Status do Mercado Pago no formato comum; desconhecido conta como pendente (nunca aprova nem libera). */
    public static function mapStatus(string $status): GatewayPaymentStatus
    {
        return match ($status) {
            'approved' => GatewayPaymentStatus::Approved,
            'in_process', 'authorized', 'in_mediation' => GatewayPaymentStatus::InReview,
            'rejected' => GatewayPaymentStatus::Rejected,
            'cancelled' => GatewayPaymentStatus::Cancelled,
            'refunded' => GatewayPaymentStatus::Refunded,
            'charged_back' => GatewayPaymentStatus::ChargedBack,
            default => GatewayPaymentStatus::Pending,
        };
    }

    public static function rawStatusesFor(GatewayPaymentStatus ...$statuses): array
    {
        return array_values(array_filter(self::RAW_STATUSES, fn (string $raw): bool => in_array(self::mapStatus($raw), $statuses, true)));
    }

    /**
     * Confere o cabeçalho x-signature (HMAC-SHA256 com a assinatura secreta da aplicação) e a janela do ts.
     * Sem segredo configurado, aceita: a notificação nunca é confiável por si, ela só dispara a consulta na API.
     * Com segredo, a falta do cabeçalho invalida a notificação. Também usada pelo webhook da plataforma ($secret = o da
     * conta da plataforma; null = .env).
     */
    public static function hasValidSignature(Request $request, string $paymentId, ?string $secret = null): bool
    {
        $secret ??= (string) config('services.mercadopago.webhook_secret');
        if ($secret === '') {
            return true;
        }

        $parts = [];
        foreach (explode(',', (string) $request->header('x-signature', '')) as $part) {
            [$key, $value] = array_pad(explode('=', trim($part), 2), 2, '');
            $parts[$key] = $value;
        }

        if (empty($parts['ts']) || empty($parts['v1']) || ! ctype_digit($parts['ts'])) {
            return false;
        }

        // O Mercado Pago pode mandar o ts em segundos ou em milissegundos
        $timestamp = (int) $parts['ts'];
        if ($timestamp > 9_999_999_999) {
            $timestamp = intdiv($timestamp, 1000);
        }
        if (abs(now()->getTimestamp() - $timestamp) > self::SIGNATURE_TOLERANCE_SECONDS) {
            return false;
        }

        $manifest = 'id:'.strtolower($paymentId).';';
        if ($requestId = $request->header('x-request-id')) {
            $manifest .= 'request-id:'.$requestId.';';
        }
        $manifest .= 'ts:'.$parts['ts'].';';

        return hash_equals(hash_hmac('sha256', $manifest, $secret), $parts['v1']);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function toPayment(array $data): GatewayPayment
    {
        $collectorId = (string) data_get($data, 'collector_id', '');
        $status = (string) data_get($data, 'status', '');

        return new GatewayPayment(
            id: (string) $data['id'],
            status: self::mapStatus($status),
            rawStatus: $status,
            statusDetail: data_get($data, 'status_detail'),
            externalReference: data_get($data, 'external_reference'),
            amount: (float) data_get($data, 'transaction_amount', 0),
            currency: data_get($data, 'currency_id'),
            collectorId: $collectorId !== '' ? $collectorId : null,
            raw: $data,
            expired: $status === 'cancelled' && data_get($data, 'status_detail') === 'expired',
        );
    }

    public static function parseDate(?string $value): ?CarbonImmutable
    {
        if (! $value) {
            return null;
        }

        try {
            return CarbonImmutable::parse($value);
        } catch (Throwable) {
            return null;
        }
    }
}
