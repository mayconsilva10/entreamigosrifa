<?php

namespace App\Services;

use App\Models\NumberPayment;
use App\Models\Raffle;
use App\Models\RaffleNumber;
use App\Models\RaffleNumberEvent;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Random\Randomizer;

/**
 * Alterações nos números de uma rifa (tabela raffle_numbers).
 *
 * A concorrência é resolvida pelo índice único (raffle_id, number): a reserva é um INSERT que o banco
 * recusa se outro comprador pegou o número antes. Não é preciso travar a linha da rifa, então
 * compradores diferentes reservam ao mesmo tempo sem esperar uns pelos outros.
 */
final class RaffleNumbers
{
    /** Rodadas de sorteio em reserveRandom() para repor números perdidos na disputa. */
    private const RANDOM_ROUNDS = 3;

    /**
     * Reserva para o comprador os números livres pedidos.
     * Números já reservados por ele contam como reservados quando $keepOwnReservations (carrinho idempotente);
     * caso contrário vão para "skipped", assim como os ocupados, os fora da faixa e os perdidos para outro comprador.
     *
     * @param  list<int>  $numbers
     * @return array{reserved: list<int>, skipped: list<int>}
     */
    public function reserve(Raffle $raffle, int $customerId, array $numbers, bool $keepOwnReservations = true): array
    {
        $wanted = array_values(array_unique(array_filter(
            array_map('intval', $numbers),
            fn (int $number) => $number >= 1 && $number <= (int) $raffle->total_numbers,
        )));

        $existing = $wanted === [] ? collect() : $raffle->takenNumbers()->whereIn('number', $wanted)->get(['number', 'situation', 'customer_id'])->keyBy('number');
        $ownReserved = $existing->filter(fn (RaffleNumber $row) => $row->situation === Raffle::RESERVED && $row->customer_id === $customerId)->keys()->all();
        $free = array_values(array_diff($wanted, $existing->keys()->all()));

        $now = Carbon::now()->startOfMinute();
        if ($free !== []) {
            RaffleNumber::query()->insertOrIgnore(array_map(fn (int $number) => [
                'raffle_id' => $raffle->id,
                'number' => $number,
                'situation' => Raffle::RESERVED,
                'customer_id' => $customerId,
                'reserved_at' => $now,
            ], $free));
        }

        // Quem perdeu a corrida para outro comprador não aparece com este customer_id
        $won = $free === [] ? [] : $raffle->takenNumbers()
            ->whereIn('number', $free)
            ->where('customer_id', $customerId)
            ->where('situation', Raffle::RESERVED)
            ->pluck('number')
            ->all();

        $reserved = array_map('intval', $keepOwnReservations ? array_merge($ownReserved, $won) : $won);
        sort($reserved);

        $requested = array_values(array_unique(array_map('intval', $numbers)));
        $skipped = array_values(array_diff($requested, $reserved));

        return ['reserved' => $reserved, 'skipped' => $skipped];
    }

    /**
     * Reserva para o comprador $quantity números livres escolhidos ao acaso pelo servidor.
     * Os que outro comprador pegar no meio do caminho são sorteados de novo (até RANDOM_ROUNDS rodadas);
     * pode reservar menos que o pedido quando não houver números livres suficientes.
     *
     * @return list<int>
     */
    public function reserveRandom(Raffle $raffle, int $customerId, int $quantity): array
    {
        $reserved = [];
        $tried = [];

        for ($round = 0; $round < self::RANDOM_ROUNDS && count($reserved) < $quantity; $round++) {
            $candidates = $this->randomFreeNumbers($raffle, $quantity - count($reserved), $tried);
            if ($candidates === []) {
                break;
            }

            $tried = array_merge($tried, $candidates);
            $reserved = array_merge($reserved, $this->reserve($raffle, $customerId, $candidates, false)['reserved']);
        }

        sort($reserved);

        return $reserved;
    }

    /**
     * Até $quantity números livres (fora de raffle_numbers e de $exclude), sorteados com gerador seguro.
     * Com muitos livres sorteia direto na faixa; senão enumera os livres e escolhe entre eles.
     *
     * @param  list<int>  $exclude
     * @return list<int>
     */
    private function randomFreeNumbers(Raffle $raffle, int $quantity, array $exclude): array
    {
        $total = (int) $raffle->total_numbers;
        $blocked = array_fill_keys($raffle->takenNumbers()->pluck('number')->map(fn ($number) => (int) $number)->all(), true)
            + array_fill_keys($exclude, true);
        $freeCount = $total - count($blocked);
        $quantity = min($quantity, $freeCount);

        if ($quantity <= 0) {
            return [];
        }

        $randomizer = new Randomizer;

        if ($freeCount * 2 >= $total) {
            $picked = [];
            while (count($picked) < $quantity) {
                $number = $randomizer->getInt(1, $total);
                if (! isset($blocked[$number])) {
                    $picked[$number] = true;
                }
            }

            return array_keys($picked);
        }

        $free = [];
        for ($number = 1; $number <= $total; $number++) {
            if (! isset($blocked[$number])) {
                $free[] = $number;
            }
        }

        return array_map(fn (int $key) => $free[$key], (array) $randomizer->pickArrayKeys($free, $quantity));
    }

    /** Desfaz a reserva do próprio comprador (pagos não voltam). Retorna se algo mudou. */
    public function release(Raffle $raffle, int $customerId, int $number): bool
    {
        return $raffle->takenNumbers()
            ->where('number', $number)
            ->where('customer_id', $customerId)
            ->where('situation', Raffle::RESERVED)
            ->delete() > 0;
    }

    /**
     * Reservado → livre para os números informados do comprador (reserva vencida ou pagamento automático terminou sem pagar).
     * Pagos e reservas de outros compradores não mudam. Os liberados vão para o histórico com o motivo $reason. Retorna os números liberados.
     *
     * @param  list<int>  $numbers
     * @return list<int>
     */
    public function releaseReserved(Raffle $raffle, int $customerId, array $numbers, string $reason = RaffleNumberEvent::EXPIRED): array
    {
        $numbers = array_values(array_unique(array_map('intval', $numbers)));
        if ($numbers === []) {
            return [];
        }

        $query = fn () => $raffle->takenNumbers()
            ->whereIn('number', $numbers)
            ->where('customer_id', $customerId)
            ->where('situation', Raffle::RESERVED);

        $released = $query()->pluck('number')->map(fn ($number) => (int) $number)->sort()->values()->all();
        if ($released !== []) {
            $query()->whereIn('number', $released)->delete();
            RaffleNumberEvent::record($raffle, $customerId, $reason, $released);
        }

        return $released;
    }

    /**
     * Reservado → pago para os compradores informados.
     *
     * @param  list<int>  $customerIds
     */
    public function confirm(Raffle $raffle, array $customerIds): int
    {
        if ($customerIds === []) {
            return 0;
        }

        return $raffle->takenNumbers()
            ->where('situation', Raffle::RESERVED)
            ->whereIn('customer_id', $customerIds)
            ->update(['situation' => Raffle::UNAVAILABLE, 'paid_at' => Carbon::now()]);
    }

    /**
     * Marca como pagos só os números informados do comprador (pagamento aprovado no gateway).
     * Reservados por ele viram pagos; os que ficaram livres (reserva cancelada) são ocupados de novo.
     * Retorna os números que ficaram de fato com ele; os perdidos para outro comprador ficam de fora.
     *
     * @param  list<int>  $numbers
     * @return list<int>
     */
    public function confirmNumbers(Raffle $raffle, int $customerId, array $numbers): array
    {
        $numbers = array_values(array_unique(array_filter(
            array_map('intval', $numbers),
            fn (int $number) => $number >= 1 && $number <= (int) $raffle->total_numbers,
        )));
        if ($numbers === []) {
            return [];
        }

        $paidAt = Carbon::now();
        $raffle->takenNumbers()
            ->whereIn('number', $numbers)
            ->where('customer_id', $customerId)
            ->where('situation', Raffle::RESERVED)
            ->update(['situation' => Raffle::UNAVAILABLE, 'paid_at' => $paidAt]);

        $taken = $raffle->takenNumbers()->whereIn('number', $numbers)->pluck('number')->map(fn ($number) => (int) $number)->all();
        $free = array_values(array_diff($numbers, $taken));
        if ($free !== []) {
            $now = Carbon::now()->startOfMinute();
            RaffleNumber::query()->insertOrIgnore(array_map(fn (int $number) => [
                'raffle_id' => $raffle->id,
                'number' => $number,
                'situation' => Raffle::UNAVAILABLE,
                'customer_id' => $customerId,
                'reserved_at' => $now,
                'paid_at' => $paidAt,
            ], $free));
        }

        $confirmed = $raffle->takenNumbers()
            ->whereIn('number', $numbers)
            ->where('customer_id', $customerId)
            ->where('situation', Raffle::UNAVAILABLE)
            ->pluck('number')
            ->map(fn ($number) => (int) $number)
            ->sort()
            ->values()
            ->all();

        return $confirmed;
    }

    /**
     * Reservado → livre para os compradores informados, exceto os números de $exceptNumbers
     * (travados por pagamento em andamento). Com $onlyNumbers, solta apenas esses números.
     *
     * @param  list<int>  $customerIds
     * @param  list<int>  $exceptNumbers
     * @param  list<int>  $onlyNumbers
     */
    public function cancel(Raffle $raffle, array $customerIds, array $exceptNumbers = [], array $onlyNumbers = []): int
    {
        if ($customerIds === []) {
            return 0;
        }

        $query = fn () => $raffle->takenNumbers()
            ->where('situation', Raffle::RESERVED)
            ->whereIn('customer_id', $customerIds)
            ->when($onlyNumbers !== [], fn ($query) => $query->whereIn('number', $onlyNumbers))
            ->when($exceptNumbers !== [], fn ($query) => $query->whereNotIn('number', $exceptNumbers));

        $byCustomer = $query()->get(['number', 'customer_id'])->groupBy('customer_id');
        $cancelled = 0;
        foreach ($byCustomer as $customerId => $rows) {
            $numbers = $rows->pluck('number')->map(fn ($number) => (int) $number)->all();
            $deleted = $query()->where('customer_id', $customerId)->whereIn('number', $numbers)->delete();
            if ($deleted > 0) {
                RaffleNumberEvent::record($raffle, (int) $customerId, RaffleNumberEvent::CANCELLED, $numbers);
            }
            $cancelled += $deleted;
        }

        return $cancelled;
    }

    /**
     * Números em pagamentos pendentes e ainda não vencidos (Pix/Checkout Pro em andamento, ou Checkout Pro em análise) desta rifa,
     * opcionalmente só dos compradores informados. Não podem ser soltos nem cancelados: o pagamento ainda pode aprovar.
     *
     * @param  int|list<int>|null  $customerIds
     * @return list<int>
     */
    public function lockedNumbers(Raffle $raffle, int|array|null $customerIds = null): array
    {
        $customerIds = $customerIds === null ? null : array_map('intval', (array) $customerIds);
        if ($customerIds === []) {
            return [];
        }

        return $this->paymentNumbers(NumberPayment::query()
            ->where('raffle_id', $raffle->id)
            ->pending()
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now())
                ->orWhere(fn ($review) => $review->inReview()))
            ->when($customerIds !== null, fn ($query) => $query->whereIn('customer_id', $customerIds)));
    }

    /**
     * Números desta rifa cobertos por pagamento aprovado no Mercado Pago (dinheiro recebido).
     *
     * @return list<int>
     */
    public function approvedPaymentNumbers(Raffle $raffle): array
    {
        return $this->paymentNumbers(NumberPayment::query()
            ->where('raffle_id', $raffle->id)
            ->where('status', NumberPayment::STATUS_APPROVED));
    }

    /** Há pagamento pendente ou aprovado nesta rifa (bloqueia reset e exclusão). */
    public function hasLivePayments(Raffle $raffle): bool
    {
        return NumberPayment::query()
            ->where('raffle_id', $raffle->id)
            ->whereIn('status', [NumberPayment::STATUS_PENDING, NumberPayment::STATUS_APPROVED])
            ->exists();
    }

    /**
     * @param  Builder<NumberPayment>  $payments
     * @return list<int>
     */
    private function paymentNumbers(Builder $payments): array
    {
        return $payments->pluck('numbers')
            ->flatten()
            ->map(fn ($number) => (int) $number)
            ->unique()
            ->sort()
            ->values()
            ->all();
    }

    /**
     * Pago → livre para os números informados do comprador (pagamento estornado).
     * Retorna os números liberados.
     *
     * @param  list<int>  $numbers
     * @return list<int>
     */
    public function releasePaid(Raffle $raffle, int $customerId, array $numbers): array
    {
        $numbers = array_values(array_unique(array_map('intval', $numbers)));
        if ($numbers === []) {
            return [];
        }

        $query = fn () => $raffle->takenNumbers()
            ->whereIn('number', $numbers)
            ->where('customer_id', $customerId)
            ->where('situation', Raffle::UNAVAILABLE);

        $released = $query()->pluck('number')->map(fn ($number) => (int) $number)->sort()->values()->all();
        if ($released !== []) {
            $query()->delete();
        }

        return $released;
    }

    /**
     * Números presos sem comprador (cliente excluído) voltam a ficar livres.
     * Os pagos cobertos por pagamento aprovado no Mercado Pago ficam: o dinheiro foi recebido e o dono decide.
     */
    public function releaseOrphans(Raffle $raffle): int
    {
        if (! $raffle->takenNumbers()->whereNull('customer_id')->exists()) {
            return 0;
        }

        $protected = $this->approvedPaymentNumbers($raffle);

        return $raffle->takenNumbers()
            ->whereNull('customer_id')
            ->when($protected !== [], fn ($query) => $query->where(
                fn ($query) => $query->where('situation', '!=', Raffle::UNAVAILABLE)->orWhereNotIn('number', $protected),
            ))
            ->delete();
    }

    /**
     * Todos os números voltam a ficar livres (mudança de quantidade antes da liberação).
     * Recusa (false) se houver pagamento pendente ou aprovado na rifa.
     */
    public function reset(Raffle $raffle): bool
    {
        if ($this->hasLivePayments($raffle)) {
            return false;
        }

        $raffle->takenNumbers()->delete();

        return true;
    }
}
