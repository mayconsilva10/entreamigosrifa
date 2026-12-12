<?php

namespace App\Services\Gateways\Platform;

use App\Models\Customer;
use App\Models\PlatformGatewayAccount;
use App\Models\Raffle;
use App\Services\Gateways\AsaasApi;
use App\Services\Gateways\AsaasGateway;
use App\Services\Gateways\CheckoutLink;
use App\Services\Gateways\GatewayPayment;
use App\Services\Gateways\GatewayPaymentStatus;
use App\Services\Gateways\InvalidWebhookSignatureException;
use App\Services\Gateways\PixCharge;
use App\Services\ReleaseFee;
use App\Support\Cpf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Asaas da plataforma (taxa de liberação): só Pix, com a chave de API e o token do webhook da conta salva na gestão.
 *
 * O dono vira cliente na conta da plataforma com a referência "owner:{id}" (o Asaas só cobra cliente com CPF/CNPJ);
 * a cobrança leva a referência "rl:{raffle_id}". O Asaas só cobra em reais e a partir de R$ 5,00.
 */
class AsaasPlatformGateway implements PlatformGateway
{
    public const KEY = 'asaas';

    /** Prefixo da referência do dono como cliente na conta da plataforma. */
    public const OWNER_REFERENCE_PREFIX = 'owner:';

    private const SEARCH_LIMIT = 100;

    private const TIME_ZONE = 'America/Sao_Paulo';

    /** Status HTTP da última chamada (0 = sem resposta: timeout, erro de rede ou sem chave). */
    private ?int $lastStatus = null;

    public function __construct(private string $apiKey = '', private string $webhookToken = '') {}

    /** Chave de API e token do webhook da conta salva (credentials api_key e webhook_token); sem conta = sem configuração. */
    public static function fromAccount(?PlatformGatewayAccount $account): self
    {
        return new self((string) $account?->credential('api_key'), (string) $account?->credential('webhook_token'));
    }

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'Asaas';
    }

    public function isConfigured(): bool
    {
        return AsaasApi::baseUrlFor($this->apiKey) !== null;
    }

    public function supportsCheckout(): bool
    {
        return false;
    }

    /** O Asaas não cria cobrança abaixo de R$ 5,00. */
    public function minimumAmount(): float
    {
        return AsaasGateway::MIN_CHARGE_VALUE;
    }

    /** Pede o CPF/CNPJ até o dono ter cliente nesta conta (consulta pela referência "owner:{id}"). */
    public function requiresPayerDocument(Raffle $raffle): bool
    {
        $owner = $raffle->customer;

        return $owner === null || $this->findOwnerCustomerId($owner) === null;
    }

    /**
     * POST /payments (PIX, vencimento hoje) + GET /payments/{id}/pixQrCode. Reaproveita a cobrança pendente da rifa com
     * o mesmo valor; uma pendente com outro valor (cupom mudou) é removida antes, para o dono nunca ter dois Pix
     * válidos. Sem QR Code, a cobrança nova é removida.
     */
    public function createReleasePix(Raffle $raffle, float $amount, ?string $payerDocument = null): ?PixCharge
    {
        $this->lastStatus = 0;
        $amount = round($amount, 2);
        $owner = $raffle->customer;

        if ($owner === null || ! $this->isConfigured()) {
            return null;
        }

        if ($amount < AsaasGateway::MIN_CHARGE_VALUE) {
            Log::warning('Asaas (plataforma): taxa abaixo do mínimo da cobrança', ['raffle' => $raffle->id]);

            return null;
        }

        $existing = $this->searchByReference(ReleaseFee::reference($raffle));
        if ($existing === null) {
            return null;
        }

        $chargeId = null;
        foreach ($existing as $attempt) {
            if ($attempt->rawStatus !== 'PENDING') {
                continue;
            }

            if ($chargeId === null && abs($attempt->amount - $amount) < 0.005) {
                $chargeId = $attempt->id;

                continue;
            }

            if (data_get($this->send('DELETE', '/payments/'.rawurlencode($attempt->id)), 'deleted') !== true) {
                return null;
            }
        }

        $chargeId ??= $this->createCharge($raffle, $owner, $amount, $payerDocument);

        if ($chargeId === null) {
            return null;
        }

        $qrCode = $this->send('GET', '/payments/'.rawurlencode($chargeId).'/pixQrCode');
        $payload = (string) data_get($qrCode, 'payload', '');
        $image = (string) data_get($qrCode, 'encodedImage', '');

        if ($payload === '' || $image === '') {
            $this->send('DELETE', '/payments/'.rawurlencode($chargeId));
            $this->lastStatus = 0;

            return null;
        }

        return new PixCharge(
            id: $chargeId,
            status: GatewayPaymentStatus::Pending,
            qrCode: $payload,
            qrCodeBase64: $image,
            expiresAt: null,
        );
    }

    public function createReleaseCheckout(Raffle $raffle, float $amount, string $backUrl): ?CheckoutLink
    {
        return null;
    }

    public function fetchPayment(string $gatewayPaymentId): ?GatewayPayment
    {
        $data = $this->send('GET', '/payments/'.rawurlencode($gatewayPaymentId));

        return is_array($data) && isset($data['id']) ? AsaasGateway::paymentFrom($data, null) : null;
    }

    /** Só a referência "rl:{id}": o Asaas nunca recebeu cobranças com o id puro. */
    public function findApprovedByReference(Raffle $raffle): ?GatewayPayment
    {
        foreach ($this->searchByReference(ReleaseFee::reference($raffle)) ?? [] as $payment) {
            if (ReleaseFee::isPaidBy($raffle, $payment)) {
                return $payment;
            }
        }

        return null;
    }

    /** POST /payments/{id}/refund (estorno total) e reconsulta. */
    public function refund(string $gatewayPaymentId): ?GatewayPayment
    {
        if ($this->send('POST', '/payments/'.rawurlencode($gatewayPaymentId).'/refund') === null) {
            return null;
        }

        return $this->fetchPayment($gatewayPaymentId);
    }

    /**
     * Exige o header asaas-access-token igual ao token do webhook da conta da plataforma (tempo constante). Eventos
     * PAYMENT_* com payment.id dizem qual cobrança consultar.
     */
    public function parseWebhook(Request $request): ?string
    {
        $received = (string) $request->header('asaas-access-token', '');

        if ($this->webhookToken === '' || $received === '' || ! hash_equals($this->webhookToken, $received)) {
            throw new InvalidWebhookSignatureException('Token do webhook do Asaas (plataforma) inválido');
        }

        $event = (string) $request->input('event', '');
        $paymentId = $request->input('payment.id');

        return str_starts_with($event, 'PAYMENT_') && is_string($paymentId) && $paymentId !== '' ? $paymentId : null;
    }

    public function lastCallFailed(): bool
    {
        $status = $this->lastStatus;

        return $status !== null && ($status < 200 || $status >= 300) && $status !== 404;
    }

    /** Só a chave de API: o token do webhook é gerado ao conectar. */
    public static function credentialFields(): array
    {
        return ['api_key' => true];
    }

    public static function managesWebhook(): bool
    {
        return true;
    }

    /** Carteira da conta da chave (GET /wallets). */
    public function verifyAccount(): ?string
    {
        if (! $this->isConfigured()) {
            return null;
        }

        $walletId = (string) data_get($this->send('GET', '/wallets'), 'data.0.id', '');

        return $walletId !== '' ? $walletId : null;
    }

    /**
     * Cria (ou atualiza, se já existe um apontando para cá) o webhook da plataforma com um authToken novo. Sem https ou
     * com a API falhando, fica o webhook já salvo ($known), e a liberação segue pela consulta da tela do dono.
     */
    public function configureWebhook(array $known): array
    {
        $kept = array_filter([
            'webhook_token' => (string) ($known['webhook_token'] ?? ''),
            'webhook_id' => (string) ($known['webhook_id'] ?? ''),
        ], fn (string $value): bool => $value !== '');

        $url = self::webhookUrl();
        if ($url === null || ! $this->isConfigured()) {
            return $kept;
        }

        $webhookId = $kept['webhook_id'] ?? '';
        if ($webhookId === '') {
            $list = $this->send('GET', '/webhooks', ['limit' => self::SEARCH_LIMIT]);
            $existing = collect((array) data_get($list, 'data', []))->first(fn ($item): bool => is_array($item) && ($item['url'] ?? null) === $url);
            $webhookId = (string) data_get($existing, 'id', '');
        }

        $token = bin2hex(random_bytes(32));
        $body = [
            'name' => Str::limit((string) config('app.name').' - liberação de rifas', 100, ''),
            'url' => $url,
            'email' => (string) config('mail.from.address'),
            'enabled' => true,
            'interrupted' => false,
            'apiVersion' => 3,
            'authToken' => $token,
            'sendType' => 'SEQUENTIALLY',
            'events' => AsaasGateway::WEBHOOK_EVENTS,
        ];

        $saved = $webhookId !== '' ? $this->send('PUT', '/webhooks/'.rawurlencode($webhookId), $body) : null;

        if ($saved === null && ($webhookId === '' || $this->lastStatus === 404)) {
            $saved = $this->send('POST', '/webhooks', $body);
        }

        $savedId = (string) data_get($saved, 'id', '');
        if ($savedId === '') {
            Log::warning('Asaas (plataforma): webhook não foi configurado; a liberação segue pela consulta da tela do dono');

            return $kept;
        }

        return ['webhook_token' => $token, 'webhook_id' => $savedId];
    }

    public function removeWebhook(array $credentials): void
    {
        $webhookId = (string) ($credentials['webhook_id'] ?? '');

        if ($webhookId !== '') {
            $this->send('DELETE', '/webhooks/'.rawurlencode($webhookId));
        }
    }

    /** Endereço do webhook da plataforma; null quando o site não é https (o Asaas não entrega). */
    public static function webhookUrl(): ?string
    {
        $url = route('webhooks.gateway.platform', ['gateway' => self::KEY]);

        return str_starts_with($url, 'https://') ? $url : null;
    }

    /**
     * Cobranças com a referência, da mais recente para a mais antiga ([] = nenhuma; null = a API falhou).
     *
     * @return list<GatewayPayment>|null
     */
    private function searchByReference(string $externalReference): ?array
    {
        $data = $this->send('GET', '/payments', ['externalReference' => $externalReference, 'limit' => self::SEARCH_LIMIT]);

        if ($data === null) {
            return null;
        }

        $attempts = array_values(array_filter(
            (array) data_get($data, 'data', []),
            fn ($item): bool => is_array($item) && isset($item['id']) && (string) ($item['externalReference'] ?? '') === $externalReference,
        ));
        usort($attempts, fn (array $a, array $b): int => strcmp((string) ($b['dateCreated'] ?? ''), (string) ($a['dateCreated'] ?? '')));

        return array_map(fn (array $item): GatewayPayment => AsaasGateway::paymentFrom($item, null), $attempts);
    }

    /** Cliente do dono na conta da plataforma (GET /customers?externalReference=owner:{id}); null = nenhum ou falha. */
    private function findOwnerCustomerId(Customer $owner): ?string
    {
        $data = $this->send('GET', '/customers', ['externalReference' => self::OWNER_REFERENCE_PREFIX.$owner->id, 'limit' => 1]);
        $customerId = (string) data_get($data, 'data.0.id', '');

        return $customerId !== '' ? $customerId : null;
    }

    /** Cliente do dono (existente ou criado agora com o CPF/CNPJ) e a cobrança Pix da taxa. */
    private function createCharge(Raffle $raffle, Customer $owner, float $amount, ?string $payerDocument): ?string
    {
        $customerId = $this->findOwnerCustomerId($owner);

        if ($customerId === null) {
            if ($this->lastCallFailed() || ! Cpf::isValidDocument($payerDocument)) {
                return null;
            }

            $created = $this->send('POST', '/customers', [
                'name' => Str::limit(trim((string) $owner->name) ?: 'Organizador '.$owner->id, 100, ''),
                'cpfCnpj' => Cpf::digits($payerDocument),
                'externalReference' => self::OWNER_REFERENCE_PREFIX.$owner->id,
                'notificationDisabled' => true,
            ]);
            $customerId = (string) data_get($created, 'id', '');

            if ($customerId === '') {
                return null;
            }
        }

        $charge = $this->send('POST', '/payments', [
            'customer' => $customerId,
            'billingType' => 'PIX',
            'value' => $amount,
            'dueDate' => now(self::TIME_ZONE)->format('Y-m-d'),
            'externalReference' => ReleaseFee::reference($raffle),
            'description' => Str::limit('Liberação da rifa '.$raffle->title, 500, ''),
        ]);
        $chargeId = (string) data_get($charge, 'id', '');

        return $chargeId !== '' ? $chargeId : null;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>|null
     */
    private function send(string $method, string $uri, array $data = []): ?array
    {
        $api = new AsaasApi($this->apiKey);
        $result = $api->send($method, $uri, $data);
        $this->lastStatus = $api->lastStatus();

        return $result;
    }
}
