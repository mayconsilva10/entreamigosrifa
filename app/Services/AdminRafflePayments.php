<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\NumberPayment;
use App\Models\Raffle;
use App\Models\RaffleNumber;
use App\Services\Gateways\PaymentGateways;

/**
 * Aba "Pagamentos" da gestão da rifa: pagamentos dos números (em qualquer gateway), ocorrências com a ação sugerida
 * e pendentes gerados numa conta que não é mais a conectada (sem baixa automática: conferência manual).
 */
final class AdminRafflePayments
{
    /** Quantidade máxima de pagamentos listados (mais recentes primeiro). */
    public const LIMIT = 200;

    /** Valor do filtro ?payments=issues ("Com ocorrência"). */
    public const FILTER_ATTENTION = 'issues';

    /** Status em que "Conferir agora" consulta a API (o superseded ainda pode ter sido pago). */
    public const CHECKABLE_STATUSES = [NumberPayment::STATUS_PENDING, NumberPayment::STATUS_SUPERSEDED];

    public function __construct(private PaymentGateways $gateways) {}

    /**
     * @return array{items: list<array{payment: NumberPayment, other_account: bool, attention: bool, checkable: bool, resolvable: bool, issue: string|null}>, total: int, attention: int}
     */
    public function list(Raffle $raffle, bool $onlyAttention = false): array
    {
        $ownerAccounts = $this->ownerAccounts($raffle);
        $base = NumberPayment::query()->where('raffle_id', $raffle->id);

        $payments = (clone $base)
            ->when($onlyAttention, fn ($query) => $query->needsAttention($ownerAccounts))
            ->with('customer:id,name')
            ->latest('id')
            ->limit(self::LIMIT)
            ->get();

        $holders = $this->holdersOf($raffle, $payments->where('issue', NumberPayment::ISSUE_NUMBERS_TAKEN)->pluck('issue_numbers')->flatten()->all());

        $items = $payments->map(function (NumberPayment $payment) use ($raffle, $ownerAccounts, $holders) {
            $otherAccount = $payment->isFromOtherAccount($ownerAccounts);

            return [
                'payment' => $payment,
                'other_account' => $otherAccount,
                'attention' => $otherAccount || $payment->hasOpenIssue(),
                'checkable' => ! $otherAccount && in_array($payment->status, self::CHECKABLE_STATUSES, true),
                'resolvable' => $payment->hasOpenIssue(),
                'issue' => $payment->hasIssue() ? $this->issueText($raffle, $payment, $holders) : null,
            ];
        })->values()->all();

        return [
            'items' => $items,
            'total' => (clone $base)->count(),
            'attention' => (clone $base)->needsAttention($ownerAccounts)->count(),
        ];
    }

    /**
     * Ocorrências em aberto + pendentes de outra conta por rifa do dono (contador da lista de rifas e do dashboard).
     *
     * @return array<int, int> raffle_id => quantidade
     */
    public function attentionByRaffle(Customer $owner): array
    {
        return NumberPayment::query()
            ->whereHas('raffle', fn ($raffle) => $raffle->where('customer_id', $owner->id))
            ->needsAttention($this->gateways->accountsOf($owner))
            ->selectRaw('raffle_id, count(*) as aggregate')
            ->groupBy('raffle_id')
            ->pluck('aggregate', 'raffle_id')
            ->map(fn ($count) => (int) $count)
            ->all();
    }

    /** Texto da ocorrência com a ação sugerida ao dono (texto puro: escapar ao exibir). */
    public function issueText(Raffle $raffle, NumberPayment $payment, array $holders = []): string
    {
        $numbers = array_map('intval', $payment->issue_numbers ?: $payment->numbers);
        $buyer = $this->buyerName($payment);
        $replace = [
            'numbers' => implode(', ', array_map(fn (int $number) => $raffle->label($number), $numbers)),
            'buyer' => $buyer,
        ];

        if ($payment->issue === NumberPayment::ISSUE_NUMBERS_TAKEN) {
            $owners = array_values(array_unique(array_filter(array_map(fn (int $number) => $holders[$number] ?? null, $numbers))));
            $replace['holders'] = $owners === [] ? __('admin.manage.payments.issue.other_buyer') : implode(', ', $owners);
        }

        $duplicateIds = array_values(array_map('strval', $payment->gateway_duplicate_payment_ids ?? []));
        if ($payment->issue === NumberPayment::ISSUE_DUPLICATE && $duplicateIds !== []) {
            return trans_choice('admin.manage.payments.issue.duplicate_link', count($duplicateIds), [
                'ids' => implode(', ', $duplicateIds),
                'buyer' => $buyer,
            ]);
        }

        if ($payment->issue === NumberPayment::ISSUE_REFUND_REPLACED) {
            $text = trans_choice('admin.manage.payments.issue.refund_replaced', count($numbers), $replace + ['id' => (string) $payment->gateway_payment_id]);

            // Ainda há tentativa repetida no mesmo link para devolver
            return $duplicateIds === [] ? $text : $text.' '.trans_choice('admin.manage.payments.issue.duplicate_link', count($duplicateIds), [
                'ids' => implode(', ', $duplicateIds),
                'buyer' => $buyer,
            ]);
        }

        $key = in_array($payment->issue, [
            NumberPayment::ISSUE_NUMBERS_TAKEN, NumberPayment::ISSUE_RAFFLE_CLOSED, NumberPayment::ISSUE_DUPLICATE,
            NumberPayment::ISSUE_REFUNDED_AFTER_APPROVAL, NumberPayment::ISSUE_CHARGEBACK, NumberPayment::ISSUE_AMOUNT_MISMATCH,
        ], true) ? $payment->issue : 'unknown';

        return trans_choice('admin.manage.payments.issue.'.$key, count($numbers), $replace);
    }

    public function buyerName(NumberPayment $payment): string
    {
        $name = trim((string) $payment->customer?->name);

        return $name !== '' ? $name : __('admin.manage.unknown_buyer');
    }

    /**
     * Conta conectada hoje pelo dono da rifa em cada gateway (null = nenhuma).
     *
     * @return array<string, string|null>
     */
    public function ownerAccounts(Raffle $raffle): array
    {
        $raffle->loadMissing('customer');

        return $this->gateways->accountsOf($raffle->customer);
    }

    /**
     * Quem tem hoje cada número (para "o número 12 pago por Ana já era de João").
     *
     * @param  list<int|string>  $numbers
     * @return array<int, string> número => nome
     */
    private function holdersOf(Raffle $raffle, array $numbers): array
    {
        if ($numbers === []) {
            return [];
        }

        return RaffleNumber::query()
            ->where('raffle_id', $raffle->id)
            ->whereIn('number', array_values(array_unique(array_map('intval', $numbers))))
            ->with('customer:id,name')
            ->get()
            ->mapWithKeys(fn (RaffleNumber $number) => [
                $number->number => trim((string) $number->customer?->name) ?: __('admin.manage.unknown_buyer'),
            ])
            ->all();
    }
}
