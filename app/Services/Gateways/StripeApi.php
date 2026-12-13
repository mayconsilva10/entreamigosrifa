<?php

namespace App\Services\Gateways;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Cliente HTTP da API do Stripe (sem SDK) para uma chave secreta: corpo form-encoded, autenticação Bearer.
 *
 * Nada do corpo vai para o log (pode ter dados do comprador): só o método, o caminho sem ids, o status e o código do erro.
 * A mesma chave serve teste (sk_test_/rk_test_) e produção (sk_live_/rk_live_): a URL é sempre api.stripe.com.
 */
class StripeApi
{
    public const BASE_URL = 'https://api.stripe.com/v1';

    private const KEY_PREFIXES = ['sk_test_', 'sk_live_', 'rk_test_', 'rk_live_'];

    private const TIMEOUT_SECONDS = 20;

    /** Status HTTP da última chamada (0 = sem resposta: timeout, erro de rede ou sem chave; null = nenhuma chamada). */
    private ?int $lastStatus = null;

    /**
     * Código e campo do erro da última chamada recusada (error.code/error.param; nunca o corpo inteiro).
     *
     * @var array{code: string, param: string}
     */
    private array $lastError = ['code' => '', 'param' => ''];

    public function __construct(private string $secretKey) {}

    /** A chave tem formato de chave secreta (ou restrita) do Stripe. */
    public static function isSecretKey(string $secretKey): bool
    {
        foreach (self::KEY_PREFIXES as $prefix) {
            if (str_starts_with($secretKey, $prefix) && strlen($secretKey) > strlen($prefix)) {
                return true;
            }
        }

        return false;
    }

    public function configured(): bool
    {
        return self::isSecretKey($this->secretKey);
    }

    /** Status HTTP da última chamada (0 = sem resposta; null = nenhuma chamada). */
    public function lastStatus(): ?int
    {
        return $this->lastStatus;
    }

    /** Campo apontado pelo erro da última chamada recusada (error.param; vazio quando não houve erro ou não veio campo). */
    public function lastErrorParam(): string
    {
        return $this->lastError['param'];
    }

    /** Código do erro da última chamada recusada (error.code ou error.type; vazio quando não houve erro). */
    public function lastErrorCode(): string
    {
        return $this->lastError['code'];
    }

    /** A última chamada respondeu que o recurso não existe nesta conta (404), o que não é falha da API. */
    public function lastCallWasNotFound(): bool
    {
        return $this->lastStatus === 404;
    }

    /**
     * Corpo da resposta; null em falha (HTTP ≠ 2xx, timeout, sem chave), para não confundir erro com dado.
     *
     * @param  array<string, mixed>  $data  query (GET/DELETE) ou corpo form-encoded (POST)
     * @param  ?string  $idempotencyKey  header Idempotency-Key (POST repetido com a mesma chave devolve o mesmo objeto)
     * @return array<string, mixed>|null
     */
    public function send(string $method, string $uri, array $data = [], ?string $idempotencyKey = null): ?array
    {
        $this->lastStatus = 0;
        $this->lastError = ['code' => '', 'param' => ''];

        if (! $this->configured()) {
            return null;
        }

        try {
            $client = $this->client();
            if ($idempotencyKey !== null) {
                $client = $client->withHeaders(['Idempotency-Key' => $idempotencyKey]);
            }

            $response = in_array($method, ['GET', 'DELETE'], true)
                ? $client->send($method, $uri, $data === [] ? [] : ['query' => $data])
                : $client->asForm()->send($method, $uri, ['form_params' => $data]);
            $this->lastStatus = $response->status();

            if (! $response->successful()) {
                $this->lastError = ['code' => self::errorCode($response), 'param' => (string) data_get($response->json(), 'error.param', '')];
                Log::warning('Stripe '.$method.' '.self::logUri($uri).' falhou', ['status' => $response->status(), 'error' => $this->lastError['code']]);

                return null;
            }

            return (array) $response->json();
        } catch (Throwable $e) {
            Log::error('Stripe '.$method.' '.self::logUri($uri).': '.class_basename($e));

            return null;
        }
    }

    /**
     * Confere o header Stripe-Signature ("t=...,v1=...") contra o corpo cru: HMAC-SHA256 de "{t}.{payload}" com o segredo
     * do webhook, em tempo constante, e o carimbo dentro da tolerância (contra reenvio de notificação antiga).
     */
    public static function hasValidSignature(string $payload, string $header, string $secret, int $toleranceSeconds = 300, ?int $now = null): bool
    {
        if ($secret === '' || $header === '' || $payload === '') {
            return false;
        }

        $timestamp = null;
        $signatures = [];
        foreach (explode(',', $header) as $part) {
            [$name, $value] = array_pad(explode('=', trim($part), 2), 2, '');
            if ($name === 't' && ctype_digit($value)) {
                $timestamp = (int) $value;
            } elseif ($name === 'v1' && $value !== '') {
                $signatures[] = $value;
            }
        }

        if ($timestamp === null || $signatures === [] || abs(($now ?? time()) - $timestamp) > $toleranceSeconds) {
            return false;
        }

        $expected = hash_hmac('sha256', $timestamp.'.'.$payload, $secret);

        foreach ($signatures as $signature) {
            if (hash_equals($expected, $signature)) {
                return true;
            }
        }

        return false;
    }

    private function client(): PendingRequest
    {
        return Http::baseUrl(self::BASE_URL)
            ->withToken($this->secretKey)
            ->withHeaders(['User-Agent' => (Str::slug((string) config('app.name')) ?: 'rifa').'/1.0'])
            ->acceptJson()
            ->timeout(self::TIMEOUT_SECONDS);
    }

    private static function errorCode(Response $response): string
    {
        return (string) (data_get($response->json(), 'error.code') ?? data_get($response->json(), 'error.type') ?? '');
    }

    /** Caminho sem ids (para agrupar no log). */
    private static function logUri(string $uri): string
    {
        return (string) preg_replace('#/(pi|cs|ch|re|acct|we)_[^/]+#', '/{id}', $uri);
    }
}
