<?php

namespace App\Services\Gateways;

/**
 * Pagamento como o gateway o reporta, já traduzido para o formato comum.
 */
final readonly class GatewayPayment
{
    /**
     * @param  array<string, mixed>  $raw  resposta original da API (não logar: pode conter dados do comprador)
     * @param  bool  $expired  encerrado pelo vencimento (Pix não pago no prazo), não por recusa
     */
    public function __construct(
        public string $id,
        public GatewayPaymentStatus $status,
        public string $rawStatus,
        public ?string $statusDetail,
        public ?string $externalReference,
        public float $amount,
        public ?string $currency,
        public ?string $collectorId,
        public array $raw = [],
        public bool $expired = false,
    ) {}

    public function isApproved(): bool
    {
        return $this->status === GatewayPaymentStatus::Approved;
    }
}
