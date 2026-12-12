<?php

namespace App\Services\Gateways;

/**
 * Como o dono conecta a conta dele no gateway (define o card em Configurações > Pagamentos).
 */
enum GatewayConnection: string
{
    /** Botão "Conectar": o dono autoriza no site do gateway e volta com o token (ex.: Mercado Pago). */
    case OAuth = 'oauth';

    /** O dono cola a chave de API gerada no painel do gateway (ex.: Asaas). */
    case ApiKey = 'api_key';
}
