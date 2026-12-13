<?php

namespace App\Services\Gateways;

use App\Models\Customer;
use App\Models\GatewayAccount;
use App\Models\NumberPayment;
use App\Models\Raffle;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Stripe do dono no contrato comum: Pix (PaymentIntent confirmado no servidor) e cartão (Checkout Session), conectado
 * pela chave secreta (sk_) ou restrita (rk_) que o dono cola em Configurações > Pagamentos.
 *
 * Os dois levam metadata.reference = "np:{id}" no PaymentIntent, que é o pagamento consultado (GatewayPayment.id = pi_).
 * Um PaymentIntent só é visível pela chave da conta em que nasceu, então collectorId = conta (acct_) da chave do dono.
 * Com APP_URL https, o endpoint do webhook é criado na conta ao conectar e o segredo (whsec_) fica nas credenciais;
 * sem https, o dono cadastra a URL no painel do Stripe e cola o segredo. O webhook sem assinatura válida é recusado.
 */
class StripeGateway implements AcceptsWebhookSecret, PaymentGateway
{
    public const KEY = 'stripe';

    public const MIN_CHARGE_VALUE = StripePaymentIntents::MIN_CHARGE_VALUE;

    /** Validade do Pix quando o pagamento local não tem vencimento. */
    private const PIX_DEFAULT_EXPIRES_SECONDS = 1800;

    /** A Checkout Session vale de 30 minutos a 24 horas depois de criada (com folga para o relógio). */
    private const CHECKOUT_MIN_SECONDS = 1860;

    private const CHECKOUT_MAX_SECONDS = 86100;

    private const WEBHOOK_SECRET_PREFIX = 'whsec_';

    /** Última chamada à API (lastCallFailed e flagRejectedCredentials olham o status dela). */
    private ?StripeApi $lastApi = null;

    public function __construct(private Customer $owner) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'Stripe';
    }

    public function isConnected(): bool
    {
        return StripeApi::isSecretKey($this->secretKey());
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
     * Confere a chave em GET /account (falha = não salva), cria ou atualiza o endpoint do webhook na conta (só com
     * https) e grava a chave, a conta e o segredo do webhook. Uma chave de outra conta apaga antes o endpoint antigo.
     */
    public function connectWithApiKey(string $apiKey): bool
    {
        if (! StripeApi::isSecretKey($apiKey)) {
            return false;
        }

        $accountId = (string) data_get($this->api($apiKey)->send('GET', '/account'), 'id', '');

        if (! str_starts_with($accountId, 'acct_')) {
            return false;
        }

        $account = $this->account();
        $previousKey = (string) $account?->credential('api_key');
        $sameAccount = $account !== null && (string) $account->external_account_id === $accountId;
        $known = $sameAccount
            ? [
                'webhook_id' => $account->credential('webhook_id') ?: null,
                'webhook_secret' => $account->credential('webhook_secret') ?: null,
                'pix_requires_tax_id' => $account->credential('pix_requires_tax_id') ?: null,
            ]
            : ['webhook_id' => null, 'webhook_secret' => null, 'pix_requires_tax_id' => null];

        if (! $sameAccount && StripeApi::isSecretKey($previousKey)) {
            $this->deleteWebhookEndpoint($previousKey, (string) $account->credential('webhook_id'));
        }

        $webhook = $this->setUpWebhookEndpoint($apiKey, $known['webhook_id'], $known['webhook_secret']);

        GatewayAccount::storeApiKey($this->owner, self::KEY, $apiKey, $accountId, array_filter(
            array_merge($known, $webhook ?? []),
            fn (?string $value): bool => $value !== null,
        ));

        return true;
    }

    /** Remove o endpoint do webhook da conta (melhor esforço) e apaga as credenciais. */
    public function disconnect(): void
    {
        $account = $this->account();

        if ($account !== null && StripeApi::isSecretKey($account->credential('api_key'))) {
            $this->deleteWebhookEndpoint($account->credential('api_key'), $account->credential('webhook_id'));
        }

        GatewayAccount::clearCredentials($this->owner, self::KEY);
    }

    /** Conta (acct_) da chave conectada, gravada na criação do pagamento como gateway_collector_id. */
    public function accountId(): ?string
    {
        $accountId = (string) $this->account()?->external_account_id;

        return $accountId !== '' ? $accountId : null;
    }

    public function supportsCheckout(): bool
    {
        return true;
    }

    /**
     * O Pix do Stripe não pede CPF, a não ser que a conta já tenha recusado um Pix sem ele (billing_details.tax_id):
     * daí em diante o checkout pede o documento, que segue só para o Stripe.
     */
    public function requiresBuyerDocument(Customer $buyer): bool
    {
        return $this->account()?->credential('pix_requires_tax_id') === '1';
    }

    /**
     * PaymentIntent Pix confirmado no servidor, com a validade da reserva (60 s a 14 dias). Reaproveita o pendente do
     * mesmo pagamento e cancela os vencidos ou de outro valor. Se o Stripe recusar por falta do CPF, a conta passa a
     * pedi-lo nos próximos Pix.
     */
    public function createPix(NumberPayment $payment, Raffle $raffle, Customer $buyer, ?string $buyerDocument = null): ?PixCharge
    {
        $amount = round((float) $payment->amount, 2);
        $api = $this->api();

        if (! $this->isConnected()) {
            return null;
        }

        if ($amount < self::MIN_CHARGE_VALUE) {
            Log::warning('Stripe: valor abaixo do mínimo da cobrança', ['number_payment' => $payment->id]);

            return null;
        }

        $methodData = ['type' => 'pix'];
        if ($buyerDocument !== null && $buyerDocument !== '') {
            $methodData['billing_details'] = ['tax_id' => $buyerDocument];
        }

        $intents = new StripePaymentIntents($api);
        $intent = $intents->pixIntent(
            $payment->externalReference(),
            StripePaymentIntents::cents($amount),
            $payment->expires_at !== null ? (int) now()->diffInSeconds($payment->expires_at, false) : self::PIX_DEFAULT_EXPIRES_SECONDS,
            $this->description($payment, $raffle),
            $methodData,
            'np-pix-',
        );

        if ($intent === null && str_contains($api->lastErrorParam(), 'tax_id')) {
            $this->account()?->mergeCredentials(['pix_requires_tax_id' => '1']);
        }

        return $intent !== null ? $intents->pixCharge($intent) : null;
    }

    /**
     * Checkout Session (cartão) no valor dos números, que vence junto com o pagamento local (entre 30 min e 24 h, limites
     * do Stripe). Uma sessão por pagamento (Idempotency-Key). O retorno leva o id da sessão, que fetchPayment resolve no
     * PaymentIntent; desistir volta para a página da rifa.
     */
    public function createCheckout(NumberPayment $payment, Raffle $raffle): ?CheckoutLink
    {
        $amount = round((float) $payment->amount, 2);

        if (! $this->isConnected() || $amount < self::MIN_CHARGE_VALUE) {
            return null;
        }

        $reference = $payment->externalReference();
        $description = $this->description($payment, $raffle);
        $back = url('/checkoutFinish/'.$raffle->share_code).'?number_payment='.$payment->id;
        $seconds = $payment->expires_at !== null ? (int) now()->diffInSeconds($payment->expires_at, false) : self::CHECKOUT_MAX_SECONDS;

        $data = $this->api()->send('POST', '/checkout/sessions', [
            'mode' => 'payment',
            'payment_method_types' => ['card'],
            'line_items' => [[
                'quantity' => 1,
                'price_data' => [
                    'currency' => 'brl',
                    'unit_amount' => StripePaymentIntents::cents($amount),
                    'product_data' => ['name' => $description],
                ],
            ]],
            'success_url' => $back.'&status_sys=mp_success&payment_id={CHECKOUT_SESSION_ID}',
            'cancel_url' => url('/share/'.$raffle->share_code),
            'expires_at' => now()->addSeconds(max(self::CHECKOUT_MIN_SECONDS, min(self::CHECKOUT_MAX_SECONDS, $seconds)))->getTimestamp(),
            'metadata' => ['reference' => $reference],
            'payment_intent_data' => [
                'description' => $description,
                'metadata' => ['reference' => $reference],
            ],
        ], 'np-checkout-'.$payment->id);

        $url = (string) data_get($data, 'url', '');
        $sessionId = (string) data_get($data, 'id', '');

        return $url !== '' && str_starts_with($sessionId, 'cs_') ? new CheckoutLink(id: $sessionId, url: $url) : null;
    }

    /**
     * POST /checkout/sessions/{id}/expire. Se o Stripe recusar porque a sessão já foi paga ou já venceu, ela também não
     * aceita mais pagamento: conta como encerrada.
     */
    public function expireCheckout(string $referenceId): bool
    {
        if (! str_starts_with($referenceId, 'cs_')) {
            return false;
        }

        $uri = '/checkout/sessions/'.rawurlencode($referenceId);

        if ($this->api()->send('POST', $uri.'/expire') !== null) {
            return true;
        }

        return in_array(data_get($this->api()->send('GET', $uri), 'status'), ['expired', 'complete'], true);
    }

    /** PaymentIntent (pi_) com a última cobrança; o id da Checkout Session (cs_) segue para o PaymentIntent dela. */
    public function fetchPayment(string $gatewayPaymentId): ?GatewayPayment
    {
        $data = (new StripePaymentIntents($this->api()))->fetch($gatewayPaymentId);

        return $data !== null ? StripePaymentIntents::toPayment($data, $this->accountId()) : null;
    }

    public function findByReference(string $externalReference): ?GatewayPayment
    {
        $best = null;

        foreach ($this->searchByReference($externalReference) ?? [] as $attempt) {
            if ($best === null || $attempt->status->rank() > $best->status->rank()) {
                $best = $attempt;
            }
        }

        return $best;
    }

    /**
     * Busca por metadata com a última cobrança expandida (estorno e disputa). Um pago que venha sem a cobrança é
     * reconsultado pelo id: nunca conta como aprovado sem conferir estorno e disputa.
     */
    public function searchByReference(string $externalReference): ?array
    {
        $intents = new StripePaymentIntents($this->api());
        $found = $intents->search($externalReference, true);

        if ($found === null) {
            return null;
        }

        $attempts = [];
        foreach ($found as $data) {
            if (($data['status'] ?? null) === 'succeeded' && ! is_array($data['latest_charge'] ?? null)) {
                $data = $intents->fetch((string) $data['id']);

                if ($data === null) {
                    return null;
                }
            }

            $attempts[] = StripePaymentIntents::toPayment($data, $this->accountId());
        }

        return $attempts;
    }

    /** POST /payment_intents/{id}/cancel; o Stripe recusa cancelar um pago (null). */
    public function cancelPayment(string $gatewayPaymentId): ?GatewayPayment
    {
        $data = (new StripePaymentIntents($this->api()))->cancel($gatewayPaymentId);

        if ($data === null) {
            return null;
        }

        $payment = StripePaymentIntents::toPayment($data, $this->accountId());

        return $payment->status === GatewayPaymentStatus::Cancelled ? $payment : null;
    }

    /** Exige o Stripe-Signature válido com o segredo do webhook da conta; sem segredo não há notificação legítima. */
    public function parseWebhook(Request $request): ?string
    {
        return StripePaymentIntents::paymentIntentIdFromWebhook($request, (string) $this->account()?->credential('webhook_secret'), 'Assinatura do webhook do Stripe (dono) inválida');
    }

    public function lastCallFailed(): bool
    {
        $status = $this->lastApi?->lastStatus();

        return $status !== null && ($status < 200 || $status >= 300) && $status !== 404;
    }

    /** Chave revogada ou apagada no Stripe (401): avisa o dono para conectar de novo. */
    public function flagRejectedCredentials(): void
    {
        if ($this->lastApi?->lastStatus() === 401) {
            $this->account()?->forceFill(['token_error_at' => now()])->save();
        }
    }

    public static function mapStatus(string $status): GatewayPaymentStatus
    {
        return StripePaymentIntents::mapStatus($status);
    }

    public static function rawStatusesFor(GatewayPaymentStatus ...$statuses): array
    {
        return array_values(array_filter(
            StripePaymentIntents::RAW_STATUSES,
            fn (string $raw): bool => in_array(self::mapStatus($raw), $statuses, true),
        ));
    }

    /** Endereço do webhook do dono (com ou sem https). */
    public function webhookEndpointUrl(): string
    {
        return route('webhooks.gateway.owner', ['gateway' => self::KEY, 'owner' => $this->owner->id]);
    }

    /** Com o endpoint criado na conta não há o que cadastrar; sem ele, a URL vai para o painel do Stripe. */
    public function manualWebhookUrl(): ?string
    {
        $account = $this->account();

        return $this->isConnected() && $account?->credential('webhook_id') === '' ? $this->webhookEndpointUrl() : null;
    }

    public function webhookEvents(): array
    {
        return StripePaymentIntents::WEBHOOK_EVENTS;
    }

    public function hasWebhookSecret(): bool
    {
        return str_starts_with((string) $this->account()?->credential('webhook_secret'), self::WEBHOOK_SECRET_PREFIX);
    }

    public function storeWebhookSecret(string $secret): bool
    {
        $secret = trim($secret);
        $account = $this->account();

        if ($account === null || ! $this->isConnected() || ! str_starts_with($secret, self::WEBHOOK_SECRET_PREFIX)
            || strlen($secret) <= strlen(self::WEBHOOK_SECRET_PREFIX) || strlen($secret) > 255) {
            return false;
        }

        $account->mergeCredentials(['webhook_secret' => $secret]);

        return true;
    }

    /**
     * Atualiza o endpoint conhecido (mantém o segredo, que o Stripe só mostra na criação) ou cria um novo e guarda o
     * segredo devolvido. Endpoints antigos com a mesma URL, de segredo desconhecido, são removidos antes.
     * null = sem https ou a API falhou (fica o que já havia; a baixa segue pela consulta periódica).
     *
     * @return array{webhook_id: string, webhook_secret: string}|null
     */
    private function setUpWebhookEndpoint(string $apiKey, ?string $knownId, ?string $knownSecret): ?array
    {
        $url = $this->webhookEndpointUrl();

        if (! str_starts_with($url, 'https://')) {
            return null;
        }

        $body = [
            'url' => $url,
            'enabled_events' => StripePaymentIntents::WEBHOOK_EVENTS,
            'description' => Str::limit((string) config('app.name').' - baixa automática', 100, ''),
        ];

        if ((string) $knownId !== '' && str_starts_with((string) $knownSecret, self::WEBHOOK_SECRET_PREFIX)) {
            $api = $this->api($apiKey);
            $updated = $api->send('POST', '/webhook_endpoints/'.rawurlencode((string) $knownId), $body + ['disabled' => 'false']);

            if (data_get($updated, 'id') === $knownId) {
                return ['webhook_id' => (string) $knownId, 'webhook_secret' => (string) $knownSecret];
            }

            if (! $api->lastCallWasNotFound()) {
                Log::warning('Stripe: webhook do dono não foi atualizado; a baixa segue pela consulta periódica', ['owner' => $this->owner->id]);

                return null;
            }
        }

        $list = $this->api($apiKey)->send('GET', '/webhook_endpoints', ['limit' => 100]);
        foreach ((array) data_get($list, 'data', []) as $endpoint) {
            if (is_array($endpoint) && ($endpoint['url'] ?? null) === $url && isset($endpoint['id'])) {
                $this->deleteWebhookEndpoint($apiKey, (string) $endpoint['id']);
            }
        }

        $created = $this->api($apiKey)->send('POST', '/webhook_endpoints', $body, 'np-webhook-'.$this->owner->id.'-'.hash('sha256', $apiKey.'|'.json_encode((array) data_get($list, 'data', []))));
        $createdId = (string) data_get($created, 'id', '');
        $secret = (string) data_get($created, 'secret', '');

        if ($createdId === '' || ! str_starts_with($secret, self::WEBHOOK_SECRET_PREFIX)) {
            Log::warning('Stripe: webhook do dono não foi criado; a baixa segue pela consulta periódica', ['owner' => $this->owner->id]);

            return null;
        }

        return ['webhook_id' => $createdId, 'webhook_secret' => $secret];
    }

    private function deleteWebhookEndpoint(string $apiKey, string $endpointId): void
    {
        if (str_starts_with($endpointId, 'we_')) {
            $this->api($apiKey)->send('DELETE', '/webhook_endpoints/'.rawurlencode($endpointId));
        }
    }

    private function description(NumberPayment $payment, Raffle $raffle): string
    {
        return Str::limit('Rifa '.$raffle->title.': '.implode(',', (array) $payment->numbers), 250, '');
    }

    private function account(): ?GatewayAccount
    {
        return GatewayAccount::of($this->owner, self::KEY);
    }

    private function secretKey(): string
    {
        return (string) $this->account()?->credential('api_key');
    }

    /** Cliente da API com a chave informada (ou a do dono); vira a "última chamada" de lastCallFailed. */
    private function api(?string $secretKey = null): StripeApi
    {
        return $this->lastApi = new StripeApi($secretKey ?? $this->secretKey());
    }
}
