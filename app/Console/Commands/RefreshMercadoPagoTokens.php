<?php

namespace App\Console\Commands;

use App\Models\Customer;
use App\Services\MercadoPago;
use App\Services\MercadoPagoOAuth;
use App\Support\Heartbeat;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Renova os tokens OAuth do Mercado Pago dos donos antes de vencerem (validade de 180 dias).
 * A falha de um dono é registrada e não interrompe os demais; renovação recusada marca o dono para reconectar.
 * Também identifica a conta (mp_user_id) dos donos com token manual que ainda não a têm.
 */
class RefreshMercadoPagoTokens extends Command
{
    protected $signature = 'mercadopago:refresh-tokens';

    protected $description = 'Renova os tokens OAuth do Mercado Pago que vencem nos próximos dias';

    public function handle(MercadoPagoOAuth $oauth): int
    {
        $accounts = $this->rememberManualAccounts();
        if ($accounts > 0) {
            $this->info("Contas de token manual identificadas: {$accounts}.");
        }

        if (! $oauth->configured()) {
            $this->warn('MP_CLIENT_ID/MP_CLIENT_SECRET não configurados.');
            Heartbeat::beat('mercadopago:refresh-tokens');

            return self::SUCCESS;
        }

        $renewed = $failed = 0;

        Customer::query()
            ->whereNotNull('mp_refresh_token')
            ->where('mp_token_expires_at', '<=', now()->addDays(MercadoPagoOAuth::REFRESH_BEFORE_DAYS))
            ->chunkById(50, function ($owners) use ($oauth, &$renewed, &$failed) {
                foreach ($owners as $owner) {
                    try {
                        $ok = $oauth->refresh($owner);
                    } catch (Throwable $e) {
                        $ok = false;
                        Log::error('Renovação do token Mercado Pago: '.$e->getMessage(), ['owner' => $owner->id]);
                    }

                    if ($ok) {
                        $renewed++;
                    } else {
                        $failed++;
                        Log::warning('Token Mercado Pago do dono não renovado', ['owner' => $owner->id, 'token_error' => $owner->hasMercadoPagoTokenError()]);
                    }
                }
            });

        $this->info("Renovados: {$renewed}. Falhas: {$failed}.");
        Heartbeat::beat('mercadopago:refresh-tokens');

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Donos com token manual e sem a conta conhecida (salvos antes da consulta a /users/me ou que desconectaram o OAuth):
     * preenche mp_user_id. Falha na consulta só fica para a próxima execução.
     */
    private function rememberManualAccounts(): int
    {
        $found = 0;

        Customer::query()
            ->whereNull('mp_user_id')
            ->whereNull('mp_access_token')
            ->where('settings', 'like', '%access_token%')
            ->chunkById(50, function ($owners) use (&$found) {
                foreach ($owners as $owner) {
                    if (MercadoPago::rememberManualAccount($owner)) {
                        $found++;
                    }
                }
            });

        return $found;
    }
}
