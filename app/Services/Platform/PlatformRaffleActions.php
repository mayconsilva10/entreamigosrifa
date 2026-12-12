<?php

namespace App\Services\Platform;

use App\Models\Raffle;
use App\Models\Transaction;
use App\Services\Gateways\GatewayPaymentStatus;
use App\Services\PlatformAudit;
use App\Services\RaffleNumbers;
use App\Support\Media;
use Illuminate\Support\Facades\DB;

/**
 * Ações da gestão sobre uma rifa, todas auditadas (PlatformAudit) com antes/depois e motivo:
 * suspender/reativar, liberar manualmente (Transaction gateway=manual aprovada), forçar finalização e excluir.
 * As validações de estado ficam no controller; aqui só a regra que muda dados.
 */
class PlatformRaffleActions
{
    public const GATEWAY_MANUAL = 'manual';

    public const KIND_COURTESY = 'courtesy';

    public const KIND_EXTERNAL = 'external';

    /** Liberada sem cobrança porque o cupom do dono cobriu toda a tarifa (ReleaseCoupons::releaseIfFree). */
    public const KIND_COUPON = 'coupon';

    public function __construct(private RaffleNumbers $raffleNumbers, private PlatformRaffleDetail $detail) {}

    /** Rótulo da origem de uma liberação manual (cortesia, pagamento por fora ou cupom). */
    public static function kindLabel(?string $kind): string
    {
        return __('platform.raffles.release.kind_'.(in_array($kind, [self::KIND_COURTESY, self::KIND_COUPON], true) ? $kind : self::KIND_EXTERNAL));
    }

    public function suspend(Raffle $raffle, string $reason): void
    {
        $raffle->suspend($reason);
        PlatformAudit::record('raffle.suspended', $raffle, [
            'before' => ['suspended' => false],
            'after' => ['suspended' => true, 'reason' => $raffle->suspended_reason],
        ]);
    }

    public function reactivate(Raffle $raffle, string $note = ''): void
    {
        $before = ['suspended' => true, 'suspended_at' => $raffle->suspended_at?->toIso8601String(), 'reason' => $raffle->suspended_reason];
        $raffle->reactivate();
        PlatformAudit::record('raffle.reactivated', $raffle, [
            'before' => $before,
            'after' => array_filter(['suspended' => false, 'reason' => $note], fn ($value) => $value !== ''),
        ]);
    }

    /**
     * Libera sem pagamento pelo Mercado Pago: cortesia (valor 0) ou pagamento recebido por fora (valor informado).
     * A transação entra no financeiro como qualquer tarifa aprovada (AdminPaymentHistory::amount lê transaction_amount).
     */
    public function releaseManually(Raffle $raffle, string $kind, float $amount, string $reason): Transaction
    {
        $amount = $kind === self::KIND_COURTESY ? 0.0 : round(max(0, $amount), 2);
        $admin = auth('platform')->user();

        return DB::transaction(function () use ($raffle, $kind, $amount, $reason, $admin) {
            $transaction = Transaction::query()->create([
                'raffle_id' => $raffle->id,
                'gateway' => self::GATEWAY_MANUAL,
                'status' => 'approved',
                'gateway_status' => GatewayPaymentStatus::Approved->value,
                'gateway_reference' => 'manual-'.$raffle->id.'-'.now()->format('YmdHis'),
                'payload' => json_encode([
                    'manual' => true,
                    'kind' => $kind,
                    'transaction_amount' => $amount,
                    'reason' => $reason,
                    'platform_admin_id' => $admin?->getKey(),
                ], JSON_UNESCAPED_UNICODE),
            ]);

            $before = ['status' => $raffle->status];
            $raffle->update(['status' => Raffle::STATUS_ACTIVE]);

            PlatformAudit::record('raffle.released_manually', $raffle, [
                'before' => $before,
                'after' => ['status' => Raffle::STATUS_ACTIVE, 'kind' => $kind, 'amount' => $amount, 'transaction_id' => $transaction->id, 'reason' => $reason],
            ]);

            return $transaction;
        });
    }

    /** Encerra a venda sem exigir ganhador (reservas soltas são liberadas, como na finalização do dono). */
    public function finish(Raffle $raffle, string $reason): void
    {
        $before = ['status' => $raffle->status];
        $this->raffleNumbers->releaseOrphans($raffle);
        $raffle->update(['status' => Raffle::STATUS_FINISHED]);

        PlatformAudit::record('raffle.finished', $raffle, [
            'before' => $before,
            'after' => ['status' => Raffle::STATUS_FINISHED, 'winners' => count($raffle->winnersList()), 'reason' => $reason],
        ]);
    }

    /**
     * Exclui a rifa (fotos, números e pagamentos não aprovados vão junto; tarifas ficam no financeiro sem a rifa).
     * Retorna a chave do bloqueio quando não pode (PlatformRaffleDetail::deletionBlocker), ou null quando excluiu.
     */
    public function delete(Raffle $raffle, string $reason): ?string
    {
        $blocker = $this->detail->deletionBlocker($raffle);
        if ($blocker !== null) {
            return $blocker;
        }

        $counts = $raffle->numberCounts();
        $snapshot = [
            'title' => $raffle->title,
            'share_code' => $raffle->share_code,
            'customer_id' => $raffle->customer_id,
            'status' => $raffle->status,
            'total_numbers' => $raffle->total_numbers,
            'reserved' => $counts['reserved'],
        ];

        DB::transaction(function () use ($raffle, $snapshot, $reason) {
            PlatformAudit::record('raffle.deleted', $raffle, ['before' => $snapshot, 'after' => ['deleted' => true, 'reason' => $reason]]);
            $raffle->delete();
        });

        foreach ($raffle->photosList() as $path) {
            Media::delete($path);
        }

        return null;
    }
}
