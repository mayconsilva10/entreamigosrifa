<?php

namespace App\Exceptions;

use Exception;

/**
 * A API do gateway de pagamento não respondeu (erro HTTP, timeout, credencial recusada): não dá para concluir nada
 * sobre o pagamento. O webhook responde 5xx para o gateway reenviar a notificação.
 */
class GatewayUnavailableException extends Exception {}
