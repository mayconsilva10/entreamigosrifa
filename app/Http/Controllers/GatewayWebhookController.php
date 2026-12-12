<?php

namespace App\Http\Controllers;

use App\Exceptions\GatewayUnavailableException;
use App\Models\Customer;
use App\Services\Gateways\InvalidWebhookSignatureException;
use App\Services\Gateways\MercadoPagoGateway;
use App\Services\Gateways\PaymentGateways;
use App\Services\NumberPaymentSync;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

/**
 * Webhook dos pagamentos de números recebidos na conta do dono da rifa, em qualquer gateway do registro
 * (POST /webhooks/{gateway}/owner/{owner}; a rota antiga /webhooks/mercadopago/owner/{owner} cai aqui também).
 */
class GatewayWebhookController extends Controller
{
    /** Rota antiga do Mercado Pago (notification_url dos pagamentos já criados): mesmo tratamento do webhook genérico. */
    public function mercadoPagoOwner(Request $request, Customer $owner, PaymentGateways $gateways, NumberPaymentSync $sync): Response
    {
        return $this->owner($request, MercadoPagoGateway::KEY, $owner, $gateways, $sync);
    }

    /**
     * O corpo só diz "qual pagamento olhar" (parseWebhook, com a assinatura conferida pelo gateway): o status vem
     * sempre da API, com as credenciais do dono.
     *
     * 200 para o que não é nosso ou já foi processado (sem reenvio infinito); 401 com assinatura inválida; 404 para
     * gateway fora do registro; 503 quando a API do gateway falhou, para ele reenviar (o comando payments:sync-pending
     * também confere depois).
     */
    public function owner(Request $request, string $gateway, Customer $owner, PaymentGateways $gateways, NumberPaymentSync $sync): Response
    {
        if (! $gateways->has($gateway)) {
            return response('', 404);
        }

        $ownerGateway = $gateways->get($gateway, $owner);

        try {
            $paymentId = $ownerGateway->parseWebhook($request);
        } catch (InvalidWebhookSignatureException) {
            Log::warning('Webhook do dono com assinatura inválida', ['gateway' => $gateway, 'owner' => $owner->id]);

            return response('', 401);
        }

        if ($paymentId === null || ! $ownerGateway->isConnected()) {
            return response('', 200);
        }

        try {
            $sync->handleNotification($owner, $paymentId, $gateway);
        } catch (GatewayUnavailableException) {
            Log::warning('Webhook do dono: API do gateway indisponível, aguardando reenvio', ['gateway' => $gateway, 'owner' => $owner->id]);

            return response('', 503);
        }

        return response('', 200);
    }
}
