<?php

namespace App\Services;

use App\Exceptions\GatewayUnavailableException;
use App\Models\Customer;
use App\Models\NumberPayment;
use App\Models\Raffle;
use App\Models\RaffleNumberEvent;
use App\Services\Gateways\GatewayPayment;
use App\Services\Gateways\GatewayPaymentStatus;
use App\Services\Gateways\MercadoPagoGateway;
use App\Services\Gateways\PaymentGateway;
use App\Services\Gateways\PaymentGateways;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Baixa automática dos pagamentos de números recebidos na conta do dono da rifa, em qualquer gateway do registro.
 *
 * O status é sempre lido da API do gateway com as credenciais do dono (nunca do corpo do webhook ou da query string)
 * e a decisão olha só o status comum (GatewayPaymentStatus); o status cru fica em gateway_status para exibir.
 * Cada pagamento é consultado no gateway em que foi criado (number_payments.gateway).
 * Usado pelo webhook, pela consulta da página (polling) e pelo comando agendado payments:sync-pending.
 * O que foge do normal (número perdido, rifa encerrada, pagamento duplicado, estorno, valor errado)
 * fica gravado em issue/issue_numbers para o dono ver.
 * Pagamento que termina sem pagar (confirmado pela API) libera a reserva dos números (releaseIfUnpaid).
 *
 * Tentativa consultada: GatewayPayment; false = a API respondeu que não há nenhuma; null = a API falhou (nada muda).
 */
final class NumberPaymentSync
{
    /** Intervalo mínimo entre consultas à API para o mesmo pagamento (polling da página). */
    public const CHECK_INTERVAL_SECONDS = 15;

    /** Duração máxima da trava do comprador durante a baixa (mesma da criação de cobrança). */
    private const BUYER_LOCK_SECONDS = 30;

    /** Segundos que a liberação automática espera a criação de cobrança do mesmo comprador terminar. */
    private const RELEASE_LOCK_WAIT_SECONDS = 5;

    public function __construct(private RaffleNumbers $raffleNumbers, private PaymentGateways $gateways) {}

    /**
     * Notificação de pagamento do webhook do dono no gateway informado. Retorna o NumberPayment atualizado, se for nosso;
     * null quando o pagamento não é nosso (inclusive "não encontrado" na conta do dono).
     *
     * @throws GatewayUnavailableException quando a API falhou ou a trava do comprador está ocupada
     *                                     (o webhook responde 5xx para o gateway reenviar)
     */
    public function handleNotification(Customer $owner, string $gatewayPaymentId, string $gatewayKey = MercadoPagoGateway::KEY): ?NumberPayment
    {
        $gateway = $this->gateways->get($gatewayKey, $owner);
        $attempt = $gateway->fetchPayment($gatewayPaymentId);

        if ($attempt === null) {
            if (! $gateway->lastCallFailed()) {
                return null;
            }

            $gateway->flagRejectedCredentials();

            throw new GatewayUnavailableException('Gateway '.$gatewayKey.' indisponível');
        }

        $paymentId = NumberPayment::idFromReference($attempt->externalReference);

        $payment = $paymentId ? NumberPayment::query()
            ->whereKey($paymentId)
            ->where('gateway', $gateway->key())
            ->whereHas('raffle', fn ($raffle) => $raffle->where('customer_id', $owner->id))
            ->first() : null;

        if (! $payment) {
            return null;
        }

        [$attempt, $otherApproved] = $payment->method === NumberPayment::METHOD_CHECKOUT_PRO
            ? $this->checkoutProAttempts($gateway, $payment, $attempt)
            : [$attempt, []];

        try {
            return $this->applyLocked($payment, $attempt, $otherApproved);
        } catch (LockTimeoutException) {
            throw new GatewayUnavailableException('Pagamento do comprador em processamento');
        }
    }

    /**
     * Checkout Pro aceita várias tentativas no mesmo link: confere todas pela referência e devolve a mais relevante
     * (aprovada > estornada > em análise > encerrada), para que uma recusa nova não esconda um cartão em análise, um
     * pagamento aprovado ou um estorno, e as outras aprovadas (pagamento repetido no mesmo link, vira ocorrência).
     * $known é a tentativa já consultada pelo id (null = nenhuma). Busca falha = fica a consultada (null = a API falhou).
     *
     * @return array{0: GatewayPayment|false|null, 1: list<GatewayPayment>}
     */
    private function checkoutProAttempts(PaymentGateway $gateway, NumberPayment $payment, ?GatewayPayment $known): array
    {
        $attempts = $gateway->searchByReference($payment->externalReference());

        if ($attempts === null) {
            return [$known, []];
        }

        $isOurs = fn (GatewayPayment $attempt): bool => NumberPayment::idFromReference($attempt->externalReference) === $payment->id;
        $candidates = array_values(array_filter($known !== null ? [$known, ...$attempts] : $attempts, $isOurs));

        if ($candidates === []) {
            return [$known ?? false, []];
        }

        $best = $this->mainAttempt($payment, $candidates);

        // Mais relevante; no empate fica a consultada ou a mais recente (a busca vem em ordem decrescente de criação)
        if ($best === null) {
            $best = $candidates[0];
            foreach ($candidates as $candidate) {
                if ($candidate->status->rank() > $best->status->rank()) {
                    $best = $candidate;
                }
            }
        }

        $otherApproved = [];
        foreach ($candidates as $candidate) {
            if ($candidate->id !== '' && $candidate->id !== $best->id && $candidate->isApproved()) {
                $otherApproved[$candidate->id] = $candidate;
            }
        }

        return [$best, array_values($otherApproved)];
    }

    /**
     * Pagamento já baixado: vale o status atual da tentativa que deu a baixa (um estorno dela não fica escondido
     * atrás de outra aprovada no mesmo link). null quando não está aprovado ou a tentativa não veio na busca.
     *
     * @param  list<GatewayPayment>  $candidates
     */
    private function mainAttempt(NumberPayment $payment, array $candidates): ?GatewayPayment
    {
        $mainId = $payment->isApproved() ? (string) $payment->gateway_payment_id : '';

        foreach ($candidates as $candidate) {
            if ($mainId !== '' && $candidate->id === $mainId) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Consulta o pagamento na API do gateway em que foi criado e aplica o resultado.
     * $gatewayPaymentIdHint (retorno do Checkout Pro) só é usado se o pagamento consultado for deste NumberPayment.
     * Se a API falhar, o registro fica como está (nunca expira nem rejeita por erro de rede).
     * Com a trava do comprador ocupada (cobrança nova ou outra baixa em andamento) não aplica nada: a próxima consulta aplica.
     */
    public function sync(NumberPayment $payment, ?string $gatewayPaymentIdHint = null): NumberPayment
    {
        [$attempt, $otherApproved] = $this->fetch($payment, $gatewayPaymentIdHint);

        try {
            return $this->applyLocked($payment, $attempt, $otherApproved);
        } catch (LockTimeoutException) {
            return $payment;
        }
    }

    /**
     * Consulta o pagamento na API (sem aplicar) e grava checked_at (rodízio do comando e intervalo do polling).
     *
     * @return array{0: GatewayPayment|false|null, 1: list<GatewayPayment>} tentativa a aplicar e outras aprovadas no mesmo link
     */
    private function fetch(NumberPayment $payment, ?string $gatewayPaymentIdHint = null): array
    {
        $gateway = $this->gateways->forPayment($payment);
        $result = [null, []];

        if ($gateway !== null && $payment->method === NumberPayment::METHOD_CHECKOUT_PRO) {
            $known = $gatewayPaymentIdHint ? $gateway->fetchPayment($gatewayPaymentIdHint) : null;
            $result = $gatewayPaymentIdHint && $known === null ? [null, []] : $this->checkoutProAttempts($gateway, $payment, $known);
        } elseif ($gateway !== null) {
            $gatewayPaymentId = $payment->gateway_payment_id ?? $gatewayPaymentIdHint;
            $attempt = $gatewayPaymentId ? $gateway->fetchPayment((string) $gatewayPaymentId) : $gateway->findByReference($payment->externalReference());
            $result = [$attempt ?? ($gatewayPaymentId || $gateway->lastCallFailed() ? null : false), []];
        }

        $payment->forceFill(['checked_at' => now()])->save();

        if ($result[0] === null) {
            $gateway?->flagRejectedCredentials();
        }

        return $result;
    }

    /** Consulta e aplica sem pegar a trava (o chamador já está com a trava do comprador). */
    private function syncHoldingLock(NumberPayment $payment): NumberPayment
    {
        [$attempt, $otherApproved] = $this->fetch($payment);

        return $this->applyAll($payment, $attempt, $otherApproved)[0];
    }

    /**
     * Confere na API todos os pagamentos pendentes das rifas do dono (antes de desconectar ou trocar a conta).
     * Retorna quantos continuam pendentes e dentro da validade (o colaborador ainda pode pagar).
     */
    public function syncPendingOf(Customer $owner, ?string $gatewayKey = null): int
    {
        $live = 0;

        NumberPayment::query()
            ->pending()
            ->when($gatewayKey !== null, fn ($query) => $query->where('gateway', $gatewayKey))
            ->whereHas('raffle', fn ($raffle) => $raffle->where('customer_id', $owner->id))
            ->with('raffle.customer')
            ->chunkById(100, function ($payments) use (&$live) {
                foreach ($payments as $payment) {
                    $payment = $this->sync($payment);
                    if ($payment->isPending() && (! $payment->isExpired() || $payment->isInReview())) {
                        $live++;
                    }
                }
            });

        return $live;
    }

    /** Sincroniza só se a última consulta for antiga (evita uma chamada à API a cada polling). */
    public function syncIfStale(NumberPayment $payment): NumberPayment
    {
        if (! $payment->isPending()) {
            return $payment;
        }

        if ($payment->checked_at && $payment->checked_at->gt(now()->subSeconds(self::CHECK_INTERVAL_SECONDS))) {
            return $payment;
        }

        return $this->sync($payment);
    }

    /**
     * Aplica o pagamento do gateway ao NumberPayment com a trava do comprador (idempotente: reenvios do webhook
     * não duplicam nada) e depois libera a reserva, se o pagamento terminou sem pagar.
     *
     * $attempt null = a API falhou e nada muda; false = a API não tem nenhuma tentativa. Só vale um pagamento com
     * referência "np:{id}" deste registro e recebido pelo dono (conta recebedora = conta do dono, quando conhecida).
     *
     * @throws LockTimeoutException quando a trava do comprador não vem dentro da espera
     */
    public function apply(NumberPayment $payment, GatewayPayment|false|null $attempt): NumberPayment
    {
        return $this->applyLocked($payment, $attempt, []);
    }

    /**
     * @param  list<GatewayPayment>  $otherApproved
     *
     * @throws LockTimeoutException
     */
    private function applyLocked(NumberPayment $payment, GatewayPayment|false|null $attempt, array $otherApproved): NumberPayment
    {
        if ($attempt === null) {
            return $payment;
        }

        [$result, $releasable] = $this->withBuyerLock($payment, fn () => $this->applyAll($payment, $attempt, $otherApproved));

        if ($releasable) {
            $this->releaseIfUnpaid($result);
        }

        return $result;
    }

    /**
     * Trava do comprador nesta rifa (a mesma da criação de cobrança): baixa, cobrança nova e liberação não se cruzam.
     * A espera é curta (config rifa.checkout_lock_wait_seconds).
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     *
     * @throws LockTimeoutException
     */
    private function withBuyerLock(NumberPayment $payment, callable $callback): mixed
    {
        if (! $payment->customer_id) {
            return $callback();
        }

        return Cache::lock(NumberPayment::buyerLockKey($payment->raffle_id, $payment->customer_id), self::BUYER_LOCK_SECONDS)
            ->block(max(0, (int) config('rifa.checkout_lock_wait_seconds', 10)), $callback);
    }

    /**
     * Aplica a tentativa principal e depois as outras aprovadas do mesmo link (viram ocorrência duplicate).
     * Executado com a trava do comprador.
     *
     * @param  list<GatewayPayment>  $otherApproved
     * @return array{0: NumberPayment, 1: bool} pagamento atualizado e se a liberação da reserva deve ser conferida
     */
    private function applyAll(NumberPayment $payment, GatewayPayment|false|null $attempt, array $otherApproved): array
    {
        if ($attempt === null) {
            return [$payment, false];
        }

        // Estorno da tentativa que deu a baixa com outra aprovada no mesmo link: a outra assume, os números ficam
        if ($attempt !== false && $otherApproved !== [] && $payment->isApproved() && $attempt->status->reversesApproval()) {
            $replaced = $this->replaceReversedAttempt($payment, $attempt, $otherApproved);

            if ($replaced !== null) {
                [$result, $replacementId] = $replaced;
                foreach ($otherApproved as $other) {
                    if ($other->id !== $replacementId) {
                        [$result] = $this->applyAttempt($result, $other);
                    }
                }

                return [$result, false];
            }
        }

        [$result, $releasable] = $this->applyAttempt($payment, $attempt);

        foreach ($otherApproved as $other) {
            [$result] = $this->applyAttempt($result, $other);
        }

        return [$result, $releasable];
    }

    /**
     * A tentativa que deu a baixa foi estornada/contestada, mas outra tentativa aprovada do mesmo link (dinheiro recebido,
     * conferido como em approve) assume: gateway_payment_id passa a ser ela, sai de gateway_duplicate_payment_ids, o
     * pagamento segue aprovado com os mesmos números e a ocorrência refund_replaced avisa o dono. Executado com a trava
     * do comprador. null quando não se aplica (estado mudou ou nenhuma outra tentativa confere): segue o fluxo normal de estorno.
     *
     * @param  list<GatewayPayment>  $otherApproved
     * @return array{0: NumberPayment, 1: string}|null pagamento atualizado e id da tentativa que assumiu
     */
    private function replaceReversedAttempt(NumberPayment $payment, GatewayPayment $reversed, array $otherApproved): ?array
    {
        $payment->loadMissing('raffle.customer');
        $replacement = null;

        foreach ($otherApproved as $other) {
            if ($other->isApproved()
                && NumberPayment::idFromReference($other->externalReference) === $payment->id
                && $other->id !== ''
                && $this->isCollectedByOwner($payment, $other)
                && $other->currency === NumberPayment::CURRENCY
                && $other->amount + 0.01 >= $payment->amount) {
                $replacement = $other;
                break;
            }
        }

        if ($replacement === null) {
            return null;
        }

        $result = DB::transaction(function () use ($payment, $reversed, $replacement) {
            $locked = NumberPayment::query()->with('raffle')->lockForUpdate()->findOrFail($payment->id);

            if (! $locked->isApproved() || $reversed->id === '' || (string) $locked->gateway_payment_id !== $reversed->id) {
                return null;
            }

            Log::warning('Tentativa que deu a baixa foi estornada; outra aprovada no mesmo link assumiu', ['number_payment' => $locked->id]);

            $remaining = array_values(array_diff(array_map('strval', $locked->gateway_duplicate_payment_ids ?? []), [$replacement->id]));
            $locked->gateway_duplicate_payment_ids = $remaining === [] ? null : $remaining;
            $locked->gateway_payment_id = $replacement->id;
            $locked->gateway_status = Str::limit($replacement->rawStatus, 30, '');
            $locked->gateway_status_detail = Str::limit((string) $replacement->statusDetail, 60, '') ?: null;
            $collectorId = Str::limit((string) $replacement->collectorId, 30, '');
            if ($collectorId !== '') {
                $locked->gateway_collector_id = $collectorId;
            }
            $locked->flagIssue(NumberPayment::ISSUE_REFUND_REPLACED, $locked->numbers);
            $locked->save();

            return $locked;
        });

        return $result === null ? null : [$result, $replacement->id];
    }

    /**
     * Aplica uma tentativa do gateway (executado com a trava do comprador, sem liberar a reserva).
     *
     * @return array{0: NumberPayment, 1: bool} pagamento atualizado e se a liberação da reserva deve ser conferida
     */
    private function applyAttempt(NumberPayment $payment, GatewayPayment|false $attempt): array
    {
        if ($attempt === false || $attempt->rawStatus === '' || NumberPayment::idFromReference($attempt->externalReference) !== $payment->id) {
            $payment = $this->expireIfOverdue($payment);

            // Checkout Pro sem nenhuma tentativa na API e com o link vencido: não há mais como pagar
            return [$payment, $attempt === false && $payment->method === NumberPayment::METHOD_CHECKOUT_PRO];
        }

        $payment->loadMissing('raffle.customer');
        $status = $attempt->status;
        $collectorId = Str::limit((string) $attempt->collectorId, 30, '');

        if (! $this->isCollectedByOwner($payment, $attempt)) {
            Log::warning('Pagamento de números recebido por outra conta', ['number_payment' => $payment->id]);

            // A conta recebedora vem da API: o painel mostra o pendente para o dono conferir manualmente
            if ($collectorId !== '' && $payment->gateway_collector_id !== $collectorId) {
                $payment->forceFill(['gateway_collector_id' => $collectorId])->save();
            }

            return [$payment, false];
        }

        [$result, $newlyApproved] = DB::transaction(function () use ($payment, $attempt, $status, $collectorId) {
            $locked = NumberPayment::query()->with('raffle')->lockForUpdate()->findOrFail($payment->id);
            $wasApproved = $locked->isApproved();
            $attemptId = $attempt->id !== '' ? $attempt->id : null;
            $currentId = $locked->gateway_payment_id !== null ? (string) $locked->gateway_payment_id : null;

            // Outra tentativa do mesmo link com a baixa já feita por outro pagamento: não mexe nos números nem no status
            if ($wasApproved && $attemptId !== null && $currentId !== null && $attemptId !== $currentId) {
                if ($status === GatewayPaymentStatus::Approved && $locked->flagDuplicatePayment($attemptId)) {
                    Log::warning('Pagamento repetido no mesmo link de pagamento', ['number_payment' => $locked->id]);
                    $locked->save();
                }

                return [$locked, false];
            }

            // Outra tentativa do mesmo link aprovada depois do estorno da primeira: dinheiro novo, dá baixa de novo
            $approvedAgain = $locked->isRefunded() && $status === GatewayPaymentStatus::Approved
                && $attemptId !== null && $attemptId !== $currentId;

            // O pagamento aprovado é o que vale (Checkout Pro pode ter tentativas recusadas antes)
            if ($attemptId !== null && ($currentId === null || ($status === GatewayPaymentStatus::Approved && ! $wasApproved))) {
                $locked->gateway_payment_id = $attemptId;
            }
            if ($collectorId !== '') {
                $locked->gateway_collector_id = $collectorId;
            }
            $locked->gateway_status = Str::limit($attempt->rawStatus, 30, '');
            $locked->gateway_status_detail = Str::limit((string) $attempt->statusDetail, 60, '') ?: null;

            if ($approvedAgain) {
                // A tentativa registrada como repetida passa a ser a que vale (não é mais para devolver)
                $remaining = array_values(array_diff(array_map('strval', $locked->gateway_duplicate_payment_ids ?? []), [$attemptId]));
                $locked->gateway_duplicate_payment_ids = $remaining === [] ? null : $remaining;
                $this->approve($locked, $attempt);

                // Baixa refeita sem outro problema: a ocorrência diz que uma tentativa foi estornada e a outra vale
                if ($locked->isApproved() && in_array($locked->issue, [NumberPayment::ISSUE_REFUNDED_AFTER_APPROVAL, NumberPayment::ISSUE_CHARGEBACK], true)) {
                    $locked->flagIssue(NumberPayment::ISSUE_REFUND_REPLACED, $locked->numbers);
                }
            } elseif ($locked->isApproved() || $locked->isRefunded()) {
                if ($locked->isApproved() && $status->reversesApproval()) {
                    $this->refund($locked, $status === GatewayPaymentStatus::ChargedBack);
                }
            } elseif ($status === GatewayPaymentStatus::Approved) {
                $this->approve($locked, $attempt);
            } elseif ($status->isFinal()) {
                if ($locked->isPending()) {
                    // Pix vencido volta do gateway como encerrado pelo vencimento
                    $locked->status = $attempt->expired ? NumberPayment::STATUS_EXPIRED : NumberPayment::STATUS_REJECTED;
                }
            } elseif ($locked->isInReview()) {
                // Cartão/boleto em análise ainda pode aprovar: não vence pela validade do link (o comando segue consultando)
                if (in_array($locked->status, [NumberPayment::STATUS_REJECTED, NumberPayment::STATUS_EXPIRED], true)
                    && $locked->released_at === null && ! $locked->hasIssue()) {
                    $locked->status = NumberPayment::STATUS_PENDING;
                }
            } elseif ($locked->isPending() && $locked->isExpired()) {
                $locked->status = NumberPayment::STATUS_EXPIRED;
            }

            $locked->save();

            return [$locked, ! $wasApproved && $locked->isApproved()];
        });

        if ($newlyApproved) {
            // Link do cartão pago uma vez só: o link deixa de aceitar outro pagamento
            $this->expireApprovedPreference($result);

            // Pago: as outras cobranças pendentes do comprador nesta rifa deixam de valer (nunca cobrar em dobro)
            if ($result->customer_id) {
                $this->supersedePending($result->raffle_id, $result->customer_id, $result->id);
            }
        }

        return [$result, true];
    }

    /**
     * Encerra o link de um Checkout Pro aprovado (não aceita outro pagamento) e grava preference_expired_at.
     * Falha na API não desfaz a baixa: preference_expired_at fica null e o comando tenta de novo. Retorna se ficou expirado.
     */
    public function expireApprovedPreference(NumberPayment $payment): bool
    {
        if ($payment->method !== NumberPayment::METHOD_CHECKOUT_PRO || ! $payment->gateway_reference_id || $payment->preference_expired_at !== null) {
            return true;
        }

        // O link já venceu sozinho no gateway (criado com validade = expires_at)
        if ($payment->expires_at !== null && $payment->expires_at->isPast()) {
            $payment->forceFill(['preference_expired_at' => $payment->expires_at])->save();

            return true;
        }

        $gateway = $this->gateways->forPayment($payment);

        if ($gateway === null || ! $gateway->expireCheckout((string) $payment->gateway_reference_id)) {
            Log::warning('Link do Checkout Pro aprovado não expirou; nova tentativa no comando', ['number_payment' => $payment->id]);
            $payment->forceFill(['checked_at' => now()])->save();

            return false;
        }

        $payment->forceFill(['preference_expired_at' => now()])->save();

        return true;
    }

    /**
     * Liberação automática da reserva: o pagamento terminou sem pagar (rejected/expired, já confirmado pela API) e os
     * números dele que continuam reservados pelo comprador voltam a ficar livres. Não libera números de outro pagamento
     * vivo ou aprovado do comprador, com a rifa fora de "em andamento", nem Checkout Pro em análise ou com o link válido.
     * Retorna os números liberados.
     *
     * @return list<int>
     */
    public function releaseIfUnpaid(NumberPayment $payment): array
    {
        if (! $this->canRelease($payment)) {
            return [];
        }

        try {
            return Cache::lock(NumberPayment::buyerLockKey($payment->raffle_id, $payment->customer_id), self::BUYER_LOCK_SECONDS)
                ->block(self::RELEASE_LOCK_WAIT_SECONDS, function () use ($payment) {
                    // A baixa pode ter rodado enquanto a trava era esperada
                    $current = NumberPayment::query()->with('raffle.customer')->find($payment->id);
                    if (! $current) {
                        return [];
                    }

                    $closed = $this->canRelease($current) && $this->confirmPixClosed($current);
                    // Quem chamou vê o estado real (um Pix pago no último segundo volta aprovado)
                    $payment->setRawAttributes($current->getAttributes(), true);

                    if (! $closed) {
                        return [];
                    }

                    return DB::transaction(function () use ($payment) {
                        $locked = NumberPayment::query()->with('raffle')->lockForUpdate()->find($payment->id);
                        if (! $locked || ! $this->canRelease($locked)) {
                            return [];
                        }

                        $keep = array_merge(
                            $this->raffleNumbers->lockedNumbers($locked->raffle, $locked->customer_id),
                            $this->numbersPaidByOtherPayments($locked),
                        );
                        $toRelease = array_values(array_diff(array_map('intval', $locked->numbers), $keep));
                        $released = $this->raffleNumbers->releaseReserved($locked->raffle, $locked->customer_id, $toRelease, RaffleNumberEvent::PAYMENT_FAILED);

                        if ($released !== []) {
                            $locked->forceFill(['released_at' => now()])->save();
                            $payment->setRawAttributes($locked->getAttributes(), true);
                        }

                        return $released;
                    });
                });
        } catch (LockTimeoutException) {
            // Cobrança nova do comprador em criação: o comando agendado tenta de novo
            return [];
        }
    }

    /** O pagamento terminou sem pagar e não há como ser pago mais (ver releaseIfUnpaid). */
    private function canRelease(NumberPayment $payment): bool
    {
        if (! $payment->customer_id || $payment->released_at !== null || $payment->hasIssue()
            || ! in_array($payment->status, [NumberPayment::STATUS_REJECTED, NumberPayment::STATUS_EXPIRED], true)) {
            return false;
        }

        $raffle = $payment->raffle;
        if (! $raffle || $raffle->status !== Raffle::STATUS_ACTIVE) {
            return false;
        }

        $gatewayStatus = $payment->gatewayStatus();

        if ($payment->method === NumberPayment::METHOD_CHECKOUT_PRO) {
            // Cartão recusado pode ser tentado de novo no mesmo link enquanto ele vale
            return $payment->isExpired() && $gatewayStatus?->isOpen() !== true;
        }

        if ($payment->gateway_payment_id === null) {
            return false;
        }

        // Encerrado no gateway (cancelado, vencido lá ou recusado): não tem mais como ser pago
        if ($gatewayStatus?->isFinal() === true) {
            return true;
        }

        // Ainda aberto lá: só depois do vencimento + tolerância, e confirmPixClosed cancela antes de liberar
        return $gatewayStatus !== GatewayPaymentStatus::InReview
            && $payment->expires_at !== null
            && $payment->expires_at->copy()->addMinutes(self::pixReleaseGraceMinutes())->isPast();
    }

    /** Minutos depois do vencimento do Pix antes de liberar a reserva (config rifa.pix_release_grace_minutes). */
    public static function pixReleaseGraceMinutes(): int
    {
        return max(0, (int) config('rifa.pix_release_grace_minutes', 10));
    }

    /**
     * Pix vencido que o gateway ainda dá como aberto: cancela lá antes de liberar a reserva, para um Pix nunca
     * ser aprovado depois da liberação. Só confirma com a API dizendo que encerrou; cancelamento com falha não libera,
     * e um Pix pago no último segundo recebe a baixa normal. Executado com a trava do comprador.
     */
    private function confirmPixClosed(NumberPayment $payment): bool
    {
        if ($payment->method !== NumberPayment::METHOD_PIX || $payment->gatewayStatus()?->isFinal() === true) {
            return true;
        }

        $gateway = $this->gateways->forPayment($payment);
        $gatewayPaymentId = (string) $payment->gateway_payment_id;
        $attempt = $gateway === null ? null : ($gateway->cancelPayment($gatewayPaymentId) ?? $gateway->fetchPayment($gatewayPaymentId));

        if ($attempt === null) {
            Log::warning('Pix vencido não foi cancelado no gateway; a reserva continua', ['number_payment' => $payment->id]);

            return false;
        }

        [$result] = $this->applyAll($payment, $attempt, []);
        $payment->setRawAttributes($result->getAttributes(), true);

        return ! $result->isApproved() && $result->gatewayStatus()?->isFinal() === true;
    }

    /**
     * Substitui os pagamentos pendentes do comprador na rifa (um pagamento vivo por comprador e rifa):
     * marca superseded e cancela no gateway (Pix cancelado, link do Checkout Pro expirado).
     * Se o cancelamento falhar porque já foi pago, o status real é aplicado (dinheiro recebido nunca é ignorado).
     * Chamar com a trava do comprador (criação de cobrança ou baixa): a consulta aqui dentro não pega a trava de novo.
     */
    public function supersedePending(int $raffleId, int $customerId, ?int $exceptPaymentId = null): void
    {
        $ids = NumberPayment::query()
            ->where('raffle_id', $raffleId)
            ->where('customer_id', $customerId)
            ->pending()
            ->when($exceptPaymentId, fn ($query) => $query->whereKeyNot($exceptPaymentId))
            ->pluck('id');

        foreach ($ids as $id) {
            $superseded = DB::transaction(function () use ($id) {
                $locked = NumberPayment::query()->lockForUpdate()->find($id);
                if (! $locked?->isPending()) {
                    return null;
                }

                $locked->status = NumberPayment::STATUS_SUPERSEDED;
                // O link expira agora; o comando ainda confere o pagamento dentro da tolerância
                if ($locked->method === NumberPayment::METHOD_CHECKOUT_PRO) {
                    $locked->expires_at = now();
                }
                $locked->save();

                return $locked;
            });

            if ($superseded) {
                $this->cancelAtGateway($superseded);
            }
        }
    }

    /** Cancela a cobrança no gateway em que foi criada; se já foi paga, aplica o pagamento. */
    private function cancelAtGateway(NumberPayment $payment): void
    {
        $gateway = $this->gateways->forPayment($payment);

        if ($gateway === null) {
            return;
        }

        if ($payment->method === NumberPayment::METHOD_CHECKOUT_PRO) {
            if ($payment->gateway_reference_id && $gateway->expireCheckout((string) $payment->gateway_reference_id)) {
                $payment->forceFill(['preference_expired_at' => now()])->save();
            }

            // Tentativa já feita pelo link (aprovada ou em andamento)
            $payment = $this->syncHoldingLock($payment);
        }

        if (! $payment->gateway_payment_id || $payment->isApproved() || $payment->gatewayStatus()?->isFinal() === true) {
            return;
        }

        $gatewayPaymentId = (string) $payment->gateway_payment_id;
        $attempt = $gateway->cancelPayment($gatewayPaymentId) ?? $gateway->fetchPayment($gatewayPaymentId);
        $this->applyAll($payment, $attempt, []);
    }

    /** O recebedor tem de ser o dono da rifa (só dá para conferir quando a conta do dono no gateway é conhecida). */
    private function isCollectedByOwner(NumberPayment $payment, GatewayPayment $attempt): bool
    {
        $ownerAccountId = (string) $this->gateways->forPayment($payment)?->accountId();

        return $ownerAccountId === '' || (string) $attempt->collectorId === $ownerAccountId;
    }

    /**
     * Pagamento aprovado no gateway. Vale também para superseded/expired/rejected:
     * dinheiro recebido nunca é ignorado, e o que não fecha vira ocorrência.
     */
    private function approve(NumberPayment $payment, GatewayPayment $attempt): void
    {
        $paidAmount = $attempt->amount;
        $currency = (string) $attempt->currency;

        if ($currency !== NumberPayment::CURRENCY || $paidAmount + 0.01 < $payment->amount) {
            Log::warning('Pagamento de números com valor ou moeda diferente do cobrado', ['number_payment' => $payment->id, 'paid' => $paidAmount, 'currency' => $currency]);
            $payment->status = NumberPayment::STATUS_REJECTED;
            $payment->flagIssue(NumberPayment::ISSUE_AMOUNT_MISMATCH);

            return;
        }

        $payment->status = NumberPayment::STATUS_APPROVED;
        $payment->paid_at = now();

        $raffle = $payment->raffle;
        if (! $raffle || $raffle->status !== Raffle::STATUS_ACTIVE) {
            $payment->flagIssue(NumberPayment::ISSUE_RAFFLE_CLOSED, $payment->numbers);

            return;
        }

        $alreadyPaid = $this->numbersPaidByOtherPayments($payment);

        $confirmed = $payment->customer_id
            ? $this->raffleNumbers->confirmNumbers($raffle, $payment->customer_id, $payment->numbers)
            : [];

        $lost = array_values(array_diff($payment->numbers, $confirmed));

        if ($alreadyPaid !== []) {
            $payment->flagIssue(NumberPayment::ISSUE_DUPLICATE, $alreadyPaid);
        } elseif ($lost !== []) {
            $payment->flagIssue(NumberPayment::ISSUE_NUMBERS_TAKEN, $lost);
        }
    }

    /**
     * Estorno ou chargeback depois de aprovado. Com a rifa em andamento, os números deste pagamento que ainda são
     * do comprador (e não estão cobertos por outro pagamento aprovado dele) voltam a ficar livres; senão só registra.
     */
    private function refund(NumberPayment $payment, bool $chargeback): void
    {
        $payment->status = NumberPayment::STATUS_REFUNDED;
        $payment->refunded_at = now();

        $raffle = $payment->raffle;
        $released = [];

        if ($raffle && $raffle->status === Raffle::STATUS_ACTIVE && $payment->customer_id) {
            $toRelease = array_values(array_diff($payment->numbers, $this->numbersPaidByOtherPayments($payment)));
            $released = $this->raffleNumbers->releasePaid($raffle, $payment->customer_id, $toRelease);
        }

        $payment->flagIssue(
            $chargeback ? NumberPayment::ISSUE_CHARGEBACK : NumberPayment::ISSUE_REFUNDED_AFTER_APPROVAL,
            $released !== [] ? $released : $payment->numbers,
        );
    }

    /**
     * Números deste pagamento já cobertos por outro pagamento aprovado do mesmo comprador na mesma rifa.
     *
     * @return list<int>
     */
    private function numbersPaidByOtherPayments(NumberPayment $payment): array
    {
        if (! $payment->customer_id) {
            return [];
        }

        $mine = array_map('intval', $payment->numbers);

        return NumberPayment::query()
            ->where('raffle_id', $payment->raffle_id)
            ->where('customer_id', $payment->customer_id)
            ->where('status', NumberPayment::STATUS_APPROVED)
            ->whereKeyNot($payment->id)
            ->pluck('numbers')
            ->flatten()
            ->map(fn ($number) => (int) $number)
            ->filter(fn (int $number) => in_array($number, $mine, true))
            ->unique()
            ->sort()
            ->values()
            ->all();
    }

    private function expireIfOverdue(NumberPayment $payment): NumberPayment
    {
        // Tentativa conhecida em análise: resposta vazia da busca não encerra o pagamento
        if ($payment->isPending() && $payment->isExpired() && ! $payment->isInReview()) {
            $payment->forceFill(['status' => NumberPayment::STATUS_EXPIRED])->save();
        }

        return $payment;
    }
}
