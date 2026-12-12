<?php

namespace App\Services\Gateways;

use Exception;

/**
 * Notificação recebida no webhook do dono com assinatura inválida (ou sem a assinatura exigida pelo gateway).
 * O webhook responde 401 e não consulta nada.
 */
class InvalidWebhookSignatureException extends Exception {}
