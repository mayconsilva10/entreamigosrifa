<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\Raffle;
use App\Models\RaffleNumber;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Gestão de bilhetes e compradores de uma rifa (/admin/sortition/{id}/listSortition).
 *
 * Alimenta as abas Compradores (uma linha por comprador), Bilhetes (grade) e Histórico,
 * e aplica as ações do dono (confirmar/cancelar reservas em lote, atribuir números).
 *
 * Grade: status = um caractere por número, na ordem (D disponível, R reservado, U pago) — mesmo formato da página pública.
 */
final class AdminRaffleManage
{
    public const TABS = ['buyers', 'tickets', 'history', 'payments'];

    public const HISTORY_LIMIT = 100;

    public function __construct(private RaffleNumbers $raffleNumbers) {}

    /**
     * Dados da tela (abas Compradores e Bilhetes) para o JavaScript.
     *
     * @return array{total: int, price: float, currency: string, status: string, winners: list<int>, buyers: list<array<string, mixed>>}
     */
    public function payload(Raffle $raffle): array
    {
        $numbers = $this->takenNumbers($raffle);

        return [
            'total' => (int) $raffle->total_numbers,
            'price' => (float) $raffle->number_price,
            'currency' => strtoupper($raffle->currency ?: (string) config('rifa.default_currency', 'BRL')),
            'status' => $raffle->statusString(),
            'winners' => array_values(array_map(fn ($w) => (int) $w->number, $raffle->winnersList())),
            'buyers' => $this->buyers($raffle, $numbers, $this->customersOf($numbers)),
        ];
    }

    /**
     * Um item por comprador: números pagos/reservados, valores, status agregado (paid|pending|partial)
     * e grupos por data de reserva. Ordem: quem tem reserva pendente primeiro (mais antiga antes), depois por nome.
     *
     * @param  Collection<int, RaffleNumber>  $numbers  já ordenados por número
     * @return list<array<string, mixed>>
     */
    public function buyers(Raffle $raffle, Collection $numbers, Collection $customers): array
    {
        $price = (float) $raffle->number_price;
        $grouped = [];

        foreach ($numbers as $number) {
            if (empty($number->customer_id)) {
                continue;
            }

            $id = $number->customer_id;
            $paid = $number->isPaid();
            $grouped[$id] ??= ['paid' => [], 'reserved' => [], 'groups' => []];
            $grouped[$id][$paid ? 'paid' : 'reserved'][] = $number->number;

            $key = ($number->legacyDate() ?? '').'|'.($paid ? 'paid' : 'pending');
            $grouped[$id]['groups'][$key][] = $number->number;
        }

        $buyers = [];
        foreach ($grouped as $id => $data) {
            /** @var Customer|null $customer */
            $customer = $customers->get($id);
            $reservedDates = [];
            $groups = [];

            foreach ($data['groups'] as $key => $list) {
                [$date, $status] = explode('|', $key);
                $at = self::iso($date);
                $groups[] = ['at' => $at, 'status' => $status, 'numbers' => $list];
                if ($status === 'pending' && $at) {
                    $reservedDates[] = $at;
                }
            }
            usort($groups, fn ($a, $b) => strcmp((string) $a['at'], (string) $b['at']));
            sort($reservedDates);

            $paidCount = count($data['paid']);
            $reservedCount = count($data['reserved']);
            $phone = (string) ($customer?->phone ?? '');

            $buyers[] = [
                'id' => $id,
                'name' => $customer?->name ?: __('admin.manage.unknown_buyer'),
                'phone' => $phone !== '' ? Customer::formatPhone($phone) : '',
                'whatsapp' => self::whatsapp($phone),
                'email' => (string) ($customer?->email ?? ''),
                'paid' => $data['paid'],
                'reserved' => $data['reserved'],
                'status' => match (true) {
                    $reservedCount === 0 => 'paid',
                    $paidCount === 0 => 'pending',
                    default => 'partial',
                },
                'amount' => round(($paidCount + $reservedCount) * $price, 2),
                'pending_amount' => round($reservedCount * $price, 2),
                'reserved_at' => $reservedDates[0] ?? null,
                'groups' => $groups,
            ];
        }

        usort($buyers, function ($a, $b) {
            $aPending = $a['reserved'] !== [];
            $bPending = $b['reserved'] !== [];
            if ($aPending !== $bPending) {
                return $aPending ? -1 : 1;
            }
            if ($aPending && $a['reserved_at'] !== $b['reserved_at']) {
                return strcmp((string) ($a['reserved_at'] ?? '9'), (string) ($b['reserved_at'] ?? '9'));
            }

            return strcasecmp($a['name'], $b['name']);
        });

        return $buyers;
    }

    /**
     * Linha do tempo: reservas agrupadas por comprador/data (com o status atual), números que saíram de reservas
     * (cancelados, vencidos, pagamento não concluído), pagamentos da liberação e criação da rifa.
     * O sistema não guarda quando o dono confirmou o pagamento: a data é a da reserva.
     *
     * @return list<array{at: Carbon|null, type: string, name?: string, count?: int, numbers?: list<int>, gateway?: string|null, status?: string|null}>
     */
    public function history(Raffle $raffle): array
    {
        $numbers = $this->takenNumbers($raffle);
        $customers = $this->customersOf($numbers);
        $events = [];

        foreach ($this->buyers($raffle, $numbers, $customers) as $buyer) {
            foreach ($buyer['groups'] as $group) {
                $events[] = [
                    'at' => $group['at'] ? Carbon::parse($group['at']) : null,
                    'type' => $group['status'] === 'paid' ? 'paid' : 'reserved',
                    'name' => $buyer['name'],
                    'count' => count($group['numbers']),
                    'numbers' => $group['numbers'],
                ];
            }
        }

        $released = $raffle->numberEvents()->with('customer:id,name')->latest('id')->limit(self::HISTORY_LIMIT)->get();
        foreach ($released as $event) {
            $events[] = [
                'at' => $event->created_at,
                'type' => $event->type,
                'name' => $event->customer?->name ?? (string) __('admin.manage.history.unknown_buyer'),
                'count' => count($event->numbers),
                'numbers' => $event->numbers,
            ];
        }

        foreach ($raffle->transactions()->latest()->limit(self::HISTORY_LIMIT)->get() as $transaction) {
            $events[] = ['at' => $transaction->created_at, 'type' => 'release', 'gateway' => $transaction->gatewayLabel(), 'status' => $transaction->status];
        }

        if ($raffle->created_at) {
            $events[] = ['at' => $raffle->created_at, 'type' => 'created'];
        }

        usort($events, fn ($a, $b) => ($b['at']?->getTimestamp() ?? 0) <=> ($a['at']?->getTimestamp() ?? 0));

        return array_slice($events, 0, self::HISTORY_LIMIT);
    }

    /**
     * Confirma (reservado → pago) ou cancela (reservado → livre) as reservas dos compradores informados.
     * Só toca em números reservados desta rifa (UPDATE/DELETE direto em raffle_numbers).
     * O cancelamento pula os números travados por pagamento em andamento (Pix/Checkout Pro pendente) e os devolve em "locked";
     * a confirmação manual continua livre (se o pagamento aprovar depois, a baixa reconhece os números já pagos).
     * Com $numbers, o cancelamento solta só esses números (ex.: um número da reserva); vazio solta todos os reservados.
     *
     * @param  list<int>  $customerIds
     * @param  list<int>  $numbers
     * @return array{changed: int, locked: list<int>}
     */
    public function changeReserved(Raffle $raffle, array $customerIds, bool $confirm, array $numbers = []): array
    {
        $ids = array_flip(array_map('intval', $customerIds));
        if ($ids === []) {
            return ['changed' => 0, 'locked' => []];
        }

        $customerIds = array_keys($ids);

        if ($confirm) {
            return ['changed' => $this->raffleNumbers->confirm($raffle, $customerIds), 'locked' => []];
        }

        $locked = $this->raffleNumbers->lockedNumbers($raffle, $customerIds);
        if ($numbers !== []) {
            $locked = array_values(array_intersect($locked, $numbers));
        }
        if ($locked !== []) {
            $locked = $raffle->takenNumbers()
                ->where('situation', Raffle::RESERVED)
                ->whereIn('customer_id', $customerIds)
                ->whereIn('number', $locked)
                ->orderBy('number')
                ->pluck('number')
                ->map(fn ($number) => (int) $number)
                ->all();
        }

        return ['changed' => $this->raffleNumbers->cancel($raffle, $customerIds, $locked, $numbers), 'locked' => $locked];
    }

    /**
     * Reserva para o comprador os números livres escolhidos pelo dono.
     *
     * @param  list<int>  $selected
     * @return array{assigned: list<int>, skipped: list<int>}
     */
    public function assign(Raffle $raffle, Customer $customer, array $selected): array
    {
        $result = $this->raffleNumbers->reserve($raffle, $customer->id, $selected, keepOwnReservations: false);

        return ['assigned' => $result['reserved'], 'skipped' => $result['skipped']];
    }

    /** @return Collection<int, RaffleNumber> */
    private function takenNumbers(Raffle $raffle): Collection
    {
        return $raffle->takenNumbers()->orderBy('number')->get();
    }

    /** @param  Collection<int, RaffleNumber>  $numbers */
    private function customersOf(Collection $numbers): Collection
    {
        $ids = $numbers->pluck('customer_id')->filter()->unique()->values()->all();

        return $ids === [] ? collect() : Customer::query()->whereIn('id', $ids)->get(['id', 'name', 'phone', 'email'])->keyBy('id');
    }

    /** Data legada "Y-m-d H:i" → ISO 8601 (null se vazia/inválida). */
    private static function iso(string $date): ?string
    {
        if ($date === '') {
            return null;
        }

        try {
            return Carbon::parse($date)->toIso8601String();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Número para wa.me. Telefones ainda são salvos sem DDI (só Brasil); 10–11 dígitos ganham o 55.
     * TODO i18n etapa 3 (telefone E.164) substitui esta regra.
     */
    public static function whatsapp(string $phone): string
    {
        $digits = preg_replace('/\D/', '', $phone);

        return match (true) {
            $digits === '' => '',
            strlen($digits) <= 11 => '55'.$digits,
            default => $digits,
        };
    }
}
