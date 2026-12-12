<?php

namespace App\Http\Controllers\Platform;

use App\Services\Platform\PlatformGatewaySettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Recebimento da plataforma (seção de Configurações, só Owner): conectar, testar, desconectar e escolher o gateway
 * ativo da taxa de liberação. Tudo auditado em PlatformGatewaySettings; credenciais nunca voltam para a sessão (sem withInput).
 */
class GatewaySettingsController extends PlatformController
{
    public function __construct(private PlatformGatewaySettings $settings) {}

    public function connect(Request $request, string $gateway): RedirectResponse
    {
        $this->ensureGateway($gateway);

        $input = $this->settings->credentialsFrom($gateway, $request->all());
        foreach ($input as $value) {
            if (mb_strlen($value) > PlatformGatewaySettings::CREDENTIAL_MAX) {
                return $this->back($gateway, 'danger', __('platform.settings.gateways.flash.rejected'));
            }
        }

        $result = $this->settings->connect($gateway, $input, $this->admin());

        return match ($result) {
            PlatformGatewaySettings::CONNECTED => $this->back($gateway, 'success', __('platform.settings.gateways.flash.connected')),
            PlatformGatewaySettings::MISSING => $this->back($gateway, 'danger', __('platform.settings.gateways.flash.missing')),
            default => $this->back($gateway, 'danger', __('platform.settings.gateways.flash.rejected')),
        };
    }

    public function test(string $gateway): RedirectResponse
    {
        $this->ensureGateway($gateway);

        return match ($this->settings->test($gateway, $this->admin())) {
            PlatformGatewaySettings::TESTED => $this->back($gateway, 'success', __('platform.settings.gateways.flash.tested')),
            PlatformGatewaySettings::NOT_CONNECTED => $this->back($gateway, 'danger', __('platform.settings.gateways.flash.not_connected')),
            default => $this->back($gateway, 'danger', __('platform.settings.gateways.flash.test_failed')),
        };
    }

    public function activate(Request $request): RedirectResponse
    {
        $gateway = (string) $request->input('gateway', '');
        $this->ensureGateway($gateway);
        $previous = $this->settings->activeKey();

        return match ($this->settings->activate($gateway, $this->admin())) {
            PlatformGatewaySettings::ACTIVATED => $this->back($gateway, 'success', $previous !== null && $previous !== $gateway
                ? __('platform.settings.gateways.flash.switched', [
                    'gateway' => $this->settings->gateway($gateway)->label(),
                    'previous' => $this->settings->gateway($previous)->label(),
                ])
                : __('platform.settings.gateways.flash.activated', ['gateway' => $this->settings->gateway($gateway)->label()])),
            PlatformGatewaySettings::UNCHANGED => $this->back($gateway, 'success', __('platform.settings.gateways.flash.unchanged')),
            PlatformGatewaySettings::NOT_CONNECTED => $this->back($gateway, 'danger', __('platform.settings.gateways.flash.not_connected')),
            default => $this->back($gateway, 'danger', __('platform.settings.gateways.flash.activate_failed')),
        };
    }

    public function disconnect(string $gateway): RedirectResponse
    {
        $this->ensureGateway($gateway);

        return match ($this->settings->disconnect($gateway, $this->admin())) {
            PlatformGatewaySettings::DISCONNECTED => $this->back($gateway, 'success', __('platform.settings.gateways.flash.disconnected')),
            PlatformGatewaySettings::ACTIVE => $this->back($gateway, 'danger', __('platform.settings.gateways.flash.disconnect_active')),
            default => $this->back($gateway, 'danger', __('platform.settings.gateways.flash.not_connected')),
        };
    }

    /** Gateway fora do registro = 404, como o resto da gestão. */
    private function ensureGateway(string $gateway): void
    {
        abort_unless($this->settings->has($gateway), 404);
    }

    private function back(string $gateway, string $type, string $message): RedirectResponse
    {
        return redirect()->to(route('platform.settings.index').'#adm-pgw-'.$gateway)->with('toast', [$type, $message]);
    }
}
