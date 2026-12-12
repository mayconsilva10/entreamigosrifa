<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\Raffle;
use App\Models\RaffleNumber;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Números públicos da rifa (participantes, compras recentes e top 3), só com números pagos.
 *
 * Fonte: raffle_numbers.paid_at (gravado tanto no pagamento automático quanto na confirmação manual do dono).
 * Cada consulta é uma query agregada e fica em cache curto por rifa.
 */
class RafflePublicStats
{
    public const CACHE_SECONDS = 60;

    public const RANKING_SIZE = 3;

    /** Quantas compras recentes viram aviso na página (uma passada, sem repetir). */
    public const RECENT_PURCHASES_SIZE = 8;

    /** Colaboradores distintos com ao menos um número pago. */
    public function participants(Raffle $raffle): int
    {
        return (int) Cache::remember($this->key($raffle, 'participants'), self::CACHE_SECONDS, fn () => $this->paidNumbers($raffle)
            ->whereNotNull('customer_id')
            ->distinct()
            ->count('customer_id'));
    }

    /** Compras confirmadas na última hora: cada confirmação (colaborador + momento do pagamento) conta uma vez. */
    public function purchasesLastHour(Raffle $raffle): int
    {
        return (int) Cache::remember($this->key($raffle, 'last_hour'), self::CACHE_SECONDS, function () use ($raffle) {
            $purchases = $this->paidNumbers($raffle)
                ->where('paid_at', '>=', Carbon::now()->subHour())
                ->select(['customer_id', 'paid_at'])
                ->groupBy('customer_id', 'paid_at');

            return DB::query()->fromSub($purchases->toBase(), 'purchases')->count();
        });
    }

    /**
     * Top 3 colaboradores por números pagos; empate fica com quem comprou primeiro.
     * Só nome curto e quantidade, nunca telefone ou e-mail.
     *
     * @return list<array{name: string, numbers: int}>
     */
    public function ranking(Raffle $raffle): array
    {
        return Cache::remember($this->key($raffle, 'ranking'), self::CACHE_SECONDS, function () use ($raffle) {
            $rows = $this->paidNumbers($raffle)
                ->join('customers', 'customers.id', '=', 'raffle_numbers.customer_id')
                ->groupBy('raffle_numbers.customer_id', 'customers.name')
                ->selectRaw('customers.name as name, COUNT(*) as numbers, MIN(COALESCE(raffle_numbers.paid_at, raffle_numbers.reserved_at)) as first_paid_at, MIN(raffle_numbers.id) as first_id')
                ->orderByDesc('numbers')
                ->orderBy('first_paid_at')
                ->orderBy('first_id')
                ->limit(self::RANKING_SIZE)
                ->toBase()
                ->get();

            return $rows->map(fn (object $row) => [
                'name' => (new Customer)->forceFill(['name' => (string) $row->name])->shortName(),
                'numbers' => (int) $row->numbers,
            ])->values()->all();
        });
    }

    /**
     * Últimas compras pagas para os avisos "Maria comprou o nº 036" (show_purchase_alerts), da mais recente
     * para a mais antiga. Cada confirmação (colaborador + momento do pagamento) é uma compra.
     * Só o primeiro nome, nunca sobrenome, telefone ou e-mail.
     *
     * @return list<array{name: string, number: int, count: int, paidAt: string}>
     */
    public function recentPurchases(Raffle $raffle): array
    {
        return Cache::remember($this->key($raffle, 'recent_purchases'), self::CACHE_SECONDS, function () use ($raffle) {
            $rows = $this->paidNumbers($raffle)
                ->join('customers', 'customers.id', '=', 'raffle_numbers.customer_id')
                ->whereNotNull('raffle_numbers.paid_at')
                ->groupBy('raffle_numbers.customer_id', 'raffle_numbers.paid_at', 'customers.name')
                ->selectRaw('customers.name as name, raffle_numbers.paid_at as paid_at, COUNT(*) as numbers, MIN(raffle_numbers.number) as first_number')
                ->orderByDesc('raffle_numbers.paid_at')
                ->limit(self::RECENT_PURCHASES_SIZE)
                ->toBase()
                ->get();

            return $rows->map(fn (object $row) => [
                'name' => Str::before(trim((string) $row->name), ' '),
                'number' => (int) $row->first_number,
                'count' => (int) $row->numbers,
                'paidAt' => Carbon::parse($row->paid_at)->toIso8601String(),
            ])->filter(fn (array $purchase) => $purchase['name'] !== '')->values()->all();
        });
    }

    /** @return Builder<RaffleNumber> */
    private function paidNumbers(Raffle $raffle): Builder
    {
        return RaffleNumber::query()
            ->where('raffle_numbers.raffle_id', $raffle->id)
            ->where('raffle_numbers.situation', Raffle::UNAVAILABLE);
    }

    private function key(Raffle $raffle, string $stat): string
    {
        return "raffle:{$raffle->id}:public-stats:{$stat}";
    }
}
