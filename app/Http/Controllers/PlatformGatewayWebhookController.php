<?php

namespace App\Http\Controllers;

use App\Exceptions\GatewayUnavailableException;
use App\Services\Gateways\InvalidWebhookSignatureException;
use App\Services\Gateways\Platform\PlatformGateways;
use App\Services\RaffleRelease;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

/**
 * Webhook das cobranças da taxa de liberação recebidas na conta da plataforma (POST /webhooks/{gateway}/platform; a rota
 * antiga /admin/payments/notificationMp do Mercado Pago cai aqui também).
 */
class PlatformGatewayWebhookController extends Controller
{
    /**
     * O corpo só diz "qual pagamento olhar" (parseWebhook confere a assinatura quando o gateway tem segredo): o status
     * vem sempre da API, com as credenciais da plataforma para esse gateway (ativo ou não: cobranças antigas continuam
     * liberando).
     *
     * 200 para o que não é nosso ou já foi processado; 401 com assinatura inválida; 404 para gateway fora do registro;
     * 503 quando a API falhou, para o gateway reenviar (o polling da tela de liberação também confere).
     */
    public function __invoke(Request $request, string $gateway, PlatformGateways $gateways, RaffleRelease $release): Response
    {
        if (! $gateways->has($gateway)) {
            return response('', 404);
        }

        $platformGateway = $gateways->get($gateway);

        try {
            $paymentId = $platformGateway->parseWebhook($request);
        } catch (InvalidWebhookSignatureException) {
            Log::warning('Webhook da plataforma com assinatura inválida', ['gateway' => $gateway]);

            return response('', 401);
        }

        if ($paymentId === null || ! $platformGateway->isConfigured()) {
            return response('', 200);
        }

        try {
            $release->handlePayment($platformGateway, $paymentId);
        } catch (GatewayUnavailableException) {
            Log::warning('Webhook da plataforma: API do gateway indisponível, aguardando reenvio', ['gateway' => $gateway]);

            return response('', 503);
        }

        return response('', 200);
    }
}
