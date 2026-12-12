<?php

namespace App\Services\Gateways;

/**
 * Link de pagamento (cartão, saldo, Pix) criado no gateway para o comprador pagar fora da página da rifa.
 */
final readonly class CheckoutLink
{
    /**
     * @param  ?string  $id  id do link no gateway (gateway_reference_id; no Mercado Pago, a preferência)
     */
    public function __construct(
        public ?string $id,
        public string $url,
    ) {}
}
