<?php

namespace App\Console\Commands;

use App\Models\NumberPayment;
use App\Models\Raffle;
use App\Models\RaffleNumber;
use App\Services\RaffleNumbers;
use App\Support\Heartbeat;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Expiração da reserva manual: nas rifas em andamento com reservation_minutes, devolve ao sorteio os números
 * reservados há mais que o prazo. Números de pagamento vivo (pendente ou em análise) ou aprovado do colaborador
 * ficam com ele: o pagamento automático segue as regras próprias (payments:sync-pending).
 * Cada colaborador é tratado com a trava dele (a mesma da criação de cobrança); trava ocupada fica para a próxima execução.
 */
class ReleaseExpiredReservations extends Command
{
    protected $signature = 'raffles:release-expired-reservations';

    protected $description = 'Libera os números reservados que passaram do prazo de expiração da rifa';

    /** Segundos da trava do colaborador enquanto a reserva dele é liberada. */
    private const LOCK_SECONDS = 30;

    public function handle(RaffleNumbers $raffleNumbers): int
    {
        $released = 0;

        Raffle::query()
            ->where('status', Raffle::STATUS_ACTIVE)
            ->notSuspended()
            ->whereNotNull('reservation_minutes')
            ->where('reservation_minutes', '>', 0)
            ->chunkById(100, function (Collection $raffles) use ($raffleNumbers, &$released) {
                foreach ($raffles as $raffle) {
                    $released += $this->releaseRaffle($raffle, $raffleNumbers);
                }
            });

        if ($released > 0) {
            Log::info('Reservas expiradas liberadas', ['numbers' => $released]);
        }

        $this->info("Números liberados: {$released}.");
        Heartbeat::beat('raffles:release-expired-reservations');

        return self::SUCCESS;
    }

    /** Libera as reservas vencidas de uma rifa, colaborador por colaborador. Retorna quantos números voltaram. */
    private function releaseRaffle(Raffle $raffle, RaffleNumbers $raffleNumbers): int
    {
        $cutoff = Carbon::now()->subMinutes((int) $raffle->reservation_minutes);
        $released = 0;

        $customerIds = $this->expiredReservations($raffle, $cutoff)
            ->whereNotNull('customer_id')
            ->distinct()
            ->pluck('customer_id')
            ->map(fn ($customerId) => (int) $customerId);

        foreach ($customerIds as $customerId) {
            $lock = Cache::lock(NumberPayment::buyerLockKey($raffle->id, $customerId), self::LOCK_SECONDS);
            if (! $lock->get()) {
                continue;
            }

            try {
                $expired = $this->expiredReservations($raffle, $cutoff)
                    ->where('customer_id', $customerId)
                    ->pluck('number')
                    ->map(fn ($number) => (int) $number)
                    ->all();
                $toRelease = array_values(array_diff($expired, $this->heldByPayments($raffle, $customerId)));

                $released += count($raffleNumbers->releaseReserved($raffle, $customerId, $toRelease));
            } finally {
                $lock->release();
            }
        }

        return $released;
    }

    /** @return Builder<RaffleNumber> */
    private function expiredReservations(Raffle $raffle, Carbon $cutoff): Builder
    {
        return RaffleNumber::query()
            ->where('raffle_id', $raffle->id)
            ->where('situation', Raffle::RESERVED)
            ->whereNotNull('reserved_at')
            ->where('reserved_at', '<', $cutoff);
    }

    /**
     * Números do colaborador em pagamento pendente (mesmo vencido: só sai de pendente depois da consulta ao gateway),
     * em análise ou aprovado.
     *
     * @return list<int>
     */
    private function heldByPayments(Raffle $raffle, int $customerId): array
    {
        return NumberPayment::query()
            ->where('raffle_id', $raffle->id)
            ->where('customer_id', $customerId)
            ->where(fn (Builder $query) => $query
                ->whereIn('status', [NumberPayment::STATUS_PENDING, NumberPayment::STATUS_APPROVED])
                ->orWhere(fn (Builder $review) => $review->inReview()))
            ->pluck('numbers')
            ->flatten()
            ->map(fn ($number) => (int) $number)
            ->unique()
            ->values()
            ->all();
    }
}
