<?php

namespace App\Services\Gateways;

use App\Models\Customer;
use App\Models\GatewayAccount;
use App\Models\GatewayCustomer;
use App\Models\NumberPayment;
use App\Models\Raffle;
use App\Support\Cpf;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Asaas no contrato comum: só Pix, conectado pela chave de API que o dono cola em Configurações > Pagamentos.
 *
 * O ambiente vem do prefixo da chave ($aact_hmlg_ = sandbox, $aact_prod_ = produção). A conta recebedora é a carteira
 * (wallet) da chave: um pagamento só é encontrado pela chave da conta em que foi criado, então collectorId = wallet do
 * dono. O webhook da conta é criado ao conectar (só com APP_URL https) e exige o header asaas-access-token.
 */
class AsaasGateway implements PaymentGateway
{
    public const KEY = 'asaas';

    public const SANDBOX_URL = 'https://api-sandbox.asaas.com/v3';

    public const PRODUCTION_URL = 'https://api.asaas.com/v3';

    /** Valor mínimo de uma cobrança no Asaas (a API recusa abaixo de R$ 5,00, conferido no sandbox). */
    public const MIN_CHARGE_VALUE = 5.0;

    /** Eventos do webhook do dono: o corpo só diz qual cobrança consultar. */
    public const WEBHOOK_EVENTS = [
        'PAYMENT_RECEIVED', 'PAYMENT_CONFIRMED', 'PAYMENT_OVERDUE', 'PAYMENT_DELETED', 'PAYMENT_RESTORED',
        'PAYMENT_REFUNDED', 'PAYMENT_REFUND_IN_PROGRESS', 'PAYMENT_CHARGEBACK_REQUESTED', 'PAYMENT_CHARGEBACK_DISPUTE',
        'PAYMENT_AWAITING_CHARGEBACK_REVERSAL',
    ];

    /** Status crus do Asaas (DELETED é o nosso nome para a cobrança removida, que a API devolve com deleted=true). */
    private const RAW_STATUSES = [
        'PENDING', 'AWAITING_RISK_ANALYSIS', 'RECEIVED', 'CONFIRMED', 'RECEIVED_IN_CASH', 'OVERDUE', 'DELETED',
        'REFUNDED', 'REFUND_REQUESTED', 'REFUND_IN_PROGRESS', 'CHARGEBACK_REQUESTED', 'CHARGEBACK_DISPUTE',
        'AWAITING_CHARGEBACK_REVERSAL',
    ];

    private const KEY_PREFIXES = ['$aact_hmlg_' => self::SANDBOX_URL, '$aact_prod_' => self::PRODUCTION_URL];

    private const TIMEOUT_SECONDS = 20;

    private const SEARCH_LIMIT = 100;

    private const TIME_ZONE = 'America/Sao_Paulo';

    /** Status HTTP da última chamada (0 = sem resposta: timeout, erro de rede ou sem chave). */
    private ?int $lastStatus = null;

    public function __construct(private Customer $owner) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'Asaas';
    }

    public function isConnected(): bool
    {
        return self::baseUrlFor($this->apiKey()) !== null;
    }

    public static function connection(): GatewayConnection
    {
        return GatewayConnection::ApiKey;
    }

    public function connectUrl(): ?string
    {
        return null;
    }

    /**
     * Confere a chave em GET /wallets (falha = não salva), configura o webhook da conta (só com https) e grava a
     * chave, a carteira e o token do webhook. Uma chave de outra conta apaga antes o webhook antigo.
     */
    public function connectWithApiKey(string $apiKey): bool
    {
        if (self::baseUrlFor($apiKey) === null) {
            return false;
        }

        $wallets = $this->send('GET', '/wallets', [], $apiKey);
        $walletId = (string) data_get($wallets, 'data.0.id', '');

        if ($walletId === '') {
            return false;
        }

        $account = $this->account();
        $previousKey = $account?->credential('api_key') ?? '';
        $sameAccount = $account !== null && (string) $account->external_account_id === $walletId;
        $webhook = $sameAccount
            ? ['webhook_token' => $account->credential('webhook_token') ?: null, 'webhook_id' => $account->credential('webhook_id') ?: null]
            : ['webhook_token' => null, 'webhook_id' => null];

        if (! $sameAccount && $previousKey !== '') {
            $this->deleteWebhook($previousKey, $account->credential('webhook_id'));
        }

        $webhook = $this->setUpWebhook($apiKey, $webhook['webhook_id']) ?? $webhook;

        GatewayAccount::storeApiKey($this->owner, self::KEY, $apiKey, $walletId, $webhook);

        return true;
    }

    /** Apaga o webhook da conta (melhor esforço) e as credenciais. */
    public function disconnect(): void
    {
        $account = $this->account();

        if ($account !== null && $account->credential('api_key') !== '') {
            $this->deleteWebhook($account->credential('api_key'), $account->credential('webhook_id'));
        }

        GatewayAccount::clearCredentials($this->owner, self::KEY);
    }

    /** Carteira da conta da chave conectada (gravada já na criação do pagamento como gateway_collector_id). */
    public function accountId(): ?string
    {
        $walletId = (string) $this->account()?->external_account_id;

        return $walletId !== '' ? $walletId : null;
    }

    public function supportsCheckout(): bool
    {
        return false;
    }

    /** O Asaas só cobra cliente com CPF: pede o documento até o comprador ter cliente nesta conta. */
    public function requiresBuyerDocument(Customer $buyer): bool
    {
        $account = $this->account();

        return $account === null || GatewayCustomer::externalIdFor($account, $buyer) === null;
    }

    /**
     * POST /payments (PIX, vencimento hoje) + GET /payments/{id}/pixQrCode. Reaproveita uma cobrança pendente com a
     * mesma referência; sem QR Code, a cobrança é removida (o comprador nunca a recebeu). A validade da reserva fica a
     * do pagamento local: o QR do Asaas vale meses depois do vencimento, e o Pix vencido é cancelado lá antes de liberar.
     */
    public function createPix(NumberPayment $payment, Raffle $raffle, Customer $buyer, ?string $buyerDocument = null): ?PixCharge
    {
        $this->lastStatus = 0;
        $account = $this->account();

        if ($account === null || ! $this->isConnected()) {
            return null;
        }

        if (round((float) $payment->amount, 2) < self::MIN_CHARGE_VALUE) {
            Log::warning('Asaas: valor abaixo do mínimo da cobrança', ['number_payment' => $payment->id]);

            return null;
        }

        $existing = $this->searchByReference($payment->externalReference());
        if ($existing === null) {
            return null;
        }

        $charge = collect($existing)->first(fn (GatewayPayment $attempt): bool => $attempt->rawStatus === 'PENDING');
        $chargeId = $charge?->id;

        if ($chargeId === null) {
            $chargeId = $this->createCharge($account, $payment, $raffle, $buyer, $buyerDocument);
        }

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

    public function createCheckout(NumberPayment $payment, Raffle $raffle): ?CheckoutLink
    {
        return null;
    }

    public function expireCheckout(string $referenceId): bool
    {
        return false;
    }

    public function fetchPayment(string $gatewayPaymentId): ?GatewayPayment
    {
        $data = $this->send('GET', '/payments/'.rawurlencode($gatewayPaymentId));

        return is_array($data) && isset($data['id']) ? $this->toPayment($data) : null;
    }

    public function findByReference(string $externalReference): ?GatewayPayment
    {
        $attempts = $this->searchByReference($externalReference) ?? [];
        $best = null;

        foreach ($attempts as $attempt) {
            if ($best === null || $attempt->status->rank() > $best->status->rank()) {
                $best = $attempt;
            }
        }

        return $best;
    }

    /** GET /payments?externalReference= (a API não lista as removidas), da mais recente para a mais antiga. */
    public function searchByReference(string $externalReference): ?array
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

        return array_map(fn (array $item): GatewayPayment => $this->toPayment($item), $attempts);
    }

    /** DELETE /payments/{id} e reconsulta (a cobrança removida volta com deleted=true = Cancelled). */
    public function cancelPayment(string $gatewayPaymentId): ?GatewayPayment
    {
        $deleted = $this->send('DELETE', '/payments/'.rawurlencode($gatewayPaymentId));

        if (data_get($deleted, 'deleted') !== true) {
            return null;
        }

        $payment = $this->fetchPayment($gatewayPaymentId);

        return $payment?->status === GatewayPaymentStatus::Cancelled ? $payment : null;
    }

    /**
     * Exige o header asaas-access-token igual ao authToken do webhook da conta (tempo constante). Sem webhook
     * configurado não há notificação legítima. Eventos PAYMENT_* com payment.id dizem qual cobrança consultar.
     */
    public function parseWebhook(Request $request): ?string
    {
        $expected = (string) $this->account()?->credential('webhook_token');
        $received = (string) $request->header('asaas-access-token', '');

        if ($expected === '' || $received === '' || ! hash_equals($expected, $received)) {
            throw new InvalidWebhookSignatureException('Token do webhook do Asaas inválido');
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

    public function flagRejectedCredentials(): void
    {
        if ($this->lastStatus === 401) {
            $this->account()?->forceFill(['token_error_at' => now()])->save();
        }
    }

    /** Status do Asaas no formato comum; desconhecido conta como pendente (nunca aprova nem libera). */
    public static function mapStatus(string $status): GatewayPaymentStatus
    {
        return match ($status) {
            'RECEIVED', 'CONFIRMED', 'RECEIVED_IN_CASH' => GatewayPaymentStatus::Approved,
            'OVERDUE' => GatewayPaymentStatus::Rejected,
            'DELETED' => GatewayPaymentStatus::Cancelled,
            'REFUNDED', 'REFUND_REQUESTED', 'REFUND_IN_PROGRESS' => GatewayPaymentStatus::Refunded,
            'CHARGEBACK_REQUESTED', 'CHARGEBACK_DISPUTE', 'AWAITING_CHARGEBACK_REVERSAL' => GatewayPaymentStatus::ChargedBack,
            default => GatewayPaymentStatus::Pending,
        };
    }

    public static function rawStatusesFor(GatewayPaymentStatus ...$statuses): array
    {
        return array_values(array_filter(self::RAW_STATUSES, fn (string $raw): bool => in_array(self::mapStatus($raw), $statuses, true)));
    }

    /** Endereço da API pelo prefixo da chave; null = chave vazia ou de formato desconhecido. */
    public static function baseUrlFor(string $apiKey): ?string
    {
        foreach (self::KEY_PREFIXES as $prefix => $url) {
            if (str_starts_with($apiKey, $prefix) && strlen($apiKey) > strlen($prefix)) {
                return $url;
            }
        }

        return null;
    }

    /** Endereço do webhook do dono; null quando o site não é https (o Asaas não entrega; vale o polling/comando). */
    public function webhookUrl(): ?string
    {
        $url = route('webhooks.gateway.owner', ['gateway' => self::KEY, 'owner' => $this->owner->id]);

        return str_starts_with($url, 'https://') ? $url : null;
    }

    /** Cliente do comprador na conta (cadastrado antes ou criado agora com o CPF) e a cobrança Pix dele. */
    private function createCharge(GatewayAccount $account, NumberPayment $payment, Raffle $raffle, Customer $buyer, ?string $buyerDocument): ?string
    {
        $customerId = GatewayCustomer::externalIdFor($account, $buyer);
        $remembered = $customerId !== null;

        if ($customerId === null) {
            if (! Cpf::isValid($buyerDocument)) {
                return null;
            }

            $created = $this->send('POST', '/customers', [
                'name' => Str::limit(trim((string) $buyer->name) ?: 'Comprador '.$buyer->id, 100, ''),
                'cpfCnpj' => Cpf::digits($buyerDocument),
                'externalReference' => 'buyer:'.$buyer->id,
                'notificationDisabled' => true,
            ]);
            $customerId = (string) data_get($created, 'id', '');

            if ($customerId === '') {
                return null;
            }

            GatewayCustomer::remember($account, $buyer, $customerId);
        }

        $charge = $this->send('POST', '/payments', [
            'customer' => $customerId,
            'billingType' => 'PIX',
            'value' => round((float) $payment->amount, 2),
            'dueDate' => now(self::TIME_ZONE)->format('Y-m-d'),
            'externalReference' => $payment->externalReference(),
            'description' => Str::limit('Rifa '.$raffle->title.': '.implode(',', $payment->numbers), 500, ''),
        ]);
        $chargeId = (string) data_get($charge, 'id', '');

        // Cliente lembrado que sumiu da conta: o próximo Pix pede o CPF de novo
        if ($chargeId === '' && $remembered && in_array($this->lastStatus, [400, 404], true)) {
            GatewayCustomer::query()->where('gateway_account_id', $account->id)->where('customer_id', $buyer->id)->delete();
        }

        return $chargeId !== '' ? $chargeId : null;
    }

    /**
     * Cria (ou atualiza, se já existe um apontando para cá) o webhook da conta com um authToken novo.
     * null = sem https ou a API falhou (fica o que já havia; a baixa segue pelo polling/comando).
     *
     * @return array{webhook_token: string, webhook_id: string}|null
     */
    private function setUpWebhook(string $apiKey, ?string $knownWebhookId): ?array
    {
        $url = $this->webhookUrl();
        if ($url === null) {
            return null;
        }

        $webhookId = (string) $knownWebhookId;
        if ($webhookId === '') {
            $list = $this->send('GET', '/webhooks', ['limit' => 100], $apiKey);
            $existing = collect((array) data_get($list, 'data', []))->first(fn ($item): bool => is_array($item) && ($item['url'] ?? null) === $url);
            $webhookId = (string) data_get($existing, 'id', '');
        }

        $token = bin2hex(random_bytes(32));
        $body = [
            'name' => Str::limit((string) config('app.name').' - baixa automática', 100, ''),
            'url' => $url,
            'email' => (string) ($this->owner->email ?: config('mail.from.address')),
            'enabled' => true,
            'interrupted' => false,
            'apiVersion' => 3,
            'authToken' => $token,
            'sendType' => 'SEQUENTIALLY',
            'events' => self::WEBHOOK_EVENTS,
        ];

        $saved = $webhookId !== ''
            ? $this->send('PUT', '/webhooks/'.rawurlencode($webhookId), $body, $apiKey)
            : null;

        // Webhook lembrado que não existe mais na conta: cria outro
        if ($saved === null && ($webhookId === '' || $this->lastStatus === 404)) {
            $saved = $this->send('POST', '/webhooks', $body, $apiKey);
        }

        $savedId = (string) data_get($saved, 'id', '');
        if ($savedId === '') {
            Log::warning('Asaas: webhook do dono não foi configurado; a baixa segue pela consulta periódica', ['owner' => $this->owner->id]);

            return null;
        }

        return ['webhook_token' => $token, 'webhook_id' => $savedId];
    }

    private function deleteWebhook(string $apiKey, string $webhookId): void
    {
        if ($webhookId !== '') {
            $this->send('DELETE', '/webhooks/'.rawurlencode($webhookId), [], $apiKey);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function toPayment(array $data): GatewayPayment
    {
        $rawStatus = (string) ($data['status'] ?? '');

        // Cobrança removida (DELETE) continua consultável com deleted=true e o status de antes
        if (($data['deleted'] ?? false) === true && self::mapStatus($rawStatus)->isOpen()) {
            $rawStatus = 'DELETED';
        }

        return new GatewayPayment(
            id: (string) $data['id'],
            status: self::mapStatus($rawStatus),
            rawStatus: $rawStatus,
            statusDetail: null,
            externalReference: isset($data['externalReference']) ? (string) $data['externalReference'] : null,
            amount: (float) ($data['value'] ?? 0),
            currency: NumberPayment::CURRENCY,
            collectorId: $this->accountId(),
            raw: $data,
            expired: $rawStatus === 'OVERDUE',
        );
    }

    private function account(): ?GatewayAccount
    {
        return GatewayAccount::of($this->owner, self::KEY);
    }

    private function apiKey(): string
    {
        return (string) $this->account()?->credential('api_key');
    }

    private function client(string $apiKey): PendingRequest
    {
        return Http::baseUrl((string) self::baseUrlFor($apiKey))
            ->withHeaders(['access_token' => $apiKey, 'User-Agent' => (Str::slug((string) config('app.name')) ?: 'rifa').'/1.0'])
            ->acceptJson()
            ->timeout(self::TIMEOUT_SECONDS);
    }

    /**
     * Corpo da resposta; null em falha (HTTP ≠ 2xx, timeout, sem chave), para não confundir erro com dado.
     * Nada do corpo vai para o log (pode ter dados do comprador); só o status e os códigos de erro.
     *
     * @param  array<string, mixed>  $data  query (GET/DELETE) ou corpo JSON (POST/PUT)
     * @return array<string, mixed>|null
     */
    private function send(string $method, string $uri, array $data = [], ?string $apiKey = null): ?array
    {
        $this->lastStatus = 0;
        $apiKey ??= $this->apiKey();

        if (self::baseUrlFor($apiKey) === null) {
            return null;
        }

        try {
            $client = $this->client($apiKey);
            $response = in_array($method, ['GET', 'DELETE'], true)
                ? $client->send($method, $uri, $data === [] ? [] : ['query' => $data])
                : $client->send($method, $uri, ['json' => $data]);
            $this->lastStatus = $response->status();

            if (! $response->successful()) {
                Log::warning('Asaas '.$method.' '.self::logUri($uri).' falhou', ['status' => $response->status(), 'errors' => self::errorCodes($response)]);

                return null;
            }

            return (array) $response->json();
        } catch (Throwable $e) {
            Log::error('Asaas '.$method.' '.self::logUri($uri).': '.class_basename($e));

            return null;
        }
    }

    /**
     * @return list<string>
     */
    private static function errorCodes(Response $response): array
    {
        return array_values(array_filter(array_map(
            fn ($error): string => is_array($error) ? (string) ($error['code'] ?? '') : '',
            (array) data_get($response->json(), 'errors', []),
        )));
    }

    /** Caminho sem ids (para agrupar no log). */
    private static function logUri(string $uri): string
    {
        return (string) preg_replace('#/(pay|cus)_[^/]+#', '/{id}', $uri);
    }
}
