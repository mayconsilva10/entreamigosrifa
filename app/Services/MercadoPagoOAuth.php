<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\GatewayAccount;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Conexão da conta Mercado Pago do dono da rifa por OAuth (aplicação da plataforma).
 *
 * O dono autoriza no Mercado Pago, volta com um "code" e a plataforma troca por access/refresh token.
 * O access token vale 180 dias; o comando mercadopago:refresh-tokens renova antes de vencer.
 */
final class MercadoPagoOAuth
{
    private const AUTH_URL = 'https://auth.mercadopago.com.br/authorization';

    private const TOKEN_URL = 'https://api.mercadopago.com/oauth/token';

    /** Renova quando faltar menos que isso para vencer. */
    public const REFRESH_BEFORE_DAYS = 30;

    public function configured(): bool
    {
        return (string) config('services.mercadopago.client_id') !== '' && (string) config('services.mercadopago.client_secret') !== '';
    }

    public function redirectUri(): string
    {
        return route('admin.mercadopago.callback');
    }

    public function authorizationUrl(string $state): string
    {
        return self::AUTH_URL.'?'.http_build_query([
            'client_id' => config('services.mercadopago.client_id'),
            'response_type' => 'code',
            'platform_id' => 'mp',
            'state' => $state,
            'redirect_uri' => $this->redirectUri(),
        ]);
    }

    /** Troca o code do retorno pelos tokens e grava no dono. */
    public function connect(Customer $owner, string $code): bool
    {
        $data = $this->exchangeCode($code);

        return $data !== null && $this->store($owner, $data);
    }

    /**
     * Troca o code do retorno pelos tokens, sem gravar (permite comparar a conta nova com a atual antes de trocar).
     *
     * @return array<string, mixed>|null
     */
    public function exchangeCode(string $code): ?array
    {
        $result = $this->requestToken([
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $this->redirectUri(),
        ]);

        return empty($result['data']['access_token']) ? null : $result['data'];
    }

    /**
     * Renova o access token com o refresh token.
     * Se o Mercado Pago recusar a renovação (invalid_grant ou 401: autorização revogada), o dono fica marcado
     * com erro de token e o painel pede para reconectar.
     */
    public function refresh(Customer $owner): bool
    {
        $refreshToken = (string) $owner->mercadoPagoAccount?->credential('refresh_token');
        if ($refreshToken === '') {
            return false;
        }

        $result = $this->requestToken([
            'grant_type' => 'refresh_token',
            'refresh_token' => $refreshToken,
        ]);

        if ($result['status'] === 401 || $result['error'] === 'invalid_grant') {
            $owner->markMercadoPagoTokenError();

            return false;
        }

        return $this->store($owner, $result['data']);
    }

    /**
     * Grava os tokens na conta mercadopago do dono (e limpa o aviso de token recusado).
     *
     * @param  array<string, mixed>  $data
     */
    public function store(Customer $owner, array $data): bool
    {
        if (empty($data['access_token'])) {
            return false;
        }

        $credentials = ['access_token' => (string) $data['access_token']];
        if (! empty($data['refresh_token'])) {
            $credentials['refresh_token'] = (string) $data['refresh_token'];
        }

        $attributes = [
            'token_expires_at' => now()->addSeconds((int) ($data['expires_in'] ?? 15552000)),
            'token_error_at' => null,
        ];
        if (isset($data['user_id'])) {
            $attributes['external_account_id'] = (string) $data['user_id'];
        }
        if (! empty($data['public_key'])) {
            $attributes['public_key'] = (string) $data['public_key'];
        }

        GatewayAccount::saveMercadoPago($owner, $credentials, $attributes);

        return true;
    }

    /**
     * @param  array<string, string>  $params
     * @return array{data: array<string, mixed>, status: int, error: string}
     */
    private function requestToken(array $params): array
    {
        if (! $this->configured()) {
            return ['data' => [], 'status' => 0, 'error' => ''];
        }

        try {
            $response = Http::asForm()->acceptJson()->timeout(20)->post(self::TOKEN_URL, $params + [
                'client_id' => config('services.mercadopago.client_id'),
                'client_secret' => config('services.mercadopago.client_secret'),
            ]);

            if ($response->failed()) {
                $error = (string) data_get($response->json(), 'error', '');
                Log::warning('Mercado Pago OAuth falhou', ['status' => $response->status(), 'error' => $error]);

                return ['data' => [], 'status' => $response->status(), 'error' => $error];
            }

            return ['data' => (array) $response->json(), 'status' => $response->status(), 'error' => ''];
        } catch (Throwable $e) {
            Log::error('Mercado Pago OAuth: '.$e->getMessage());

            return ['data' => [], 'status' => 0, 'error' => ''];
        }
    }
}
