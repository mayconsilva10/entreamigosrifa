<?php

namespace App\Services\Platform;

use App\Models\NumberPayment;
use App\Services\AdminRafflePayments;
use App\Services\NumberPaymentSync;
use App\Services\PlatformAudit;
use Illuminate\Support\Facades\DB;

/**
 * Ações da gestão sobre um pagamento de números, auditadas com antes/depois: sincronizar agora (mesma baixa do webhook,
 * com as credenciais do dono) e marcar a ocorrência como resolvida. Nada de reembolso: o dinheiro está na conta do dono.
 */
class PlatformPaymentActions
{
    public const SYNC_OTHER_ACCOUNT = 'other_account';

    public const SYNC_NOT_CHECKABLE = 'not_checkable';

    public const SYNC_APPROVED = 'approved';

    public const SYNC_UPDATED = 'updated';

    public const SYNC_UNCHANGED = 'unchanged';

    public function __construct(private NumberPaymentSync $sync, private AdminRafflePayments $payments) {}

    /** Pode ser consultado no gateway: pendente/substituído, gerado na conta conectada hoje pelo dono. */
    public function checkability(NumberPayment $payment): ?string
    {
        if (! $payment->raffle) {
            return self::SYNC_NOT_CHECKABLE;
        }

        return match (true) {
            ! in_array($payment->status, AdminRafflePayments::CHECKABLE_STATUSES, true) => self::SYNC_NOT_CHECKABLE,
            $payment->isFromOtherAccount($this->payments->ownerAccounts($payment->raffle)) => self::SYNC_OTHER_ACCOUNT,
            default => null,
        };
    }

    /** Consulta o gateway e aplica o resultado (NumberPaymentSync::sync); a consulta é auditada mesmo sem mudança. */
    public function sync(NumberPayment $payment): string
    {
        $blocked = $this->checkability($payment);
        if ($blocked !== null) {
            return $blocked;
        }

        // Registro completo (a tela carrega a rifa com colunas reduzidas)
        $payment = $payment->fresh(['raffle.customer']) ?? $payment;
        $before = $this->snapshot($payment);
        $synced = $this->sync->sync($payment)->fresh() ?? $payment;
        $after = $this->snapshot($synced);

        $result = match (true) {
            $synced->isApproved() && $before['status'] !== NumberPayment::STATUS_APPROVED => self::SYNC_APPROVED,
            $after !== $before => self::SYNC_UPDATED,
            default => self::SYNC_UNCHANGED,
        };

        PlatformAudit::record('number_payment.synced', $synced, ['before' => $before, 'after' => $after + ['result' => $result]]);

        return $result;
    }

    /**
     * Marca a ocorrência em aberto como resolvida (deixa de contar nos avisos do dono e da gestão, continua no histórico).
     * Retorna false quando ela já estava resolvida (nada muda, nada é auditado).
     */
    public function resolve(NumberPayment $payment, string $reason): bool
    {
        return DB::transaction(function () use ($payment, $reason) {
            $locked = NumberPayment::query()->lockForUpdate()->find($payment->id);

            if (! $locked?->hasOpenIssue()) {
                return false;
            }

            $locked->resolveIssue(null);
            $locked->save();

            PlatformAudit::record('number_payment.issue_resolved', $locked, [
                'before' => ['issue' => $locked->issue, 'issue_resolved_at' => null],
                'after' => ['issue' => $locked->issue, 'issue_resolved_at' => $locked->issue_resolved_at?->toIso8601String(), 'reason' => $reason],
            ]);

            return true;
        });
    }

    /** @return array{status: string, gateway_status: string|null, issue: string|null} */
    private function snapshot(NumberPayment $payment): array
    {
        return [
            'status' => (string) $payment->status,
            'gateway_status' => $payment->gateway_status,
            'issue' => $payment->issue,
        ];
    }
}
