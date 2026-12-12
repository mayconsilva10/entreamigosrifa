<?php

namespace App\Http\Controllers;

use App\Exceptions\GatewayUnavailableException;
use App\Services\Gateways\Platform\MercadoPagoPlatformGateway;
use App\Services\Gateways\Platform\PlatformGateways;
use App\Services\RaffleRelease;
use App\Services\ReleaseFee;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Rota antiga da conta Mercado Pago da plataforma (/admin/payments/notificationMp): retorno do Checkout Pro (GET) e
 * webhook (POST) das cobranças de liberação emitidas antes de /webhooks/{gateway}/platform. Entende a referência
 * "rl:{id}" e o id puro das cobranças antigas; a liberação passa por RaffleRelease.
 */
class MercadoPagoController extends Controller
{
    /** O dono volta do Checkout Pro com ?status=...&payment_id=...&external_reference=... (só o payment_id é usado). */
    public function back(Request $request, PlatformGateways $gateways, RaffleRelease $release): RedirectResponse|string
    {
        $approved = false;
        $raffleId = ReleaseFee::raffleIdFromReference((string) $request->query('external_reference'), acceptLegacyReference: true);
        $paymentId = (string) $request->query('payment_id', '');

        // Confere o pagamento direto na API, em vez de confiar na query string; só libera rifa que aguarda pagamento
        if ($raffleId !== null && $paymentId !== '') {
            try {
                $approved = $release->handlePayment($gateways->get(MercadoPagoPlatformGateway::KEY), $paymentId)?->id === $raffleId;
            } catch (GatewayUnavailableException) {
                $approved = false;
            }
        }

        return match ($request->query('redirectPage')) {
            'adminPanel' => redirect('/admin/sortition?status='.($approved ? 'mp_approved' : 'mp_not_approved')),
            'sortitionWebsite' => redirect('/share/'.$request->query('link_share')),
            default => '<h1>Entre em contato com o suporte pelo WhatsApp</h1>',
        };
    }

    /** Notificação (webhook) do Mercado Pago: mesmo tratamento do webhook genérico da plataforma. */
    public function webhook(Request $request, PlatformGateways $gateways, RaffleRelease $release): Response
    {
        return app(PlatformGatewayWebhookController::class)($request, MercadoPagoPlatformGateway::KEY, $gateways, $release);
    }
}
