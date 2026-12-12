<?php

namespace App\Exceptions;

/**
 * A API do Mercado Pago não respondeu (erro HTTP, timeout, token recusado): não dá para concluir nada
 * sobre o pagamento. O webhook responde 5xx para o Mercado Pago reenviar a notificação.
 */
class MercadoPagoUnavailableException extends GatewayUnavailableException {}
