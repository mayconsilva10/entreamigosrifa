<?php

namespace App\Services\Gateways;

use Carbon\CarbonImmutable;

/**
 * Pix criado no gateway para o comprador pagar na página da rifa.
 */
final readonly class PixCharge
{
    public function __construct(
        public string $id,
        public GatewayPaymentStatus $status,
        public string $qrCode,
        public string $qrCodeBase64,
        public ?CarbonImmutable $expiresAt,
    ) {}
}
