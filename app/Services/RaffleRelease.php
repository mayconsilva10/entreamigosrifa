<?php

namespace App\Services;

use App\Exceptions\GatewayUnavailableException;
use App\Models\Raffle;
use App\Models\Transaction;
use App\Services\Gateways\GatewayPayment;
use App\Services\Gateways\GatewayPaymentStatus;
use App\Services\Gateways\Platform\MercadoPagoPlatformGateway;
use App\Services\Gateways\Platform\PlatformGateway;
use App\Services\Gateways\Platform\PlatformGateways;
use Illuminate\Support\Facades\DB;

/**
 * Liberação da rifa pela taxa paga à plataforma, em qualquer gateway do registro (config rifa.platform_gateways).
 *
 * Só libera com o pagamento confirmado na API do gateway (o webhook e o retorno só dizem qual pagamento olhar): aprovado,
 * com a referência da rifa ("rl:{id}"; no Mercado Pago também o id puro das cobranças antigas), em BRL e com valor que
 * cobre a taxa (ReleaseFee::isPaidBy). Uma transação por pagamento, com a rifa travada, para nada ser registrado duas vezes.
 */
class RaffleRelease
{
    public function __construct(private PlatformGateways $gateways) {}

    /**
     * Procura no gateway ativo um pagamento aprovado da taxa e libera a rifa. Retorna se a rifa foi liberada agora
     * (false para rifa suspensa, que já saiu de "aguardando pagamento", sem gateway configurado ou com a API fora).
     */
    public function sync(Raffle $raffle): bool
    {
        if ($raffle->status !== Raffle::STATUS_AWAITING_PAYMENT || $raffle->isSuspended()) {
            return false;
        }

        $gateway = $this->gateways->active();
        $payment = $gateway?->findApprovedByReference($raffle);

        return $gateway !== null && $payment !== null && $this->approve($raffle, $payment, $gateway);
    }

    /**
     * Registra a transação do pagamento e muda a rifa para "em andamento". Retorna se a rifa foi liberada agora; não faz
     * nada quando o pagamento não paga a taxa ou a rifa já não aguarda pagamento.
     */
    public function approve(Raffle $raffle, GatewayPayment $payment, PlatformGateway $gateway): bool
    {
        $acceptLegacy = self::acceptsLegacyReference($gateway);

        return DB::transaction(function () use ($raffle, $payment, $gateway, $acceptLegacy): bool {
            $locked = Raffle::query()->lockForUpdate()->find($raffle->getKey());

            if ($locked === null || $locked->status !== Raffle::STATUS_AWAITING_PAYMENT
                || ! ReleaseFee::isPaidBy($locked, $payment, $acceptLegacy)) {
                return false;
            }

            $alreadyRecorded = Transaction::query()
                ->forGateway($gateway->key())
                ->where('gateway_reference', $payment->id)
                ->exists();

            if (! $alreadyRecorded) {
                Transaction::query()->create([
                    'raffle_id' => $locked->id,
                    'gateway' => $gateway->key(),
                    'status' => 'approved',
                    'gateway_status' => GatewayPaymentStatus::Approved->value,
                    'gateway_reference' => $payment->id,
                    'payload' => json_encode(self::payloadFor($payment, $gateway), JSON_UNESCAPED_UNICODE),
                ]);
            }

            $locked->update(['status' => Raffle::STATUS_ACTIVE]);
            $raffle->setRawAttributes($locked->getAttributes(), true);

            return true;
        });
    }

    /**
     * Pagamento avisado pelo webhook ou pelo retorno do checkout: consulta na API e, se pagar a taxa de uma rifa, libera.
     * Retorna a rifa paga por ele (liberada agora ou antes); null quando não é cobrança de liberação ou não está paga.
     *
     * @throws GatewayUnavailableException quando a API do gateway falhou (o webhook responde 503 para reenviar)
     */
    public function handlePayment(PlatformGateway $gateway, string $gatewayPaymentId): ?Raffle
    {
        $payment = $gateway->fetchPayment($gatewayPaymentId);

        if ($payment === null) {
            if ($gateway->lastCallFailed()) {
                throw new GatewayUnavailableException('API do gateway da plataforma indisponível: '.$gateway->key());
            }

            return null;
        }

        $acceptLegacy = self::acceptsLegacyReference($gateway);
        $raffleId = ReleaseFee::raffleIdFromReference($payment->externalReference, $acceptLegacy);
        $raffle = $raffleId !== null ? Raffle::query()->find($raffleId) : null;

        if ($raffle === null || ! ReleaseFee::isPaidBy($raffle, $payment, $acceptLegacy)) {
            return null;
        }

        $this->approve($raffle, $payment, $gateway);

        return $raffle;
    }

    /** O Mercado Pago ainda recebe pagamentos das cobranças antigas, com o id puro da rifa na referência. */
    private static function acceptsLegacyReference(PlatformGateway $gateway): bool
    {
        return $gateway->key() === MercadoPagoPlatformGateway::KEY;
    }

    /**
     * Resumo gravado na transação (lido pelo histórico e pelo financeiro); a resposta crua fica de fora por ter dados
     * do pagador.
     *
     * @return array{gateway: string, status: string, status_detail: ?string, transaction_amount: float, total_paid_amount: float, currency_id: ?string, external_reference: ?string}
     */
    private static function payloadFor(GatewayPayment $payment, PlatformGateway $gateway): array
    {
        $totalPaid = data_get($payment->raw, 'transaction_details.total_paid_amount');

        return [
            'gateway' => $gateway->key(),
            'status' => $payment->rawStatus,
            'status_detail' => $payment->statusDetail,
            'transaction_amount' => $payment->amount,
            'total_paid_amount' => is_numeric($totalPaid) ? (float) $totalPaid : $payment->amount,
            'currency_id' => $payment->currency,
            'external_reference' => $payment->externalReference,
        ];
    }
}
