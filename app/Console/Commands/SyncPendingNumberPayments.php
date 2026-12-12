<?php

namespace App\Console\Commands;

use App\Models\NumberPayment;
use App\Services\Gateways\GatewayPaymentStatus;
use App\Services\NumberPaymentSync;
use App\Support\Heartbeat;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * Rede de segurança da baixa automática: consulta no gateway de cada pagamento os pagamentos de números
 * (webhook perdido, colaborador que fechou a página, Pix substituído pago mesmo assim).
 *
 * Cada consulta à API tem teto de --limit por execução, em rodízio (checked_at nulo primeiro, depois o mais antigo;
 * checked_at é gravado a cada consulta, com resposta ou não), para nenhum pagamento ficar sem consulta:
 * - pendentes dentro da validade + tolerância;
 * - substituídos/expirados dentro da validade + tolerância: pagos tarde não se perdem;
 * - pendentes vencidos há mais que a tolerância: só expiram depois de consultados (até --limit por execução;
 *   se a API falhar, continuam pendentes e entram na próxima execução);
 * - Checkout Pro em análise (in_process/authorized/pending) vencido: continua pendente e é reconsultado a cada
 *   IN_REVIEW_CHECK_MINUTES (até --limit por execução) por até NumberPayment::IN_REVIEW_MAX_DAYS; depois disso vence;
 * - Checkout Pro aprovado com a preferência ainda não expirada (falha na hora da baixa): expira o link;
 * - encerrados sem pagar dentro da tolerância e com a reserva ainda não liberada: libera (releaseIfUnpaid; Pix que o
 *   Mercado Pago ainda dá como aberto só depois de rifa.pix_release_grace_minutes e do cancelamento confirmado lá).
 * Pagamento com a trava do comprador ocupada é pulado e entra na próxima execução.
 */
class SyncPendingNumberPayments extends Command
{
    protected $signature = 'payments:sync-pending
        {--grace=60 : Minutos após o vencimento em que ainda se consulta o pagamento}
        {--limit=100 : Máximo de pagamentos consultados por tipo de consulta em cada execução}';

    /** Intervalo mínimo entre consultas de um Checkout Pro em análise depois da validade do link. */
    private const IN_REVIEW_CHECK_MINUTES = 30;

    protected $description = 'Confere no gateway de cada pagamento os pagamentos de números e dá baixa nos aprovados';

    public function handle(NumberPaymentSync $sync): int
    {
        $grace = max(0, (int) $this->option('grace'));
        $limit = max(0, (int) $this->option('limit'));
        $startedAt = now()->startOfSecond();
        $cutoff = now()->subMinutes($grace);
        $approved = 0;

        $count = function (NumberPayment $payment) use ($sync, &$approved): NumberPayment {
            $payment = $sync->sync($payment);
            if ($payment->isApproved()) {
                $approved++;
            }

            return $payment;
        };

        $this->inRotation(NumberPayment::query()
            ->pending()
            ->where(fn (Builder $query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', $cutoff)), $limit)
            ->each($count);

        $this->inRotation(NumberPayment::query()
            ->where('expires_at', '>', $cutoff)
            ->where(fn (Builder $query) => $query
                ->where(fn (Builder $ended) => $ended
                    ->whereIn('status', [NumberPayment::STATUS_SUPERSEDED, NumberPayment::STATUS_EXPIRED])
                    ->where(fn (Builder $live) => $live
                        ->where('method', NumberPayment::METHOD_CHECKOUT_PRO)
                        ->orWhere(fn (Builder $open) => $open->gatewayStatusNotIn(GatewayPaymentStatus::finalStatuses()))))
                // Cartão recusado pode ser tentado de novo no mesmo link (webhook perdido não perde a aprovação)
                ->orWhere(fn (Builder $retry) => $retry
                    ->where('status', NumberPayment::STATUS_REJECTED)
                    ->where('method', NumberPayment::METHOD_CHECKOUT_PRO))), $limit)
            ->each($count);

        $expired = 0;
        $stillPending = 0;

        $this->inRotation(NumberPayment::query()
            ->pending()
            ->where('expires_at', '<=', $cutoff)
            // Fora os Checkout Pro em análise dentro do teto (consulta própria abaixo); gatewayStatusNotIn já inclui o status nulo
            ->where(fn (Builder $query) => $query
                ->where('method', '!=', NumberPayment::METHOD_CHECKOUT_PRO)
                ->orWhere(fn (Builder $closed) => $closed->gatewayStatusNotIn(GatewayPaymentStatus::openStatuses()))
                ->orWhereNull('created_at')
                ->orWhere('created_at', '<=', now()->subDays(NumberPayment::IN_REVIEW_MAX_DAYS))), $limit)
            ->each(function (NumberPayment $payment) use ($count, &$expired, &$stillPending) {
                $payment = $count($payment);
                if ($payment->isPending()) {
                    $stillPending++;
                } elseif (! $payment->isApproved()) {
                    $expired++;
                }
            });

        // Checkout Pro em análise (cartão, boleto) depois da validade do link: segue pendente até o status final, dentro do teto
        $inReview = 0;
        $this->inRotation(NumberPayment::query()
            ->inReview()
            ->whereIn('status', [NumberPayment::STATUS_PENDING, NumberPayment::STATUS_SUPERSEDED, NumberPayment::STATUS_EXPIRED, NumberPayment::STATUS_REJECTED])
            ->where('expires_at', '<=', $cutoff)
            ->where(fn (Builder $query) => $query->whereNull('checked_at')->orWhere('checked_at', '<=', now()->subMinutes(self::IN_REVIEW_CHECK_MINUTES))), $limit)
            ->each(function (NumberPayment $payment) use ($count, &$inReview) {
                if ($count($payment)->isInReview()) {
                    $inReview++;
                }
            });

        // Link do cartão pago uma vez só: expira a preferência que não expirou na hora da baixa
        $preferences = 0;
        $this->inRotation(NumberPayment::query()
            ->where('status', NumberPayment::STATUS_APPROVED)
            ->where('method', NumberPayment::METHOD_CHECKOUT_PRO)
            ->whereNotNull('gateway_reference_id')
            ->whereNull('preference_expired_at'), $limit)
            ->each(function (NumberPayment $payment) use ($sync, &$preferences) {
                if ($sync->expireApprovedPreference($payment)) {
                    $preferences++;
                }
            });

        // Liberação que não rodou na hora (cobrança nova do comprador em criação, Pix ainda na tolerância): o status já veio da API
        $released = 0;
        NumberPayment::query()
            ->whereIn('status', [NumberPayment::STATUS_REJECTED, NumberPayment::STATUS_EXPIRED])
            ->whereNull('released_at')
            ->whereNull('issue')
            ->whereNotNull('customer_id')
            ->where('updated_at', '>', $cutoff->copy()->subMinutes(NumberPaymentSync::pixReleaseGraceMinutes()))
            // Já consultado (e com a liberação tentada) nesta execução: não cancela o mesmo Pix duas vezes
            ->where(fn (Builder $query) => $query->whereNull('checked_at')->orWhere('checked_at', '<', $startedAt))
            ->with('raffle')
            ->chunkById(100, function ($payments) use ($sync, &$released) {
                foreach ($payments as $payment) {
                    $released += count($sync->releaseIfUnpaid($payment));
                }
            });

        $this->info("Aprovados: {$approved}. Encerrados: {$expired}. Sem resposta da API: {$stillPending}. Em análise: {$inReview}. Links expirados: {$preferences}. Números liberados: {$released}.");
        Heartbeat::beat('payments:sync-pending');

        return self::SUCCESS;
    }

    /**
     * Até $limit pagamentos em rodízio: nunca consultados primeiro, depois a consulta mais antiga.
     *
     * @return Collection<int, NumberPayment>
     */
    private function inRotation(Builder $query, int $limit): Collection
    {
        return $query
            ->with('raffle.customer')
            ->orderByRaw('CASE WHEN checked_at IS NULL THEN 0 ELSE 1 END')
            ->orderBy('checked_at')
            ->orderBy('id')
            ->limit($limit)
            ->get();
    }
}
