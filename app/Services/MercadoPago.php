<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\NumberPayment;
use App\Models\PlatformSetting;
use App\Models\Raffle;
use App\Models\Transaction;
use App\Services\Gateways\PaymentGateways;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Integração com a API REST do Mercado Pago (substitui o SDK mercadopago/dx-php 2.x).
 */
class MercadoPago
{
    private const BASE_URL = 'https://api.mercadopago.com';

    /** Formato de data aceito pela API (ISO 8601 com milissegundos e fuso). */
    private const DATE_FORMAT = 'Y-m-d\TH:i:s.vP';

    /** Tentativas por página na busca por referência. */
    private const SEARCH_PAGE_SIZE = 50;

    /** Teto de páginas lidas na busca por referência (até 250 tentativas no mesmo link). */
    private const SEARCH_MAX_PAGES = 5;

    /** Status HTTP da última chamada (0 = sem resposta: timeout, erro de rede ou sem token). */
    private ?int $lastStatus = null;

    public function __construct(private ?string $accessToken = null)
    {
        $this->accessToken ??= config('services.mercadopago.access_token');
    }

    /** Status HTTP da última chamada à API (0 = sem resposta; null = nenhuma chamada). */
    public function lastStatus(): ?int
    {
        return $this->lastStatus;
    }

    /** A última chamada foi recusada por token inválido/revogado (401). */
    public function lastCallWasUnauthorized(): bool
    {
        return $this->lastStatus === 401;
    }

    /** O recurso consultado não existe nesta conta (404): não é falha da API. */
    public function lastCallWasNotFound(): bool
    {
        return $this->lastStatus === 404;
    }

    /** Instância usando o token do dono da rifa (pagamento dos colaboradores). */
    public static function forToken(?string $accessToken): self
    {
        return new self($accessToken);
    }

    public function configured(): bool
    {
        return ! empty($this->accessToken);
    }

    /** Valor que o dono paga à plataforma para liberar a rifa: tarifa menos o desconto do cupom aplicado. */
    public static function releaseAmount(Raffle $raffle): float
    {
        $fee = self::releaseFeeBeforeDiscount($raffle);

        return round(max(0, $fee - self::releaseDiscount($raffle, $fee)), 2);
    }

    /** Tarifa de liberação sem cupom (com mínimo e teto, ver PlatformSetting::releaseFee()). */
    public static function releaseFeeBeforeDiscount(Raffle $raffle): float
    {
        return PlatformSetting::releaseFee((int) $raffle->total_numbers, (float) $raffle->number_price, $raffle->currency);
    }

    /** Desconto do cupom aplicado na rifa (0 sem cupom ou com cupom desativado/vencido). */
    public static function releaseDiscount(Raffle $raffle, ?float $fee = null): float
    {
        return $raffle->usableCoupon()?->discountFor($fee ?? self::releaseFeeBeforeDiscount($raffle)) ?? 0.0;
    }

    /**
     * Cria um pagamento PIX para liberar a rifa.
     *
     * @return array{qr_code: string, qr_code_base64: string, amountTot: float, expires_at: ?string}
     */
    public function pixForRaffle(Raffle $raffle): array
    {
        $amount = self::releaseAmount($raffle);
        $result = ['qr_code' => '', 'qr_code_base64' => '', 'amountTot' => $amount, 'expires_at' => null];

        if (! $this->configured()) {
            return $result;
        }

        $customer = $raffle->customer;
        $names = explode(' ', trim((string) $customer?->name));

        $body = [
            'transaction_amount' => $amount,
            'description' => 'RIFA',
            'external_reference' => (string) $raffle->id,
            'payment_method_id' => 'pix',
            'binary_mode' => true,
            'payer' => [
                'email' => $customer?->email ?: 'sem-email@entreamigosrifa.com.br',
                'first_name' => $names[0] ?? '',
                'last_name' => end($names) ?: '',
            ],
        ];

        if ($url = self::notificationUrl()) {
            $body['notification_url'] = $url;
        }

        $data = $this->post('/v1/payments', $body);

        $result['qr_code'] = (string) data_get($data, 'point_of_interaction.transaction_data.qr_code', '');
        $result['qr_code_base64'] = (string) data_get($data, 'point_of_interaction.transaction_data.qr_code_base64', '');
        $result['expires_at'] = data_get($data, 'date_of_expiration') ?: null;

        return $result;
    }

    /**
     * Checkout Pro para liberar a rifa (pago pelo dono à plataforma).
     *
     * @return array{public_key: ?string, id_preference: ?string, link: ?string}
     */
    public function checkoutProForRaffle(Raffle $raffle, string $redirectPage, array $params = []): array
    {
        $query = 'redirectPage='.$redirectPage.(isset($params['link_share']) ? '&link_share='.$params['link_share'] : '');
        $back = url('/admin/payments/notificationMp').'?'.$query;

        // Um item com o total: o mínimo e o teto fazem o valor deixar de ser números × tarifa.
        $body = [
            'items' => [[
                'title' => $raffle->title,
                'quantity' => 1,
                'unit_price' => self::releaseAmount($raffle),
                'currency_id' => PlatformSetting::FEE_CURRENCY,
            ]],
            'back_urls' => [
                'success' => $back.'&status=mp_success',
                'failure' => $back.'&status=mp_failure',
                'pending' => $back.'&status=mp_pending',
            ],
            'external_reference' => (string) $raffle->id,
            'binary_mode' => true,
            'statement_descriptor' => 'ENTRE AMIGOS RIFA',
        ];

        $data = $this->createPreference($body, $redirectPage);

        return [
            'public_key' => config('services.mercadopago.public_key'),
            'id_preference' => data_get($data, 'id'),
            'link' => data_get($data, 'init_point'),
        ];
    }

    /**
     * Pix direto na conta do dono da rifa (token do dono) para os números do pagamento.
     * A aprovação chega pelo webhook do dono; o external_reference "np:{id}" aponta para o NumberPayment.
     *
     * @return array{id: ?string, status: ?string, qr_code: string, qr_code_base64: string, expires_at: ?string}
     */
    public function pixForNumbers(NumberPayment $payment, Raffle $raffle, Customer $buyer): array
    {
        $payer = self::buyerPayer($buyer);

        $body = [
            'transaction_amount' => round($payment->amount, 2),
            'description' => Str::limit('Rifa '.$raffle->title.': '.implode(',', $payment->numbers), 200, ''),
            'external_reference' => $payment->externalReference(),
            'payment_method_id' => 'pix',
            'date_of_expiration' => $payment->expires_at?->format(self::DATE_FORMAT),
            'payer' => [
                'email' => $payer['email'] ?? 'colaborador'.$buyer->id.'@entreamigosrifa.com.br',
                'first_name' => $payer['name'] ?? '',
                'last_name' => $payer['surname'] ?? '',
            ],
            // Dados extras pesam a favor na análise antifraude do Mercado Pago (menos recusas e bloqueios)
            'additional_info' => array_filter([
                'items' => [self::numbersItem($payment, $raffle)],
                'payer' => array_filter([
                    'first_name' => $payer['name'] ?? null,
                    'last_name' => $payer['surname'] ?? null,
                    'phone' => $payer['phone'] ?? null,
                ]) ?: null,
                'ip_address' => request()->ip(),
            ]),
        ];

        if ($url = self::ownerNotificationUrl($raffle->customer)) {
            $body['notification_url'] = $url;
        }

        // Chave determinística: um reenvio da mesma criação devolve o mesmo pagamento em vez de cobrar de novo
        $data = $this->post('/v1/payments', array_filter($body, fn ($value) => $value !== null), $payment->externalReference());

        return [
            'id' => isset($data['id']) ? (string) $data['id'] : null,
            'status' => data_get($data, 'status'),
            'qr_code' => (string) data_get($data, 'point_of_interaction.transaction_data.qr_code', ''),
            'qr_code_base64' => (string) data_get($data, 'point_of_interaction.transaction_data.qr_code_base64', ''),
            'expires_at' => data_get($data, 'date_of_expiration') ?: null,
        ];
    }

    /**
     * Checkout Pro (cartão, saldo, Pix) para o colaborador pagar os números ao dono da rifa (token do dono).
     *
     * A preferência expira junto com o NumberPayment (expires_at), para não ser paga depois de substituída.
     *
     * @return array{id_preference: ?string, link: ?string}
     */
    public function checkoutProForNumbers(NumberPayment $payment, Raffle $raffle): array
    {
        $back = url('/checkoutFinish/'.$raffle->share_code).'?number_payment='.$payment->id;

        // Sem binary_mode: o antifraude pode mandar o cartão para análise (in_process) em vez de recusar na hora.
        // A reserva já espera essa análise (NumberPayment::isInReview).
        $body = [
            'items' => [self::numbersItem($payment, $raffle) + ['currency_id' => 'BRL']],
            'back_urls' => [
                'success' => $back.'&status_sys=mp_success',
                'failure' => $back.'&status_sys=mp_failure',
                'pending' => $back.'&status_sys=mp_pending',
            ],
            'external_reference' => $payment->externalReference(),
            'statement_descriptor' => 'ENTRE AMIGOS RIFA',
            'auto_return' => 'approved',
        ];

        $payer = $payment->customer ? self::buyerPayer($payment->customer) : [];
        if ($payer !== []) {
            $body['payer'] = array_filter([
                'name' => $payer['name'] ?? null,
                'surname' => $payer['surname'] ?? null,
                'email' => $payer['email'] ?? null,
                'phone' => $payer['phone'] ?? null,
            ]);
        }

        if ($payment->expires_at) {
            $body['expires'] = true;
            $body['expiration_date_from'] = now()->subMinute()->format(self::DATE_FORMAT);
            $body['expiration_date_to'] = $payment->expires_at->format(self::DATE_FORMAT);
        }

        // auto_return exige back_url de sucesso pública; localmente (http) é removido
        if (! str_starts_with($back, 'https://')) {
            unset($body['auto_return']);
        }

        if ($url = self::ownerNotificationUrl($raffle->customer)) {
            $body['notification_url'] = $url;
        }

        $data = $this->post('/checkout/preferences', $body, $payment->externalReference());

        return ['id_preference' => isset($data['id']) ? (string) $data['id'] : null, 'link' => data_get($data, 'init_point')];
    }

    /**
     * Dados reais do comprador para o antifraude (só o que existe; e-mail inventado fica de fora).
     *
     * @return array{name?: string, surname?: string, email?: string, phone?: array{area_code: string, number: string}}
     */
    private static function buyerPayer(Customer $buyer): array
    {
        $names = preg_split('/\s+/', trim((string) $buyer->name), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $phone = Customer::onlyDigitsPhone($buyer->phone);
        $email = (string) $buyer->email;

        return array_filter([
            'name' => $names[0] ?? null,
            'surname' => count($names) > 1 ? end($names) : null,
            'email' => filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : null,
            'phone' => strlen($phone) >= 10 ? ['area_code' => substr($phone, 0, 2), 'number' => substr($phone, 2)] : null,
        ]);
    }

    /**
     * Item dos números no formato do Mercado Pago.
     *
     * @return array{id: string, title: string, description: string, quantity: int, unit_price: float}
     */
    private static function numbersItem(NumberPayment $payment, Raffle $raffle): array
    {
        return [
            'id' => 'rifa-'.$raffle->id,
            'title' => 'Compra de Números',
            'description' => Str::limit('Rifa '.$raffle->title.': '.implode(',', $payment->numbers), 250, ''),
            'quantity' => count($payment->numbers),
            'unit_price' => (float) $raffle->number_price,
        ];
    }

    /**
     * Cancela no Mercado Pago um pagamento ainda não pago (Pix substituído ou já coberto por outro pagamento).
     * Retorna o pagamento atualizado; null quando o cancelamento falhou (ex.: já foi pago) — confira com getPayment().
     */
    public function cancelPayment(string $mpPaymentId): ?array
    {
        return $this->put('/v1/payments/'.$mpPaymentId, ['status' => 'cancelled']);
    }

    /** Expira a preferência do Checkout Pro agora (o link deixa de aceitar pagamentos). */
    public function expirePreference(string $preferenceId): bool
    {
        return $this->put('/checkout/preferences/'.$preferenceId, [
            'expires' => true,
            'expiration_date_to' => now()->format(self::DATE_FORMAT),
        ]) !== null;
    }

    /**
     * Pagamento com o external_reference informado (aprovado, se houver; senão o mais recente).
     * Usado quando ainda não se sabe o id do pagamento (Checkout Pro antes do webhook).
     * Retorna [] quando não há pagamento e null quando a API falhou (o chamador não deve concluir nada).
     */
    public function findPaymentByReference(string $externalReference): ?array
    {
        $results = $this->searchPaymentsByReference($externalReference);

        if ($results === null) {
            return null;
        }

        if ($results === []) {
            return [];
        }

        // Mais relevante primeiro; no empate fica a mais recente (a busca vem em ordem decrescente de criação)
        $best = $results[0];
        foreach ($results as $result) {
            if (self::attemptRank($result) > self::attemptRank($best)) {
                $best = $result;
            }
        }

        return $best;
    }

    /**
     * Todas as tentativas de pagamento com o external_reference informado, da mais recente para a mais antiga
     * (o Checkout Pro aceita várias no mesmo link). [] quando não há nenhuma; null quando a API falhou.
     *
     * @return list<array<string, mixed>>|null
     */
    public function searchPaymentsByReference(string $externalReference): ?array
    {
        $results = [];

        for ($page = 0; $page < self::SEARCH_MAX_PAGES; $page++) {
            $data = $this->get('/v1/payments/search', [
                'external_reference' => $externalReference,
                'sort' => 'date_created',
                'criteria' => 'desc',
                'limit' => self::SEARCH_PAGE_SIZE,
                'offset' => $page * self::SEARCH_PAGE_SIZE,
            ]);

            // Página que falhou: sem a lista completa não se conclui nada (uma tentativa aprovada pode estar nela)
            if ($data === null) {
                return null;
            }

            $pageResults = array_values(array_filter((array) data_get($data, 'results', []), 'is_array'));
            array_push($results, ...$pageResults);

            $total = data_get($data, 'paging.total');
            $fetched = ($page + 1) * self::SEARCH_PAGE_SIZE;
            if (count($pageResults) < self::SEARCH_PAGE_SIZE || (is_numeric($total) && $fetched >= (int) $total)) {
                break;
            }
        }

        return $results;
    }

    /**
     * Id da conta Mercado Pago dona do token (GET /users/me). null quando a consulta falhou (token inválido, erro de rede).
     */
    public function currentUserId(): ?string
    {
        $id = data_get($this->get('/users/me'), 'id');

        return is_scalar($id) && (string) $id !== '' ? Str::limit((string) $id, 30, '') : null;
    }

    /**
     * Token manual (sem OAuth): grava em mp_user_id a conta dona do token, para conferir o recebedor e reconhecer os
     * pendentes da mesma conta. Retorna se a conta ficou conhecida (false: sem token manual ou a consulta falhou).
     */
    public static function rememberManualAccount(Customer $owner): bool
    {
        $token = $owner->settingsArray()['payments']['mercado_pago']['access_token'];

        if ($owner->hasMercadoPagoConnected() || $token === '') {
            return false;
        }

        $userId = self::forToken($token)->currentUserId();
        if ($userId === null) {
            return false;
        }

        $owner->forceFill(['mp_user_id' => $userId])->save();

        return true;
    }

    /**
     * Relevância de uma tentativa de pagamento da mesma referência: aprovada (dinheiro recebido) > estornada/contestada
     * (desfaz uma aprovação) > em análise (ainda pode aprovar) > encerrada sem pagar.
     *
     * @param  array<string, mixed>  $payment
     */
    public static function attemptRank(array $payment): int
    {
        return match ((string) data_get($payment, 'status', '')) {
            'approved' => 4,
            'refunded', 'charged_back' => 3,
            'pending', 'in_process', 'authorized', 'in_mediation' => 2,
            default => 1,
        };
    }

    /** Webhook dos pagamentos recebidos na conta do dono (o Mercado Pago só aceita https). */
    public static function ownerNotificationUrl(?Customer $owner): ?string
    {
        if (! $owner) {
            return null;
        }

        $url = route('webhooks.mercadopago.owner', ['owner' => $owner->id]);

        return str_starts_with($url, 'https://') ? $url : null;
    }

    /** Pagamento na API; null quando a API falhou (erro HTTP, timeout ou sem token). */
    public function getPayment(string|int $paymentId): ?array
    {
        return $this->get('/v1/payments/'.$paymentId);
    }

    /**
     * Procura um pagamento aprovado para a rifa; se existir, registra a transação e libera a rifa.
     */
    public function syncApprovedPayment(Raffle $raffle): bool
    {
        $data = $this->get('/v1/payments/search', [
            'status' => 'approved',
            'sort' => 'date_created',
            'criteria' => 'asc',
            'external_reference' => $raffle->id,
        ]);

        $payment = data_get($data, 'results.0');
        if (! $payment || data_get($payment, 'status') !== 'approved') {
            return false;
        }

        self::approveRaffle($raffle, (string) $payment['id'], $payment['transaction_details'] ?? []);

        return true;
    }

    /** Registra a transação aprovada e muda a rifa para "em andamento". */
    public static function approveRaffle(Raffle $raffle, string $paymentId, array $data): void
    {
        Transaction::query()->firstOrCreate(
            ['raffle_id' => $raffle->id, 'gateway_reference' => $paymentId],
            ['gateway' => 'MP', 'status' => 'approved', 'payload' => json_encode($data)]
        );

        $raffle->update(['status' => Raffle::STATUS_ACTIVE]);
    }

    /** O Mercado Pago só aceita notification_url pública (https). */
    public static function notificationUrl(string $query = ''): ?string
    {
        $url = url('/admin/payments/notificationMp').($query ? '?'.$query : '');

        return str_starts_with($url, 'https://') ? $url : null;
    }

    private function createPreference(array $body, string $redirectPage): ?array
    {
        $body['auto_return'] = 'approved';

        // auto_return exige back_url de sucesso pública; localmente (http) é removido
        if (! str_starts_with((string) $body['back_urls']['success'], 'https://')) {
            unset($body['auto_return']);
        }

        if ($url = self::notificationUrl('redirectPage='.$redirectPage)) {
            $body['notification_url'] = $url;
        }

        return $this->post('/checkout/preferences', $body);
    }

    private function client(): PendingRequest
    {
        return Http::baseUrl(self::BASE_URL)->withToken((string) $this->accessToken)->acceptJson()->timeout(20);
    }

    /**
     * Corpo da resposta; null em falha (HTTP ≠ 2xx, timeout, sem token), para não confundir erro com dado.
     * $idempotencyKey fixo faz o Mercado Pago devolver o mesmo recurso num reenvio; sem ele, uma chave aleatória.
     */
    private function post(string $uri, array $body, ?string $idempotencyKey = null): ?array
    {
        return $this->send('POST', $uri, $body, $idempotencyKey ?? (string) Str::uuid());
    }

    /** Corpo da resposta; null em falha (HTTP ≠ 2xx, timeout, sem token). */
    private function put(string $uri, array $body): ?array
    {
        return $this->send('PUT', $uri, $body, (string) Str::uuid());
    }

    private function send(string $method, string $uri, array $body, string $idempotencyKey): ?array
    {
        $this->lastStatus = 0;
        if (! $this->configured()) {
            return null;
        }

        try {
            $response = $this->client()->withHeaders(['X-Idempotency-Key' => $idempotencyKey])->send($method, $uri, ['json' => $body]);
            $this->lastStatus = $response->status();
            if (! $response->successful()) {
                Log::warning('Mercado Pago '.$method.' '.$uri.' falhou', ['status' => $response->status(), 'error' => data_get($response->json(), 'message')]);

                return null;
            }

            return (array) $response->json();
        } catch (Throwable $e) {
            Log::error('Mercado Pago '.$method.' '.$uri.': '.$e->getMessage());

            return null;
        }
    }

    /** Corpo da resposta; null em falha (HTTP ≠ 2xx, timeout, sem token), para não confundir erro com dado. */
    private function get(string $uri, array $query = []): ?array
    {
        $this->lastStatus = 0;
        if (! $this->configured()) {
            return null;
        }

        try {
            $response = $this->client()->get($uri, $query);
            $this->lastStatus = $response->status();
            if (! $response->successful()) {
                Log::warning('Mercado Pago GET '.$uri.' falhou', ['status' => $response->status()]);

                return null;
            }

            return (array) $response->json();
        } catch (Throwable $e) {
            Log::error('Mercado Pago GET '.$uri.': '.$e->getMessage());

            return null;
        }
    }

    public static function ownerToken(?Customer $owner): string
    {
        return $owner ? $owner->mercadoPagoToken() : '';
    }

    /** Rifa em andamento, não suspensa e em reais (o Pix e o Checkout Pro do dono só cobram em BRL). */
    public static function isPayableRaffle(?Raffle $raffle): bool
    {
        $currency = $raffle?->currency ?: config('rifa.default_currency');

        return $raffle !== null && $raffle->isOpenForSale() && $currency === NumberPayment::CURRENCY;
    }

    /** Pix automático na conta do dono: rifa pagável e dono com um gateway conectado. Senão a página cai no Pix manual. */
    public static function acceptsNumberPayments(?Raffle $raffle): bool
    {
        return app(PaymentGateways::class)->forRaffle($raffle) !== null;
    }
}
