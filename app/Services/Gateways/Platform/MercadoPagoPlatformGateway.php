<?php

namespace App\Services\Gateways\Platform;

use App\Models\PlatformGatewayAccount;
use App\Models\PlatformSetting;
use App\Models\Raffle;
use App\Services\Gateways\CheckoutLink;
use App\Services\Gateways\GatewayPayment;
use App\Services\Gateways\InvalidWebhookSignatureException;
use App\Services\Gateways\MercadoPagoGateway;
use App\Services\Gateways\PixCharge;
use App\Services\MercadoPago;
use App\Services\ReleaseFee;
use Illuminate\Http\Request;

/**
 * Mercado Pago da plataforma (taxa de liberação). As chamadas HTTP ficam em App\Services\MercadoPago; o token e a
 * assinatura secreta do webhook vêm da conta salva na gestão ou, sem ela, do .env (services.mercadopago.*).
 */
class MercadoPagoPlatformGateway implements PlatformGateway
{
    public const KEY = 'mercadopago';

    private MercadoPago $api;

    private string $webhookSecret;

    /** Sem token/segredo informados, usa o .env (services.mercadopago.access_token e webhook_secret). */
    public function __construct(?string $accessToken = null, ?string $webhookSecret = null)
    {
        $this->api = MercadoPago::forToken($accessToken ?? (string) config('services.mercadopago.access_token'));
        $this->webhookSecret = $webhookSecret ?? (string) config('services.mercadopago.webhook_secret');
    }

    /**
     * Conta salva na gestão (credentials access_token e webhook_secret). Sem conta salva, o .env continua como reserva
     * para a produção não parar no deploy.
     */
    public static function fromAccount(?PlatformGatewayAccount $account): self
    {
        if ($account === null) {
            return new self;
        }

        return new self($account->credential('access_token'), $account->credential('webhook_secret'));
    }

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'Mercado Pago';
    }

    public function isConfigured(): bool
    {
        return $this->api->configured();
    }

    public function supportsCheckout(): bool
    {
        return true;
    }

    /** O Mercado Pago cobra qualquer valor positivo. */
    public function minimumAmount(): float
    {
        return 0.0;
    }

    /** O Pix do Mercado Pago não pede documento do pagador. */
    public function requiresPayerDocument(Raffle $raffle): bool
    {
        return false;
    }

    public function createReleasePix(Raffle $raffle, float $amount, ?string $payerDocument = null): ?PixCharge
    {
        if (round($amount, 2) <= 0) {
            return null;
        }

        $owner = $raffle->customer;
        $names = preg_split('/\s+/', trim((string) $owner?->name), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $email = (string) $owner?->email;

        $body = [
            'transaction_amount' => round($amount, 2),
            'description' => 'RIFA',
            'external_reference' => ReleaseFee::reference($raffle),
            'payment_method_id' => 'pix',
            'binary_mode' => true,
            'payer' => [
                'email' => filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : 'sem-email@entreamigosrifa.com.br',
                'first_name' => $names[0] ?? '',
                'last_name' => count($names) > 1 ? end($names) : '',
            ],
        ];

        if ($url = $this->notificationUrl()) {
            $body['notification_url'] = $url;
        }

        $data = $this->api->createPayment($body);
        $qrCode = (string) data_get($data, 'point_of_interaction.transaction_data.qr_code', '');

        if (! isset($data['id']) || $qrCode === '') {
            return null;
        }

        return new PixCharge(
            id: (string) $data['id'],
            status: MercadoPagoGateway::mapStatus((string) data_get($data, 'status', '')),
            qrCode: $qrCode,
            qrCodeBase64: (string) data_get($data, 'point_of_interaction.transaction_data.qr_code_base64', ''),
            expiresAt: MercadoPagoGateway::parseDate(data_get($data, 'date_of_expiration') ?: null),
        );
    }

    /**
     * Checkout Pro com um item no valor total (mínimo e teto fazem o valor deixar de ser números × tarifa).
     * O retorno volta para $backUrl com status=mp_success|mp_failure|mp_pending.
     */
    public function createReleaseCheckout(Raffle $raffle, float $amount, string $backUrl): ?CheckoutLink
    {
        if (round($amount, 2) <= 0) {
            return null;
        }

        $back = $backUrl.(str_contains($backUrl, '?') ? '&' : '?').'status=';
        $body = [
            'items' => [[
                'title' => (string) $raffle->title,
                'quantity' => 1,
                'unit_price' => round($amount, 2),
                'currency_id' => PlatformSetting::FEE_CURRENCY,
            ]],
            'back_urls' => [
                'success' => $back.'mp_success',
                'failure' => $back.'mp_failure',
                'pending' => $back.'mp_pending',
            ],
            'external_reference' => ReleaseFee::reference($raffle),
            'binary_mode' => true,
            'statement_descriptor' => 'ENTRE AMIGOS RIFA',
        ];

        // auto_return exige back_url de sucesso pública; localmente (http) fica de fora
        if (str_starts_with($backUrl, 'https://')) {
            $body['auto_return'] = 'approved';
        }

        if ($url = $this->notificationUrl()) {
            $body['notification_url'] = $url;
        }

        $data = $this->api->createCheckoutPreference($body);
        $link = (string) data_get($data, 'init_point', '');

        return $link !== '' ? new CheckoutLink(id: isset($data['id']) ? (string) $data['id'] : null, url: $link) : null;
    }

    public function fetchPayment(string $gatewayPaymentId): ?GatewayPayment
    {
        $data = $this->api->getPayment($gatewayPaymentId);

        return is_array($data) && isset($data['id']) ? MercadoPagoGateway::toPayment($data) : null;
    }

    /** Procura em "rl:{id}" e no id puro (cobranças emitidas antes dos gateways da plataforma). */
    public function findApprovedByReference(Raffle $raffle): ?GatewayPayment
    {
        foreach ([ReleaseFee::reference($raffle), (string) $raffle->id] as $reference) {
            $results = $this->api->searchPaymentsByReference($reference);

            if ($results === null) {
                return null;
            }

            foreach ($results as $data) {
                if (! isset($data['id'])) {
                    continue;
                }

                $payment = MercadoPagoGateway::toPayment($data);
                if (ReleaseFee::isPaidBy($raffle, $payment, acceptLegacyReference: true)) {
                    return $payment;
                }
            }
        }

        return null;
    }

    public function refund(string $gatewayPaymentId): ?GatewayPayment
    {
        if ($this->api->refundPayment($gatewayPaymentId) === null) {
            return null;
        }

        return $this->fetchPayment($gatewayPaymentId);
    }

    /**
     * Notificação "payment" (type ou topic) com o id em data_id, data.id ou id. Com a assinatura secreta configurada
     * (conta salva ou services.mercadopago.webhook_secret), o x-signature é exigido e conferido.
     */
    public function parseWebhook(Request $request): ?string
    {
        $type = $request->input('type', $request->input('topic'));
        $paymentId = (string) ($request->query('data_id') ?? $request->input('data.id') ?? $request->input('id', ''));

        if (! MercadoPagoGateway::hasValidSignature($request, $paymentId, $this->webhookSecret)) {
            throw new InvalidWebhookSignatureException('Assinatura do webhook do Mercado Pago (plataforma) inválida');
        }

        return $type === 'payment' && $paymentId !== '' ? $paymentId : null;
    }

    public function lastCallFailed(): bool
    {
        $status = $this->api->lastStatus();

        return $status !== null && ($status < 200 || $status >= 300) && ! $this->api->lastCallWasNotFound();
    }

    /** Access token obrigatório; a assinatura secreta do webhook (painel do Mercado Pago) é opcional, mas recomendada. */
    public static function credentialFields(): array
    {
        return ['access_token' => true, 'webhook_secret' => false];
    }

    /** O webhook e a assinatura secreta são configurados no painel do Mercado Pago (cada cobrança também leva notification_url). */
    public static function managesWebhook(): bool
    {
        return false;
    }

    /** Conta dona do token (GET /users/me). */
    public function verifyAccount(): ?string
    {
        return $this->isConfigured() ? $this->api->currentUserId() : null;
    }

    public function configureWebhook(array $known): array
    {
        return [];
    }

    public function removeWebhook(array $credentials): void {}

    /** Webhook das cobranças de liberação (POST /webhooks/mercadopago/platform; o Mercado Pago só aceita https). */
    private function notificationUrl(): ?string
    {
        $url = route('webhooks.gateway.platform', ['gateway' => self::KEY]);

        return str_starts_with($url, 'https://') ? $url : null;
    }
}
