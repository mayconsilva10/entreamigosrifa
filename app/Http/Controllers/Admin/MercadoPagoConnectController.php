<?php

namespace App\Http\Controllers\Admin;

use App\Models\Customer;
use App\Models\NumberPayment;
use App\Services\Gateways\MercadoPagoGateway;
use App\Services\MercadoPagoOAuth;
use App\Services\NumberPaymentSync;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Conexão da conta Mercado Pago do dono por OAuth: as vendas caem direto na conta dele
 * e a baixa dos números é automática (webhook + sincronização agendada).
 */
class MercadoPagoConnectController extends PanelController
{
    private const STATE_SESSION_KEY = 'mp_oauth_state';

    private const SETTINGS_URL = '/admin/customer/payment';

    public function connect(Request $request, MercadoPagoOAuth $oauth): RedirectResponse
    {
        if (! $oauth->configured()) {
            return redirect(self::SETTINGS_URL.'?status=mp_connect_failed');
        }

        $state = Str::random(40);
        $request->session()->put(self::STATE_SESSION_KEY, $state);

        return redirect()->away($oauth->authorizationUrl($state));
    }

    /** Retorno do Mercado Pago: ?code=...&state=... (ou ?error=... se o dono recusou). */
    public function callback(Request $request, MercadoPagoOAuth $oauth, NumberPaymentSync $sync): RedirectResponse
    {
        $expected = (string) $request->session()->pull(self::STATE_SESSION_KEY, '');
        $state = (string) $request->query('state', '');
        $code = (string) $request->query('code', '');

        if ($expected === '' || ! hash_equals($expected, $state) || $code === '') {
            return redirect(self::SETTINGS_URL.'?status=mp_connect_failed');
        }

        $data = $oauth->exchangeCode($code);
        if ($data === null) {
            return redirect(self::SETTINGS_URL.'?status=mp_connect_failed');
        }

        $owner = $this->customer();
        $previousAccount = (string) $owner->mercadoPagoAccountId();
        $newAccount = (string) ($data['user_id'] ?? '');
        $changedAccount = $owner->hasMercadoPagoConnected() && $previousAccount !== '' && $newAccount !== $previousAccount;

        // Troca de conta: confere os pendentes com o token antigo enquanto ainda dá (o recebedor tem de ser o dono)
        $stillPending = 0;
        if ($changedAccount) {
            $this->stampPendingAccount($owner, $previousAccount);
            $stillPending = $sync->syncPendingOf($owner, MercadoPagoGateway::KEY);
        }

        $oauth->store($owner, $data);

        return redirect(self::SETTINGS_URL.'?status='.($stillPending > 0 ? 'mp_connected_other_account' : 'mp_connected'));
    }

    /** Pendentes sem conta registrada foram gerados na conta antiga: o painel passa a pedir conferência manual. */
    private function stampPendingAccount(Customer $owner, string $account): void
    {
        NumberPayment::query()
            ->pending()
            ->where('gateway', MercadoPagoGateway::KEY)
            ->whereNull('gateway_collector_id')
            ->whereHas('raffle', fn ($raffle) => $raffle->where('customer_id', $owner->id))
            ->update(['gateway_collector_id' => $account]);
    }

    /**
     * Antes de apagar o token, confere os pagamentos pendentes na API. Se algum ainda pode ser pago,
     * pede confirmação (esses pagamentos deixariam de ter baixa automática).
     */
    public function disconnect(Request $request, NumberPaymentSync $sync): RedirectResponse
    {
        $owner = $this->customer();
        $gateway = new MercadoPagoGateway($owner);
        $stillPending = $gateway->isConnected() ? $sync->syncPendingOf($owner, MercadoPagoGateway::KEY) : 0;

        if ($stillPending > 0 && ! $request->boolean('confirm')) {
            return redirect(self::SETTINGS_URL.'?status=mp_disconnect_pending');
        }

        if ($owner->hasMercadoPagoConnected()) {
            $gateway->disconnect();
        } else {
            $gateway->forgetManualToken();
        }

        return redirect(self::SETTINGS_URL.'?status=mp_disconnected');
    }

    /**
     * Conexão simplificada: o dono cola o Access Token da aplicação dele no Mercado Pago. O token é conferido em /users/me
     * (falha = não salva) e a conta dona dele passa a ser o recebedor esperado. Com o OAuth conectado, o OAuth continua valendo.
     */
    public function storeToken(Request $request): RedirectResponse
    {
        $token = trim((string) $request->input('access_token', ''));
        if ($token === '' || strlen($token) > 500) {
            return redirect(self::SETTINGS_URL.'?status=mp_token_invalid');
        }

        $owner = $this->customer();
        $previousAccount = (string) $owner->mercadoPagoAccountId();
        $gateway = new MercadoPagoGateway($owner);

        if (! $gateway->connectWithApiKey($token)) {
            return redirect(self::SETTINGS_URL.'?status=mp_token_invalid');
        }

        $this->stampChangedAccount($owner, $previousAccount);

        return redirect(self::SETTINGS_URL.'?status=mp_token_connected');
    }

    /**
     * Token manual de outra conta (sem OAuth): os pendentes sem conta registrada foram gerados na conta anterior e
     * passam a pedir conferência manual.
     */
    private function stampChangedAccount(Customer $owner, string $previousAccount): void
    {
        $currentAccount = (string) $owner->mercadoPagoAccountId();

        if (! $owner->hasMercadoPagoConnected() && $previousAccount !== '' && $currentAccount !== $previousAccount) {
            $this->stampPendingAccount($owner, $previousAccount);
        }
    }
}
