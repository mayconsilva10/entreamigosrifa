<?php

namespace App\Http\Controllers\Admin;

use App\Services\Gateways\AcceptsWebhookSecret;
use App\Services\Gateways\GatewayConnection;
use App\Services\Gateways\PaymentGateways;
use App\Services\NumberPaymentSync;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Configurações > Pagamentos, para qualquer gateway do registro: escolher o gateway ativo (onde caem os novos
 * pagamentos), conectar por chave de API colada e desconectar. O OAuth do Mercado Pago segue em MercadoPagoConnectController.
 */
class GatewayConnectController extends PanelController
{
    private const SETTINGS_URL = '/admin/customer/payment';

    /** Tamanho máximo aceito para a chave colada (as dos gateways têm bem menos). */
    private const API_KEY_MAX_LENGTH = 500;

    /** Marca o gateway escolhido como o que cobra os novos pagamentos (precisa estar conectado). */
    public function activate(Request $request, PaymentGateways $gateways): RedirectResponse
    {
        $key = (string) $request->input('gateway', '');
        $activated = $key !== '' && $gateways->activate($this->customer(), $key);

        return redirect(self::SETTINGS_URL.'?status='.($activated ? 'gateway_activated' : 'gateway_activate_failed'));
    }

    /**
     * Conecta (ou troca) a chave de API do dono. A chave só é gravada depois que o gateway a confere na API.
     * Trocando a chave, os pendentes são conferidos antes com a chave antiga enquanto ainda dá.
     */
    public function storeKey(Request $request, string $gateway, PaymentGateways $gateways, NumberPaymentSync $sync): RedirectResponse
    {
        abort_unless($gateways->has($gateway) && $gateways->classFor($gateway)::connection() === GatewayConnection::ApiKey, 404);

        $apiKey = trim((string) $request->input('api_key', ''));
        if ($apiKey === '' || mb_strlen($apiKey) > self::API_KEY_MAX_LENGTH) {
            return redirect(self::SETTINGS_URL.'?status=gateway_key_invalid');
        }

        $owner = $this->customer();
        $current = $gateways->get($gateway, $owner);

        if ($current->isConnected()) {
            $sync->syncPendingOf($owner, $gateway);
        }

        $connected = $current->connectWithApiKey($apiKey);

        return redirect(self::SETTINGS_URL.'?status='.($connected ? 'gateway_connected' : 'gateway_key_invalid'));
    }

    /**
     * Segredo do webhook (whsec_ do Stripe) colado pelo dono quando o endpoint não pôde ser criado sozinho (site sem https).
     * Só para gateway conectado que assina o webhook com segredo.
     */
    public function storeWebhookSecret(Request $request, string $gateway, PaymentGateways $gateways): RedirectResponse
    {
        abort_unless($gateways->has($gateway), 404);

        $instance = $gateways->get($gateway, $this->customer());
        abort_unless($instance instanceof AcceptsWebhookSecret, 404);

        $saved = $instance->storeWebhookSecret((string) $request->input('webhook_secret', ''));

        return redirect(self::SETTINGS_URL.'?status='.($saved ? 'gateway_webhook_saved' : 'gateway_webhook_invalid'));
    }

    /**
     * Antes de apagar as credenciais, confere os pendentes deste gateway na API. Se algum ainda pode ser pago,
     * pede confirmação (esses pagamentos deixariam de ter baixa automática).
     */
    public function disconnect(Request $request, string $gateway, PaymentGateways $gateways, NumberPaymentSync $sync): RedirectResponse
    {
        abort_unless($gateways->has($gateway), 404);

        $owner = $this->customer();
        $instance = $gateways->get($gateway, $owner);
        $stillPending = $instance->isConnected() ? $sync->syncPendingOf($owner, $gateway) : 0;

        if ($stillPending > 0 && ! $request->boolean('confirm')) {
            return redirect(self::SETTINGS_URL.'?status=gateway_disconnect_pending&gateway='.urlencode($gateway));
        }

        $instance->disconnect();

        return redirect(self::SETTINGS_URL.'?status=gateway_disconnected');
    }
}
