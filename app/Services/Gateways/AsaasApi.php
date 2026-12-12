<?php

namespace App\Services\Gateways;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Cliente HTTP da API v3 do Asaas para uma chave de API (usado pelo gateway do dono e pelo da plataforma).
 *
 * O ambiente vem do prefixo da chave ($aact_hmlg_ = sandbox, $aact_prod_ = produção). Nada do corpo vai para o log
 * (pode ter dados do comprador): só o método, o caminho sem ids, o status e os códigos de erro.
 */
class AsaasApi
{
    public const SANDBOX_URL = 'https://api-sandbox.asaas.com/v3';

    public const PRODUCTION_URL = 'https://api.asaas.com/v3';

    private const KEY_PREFIXES = ['$aact_hmlg_' => self::SANDBOX_URL, '$aact_prod_' => self::PRODUCTION_URL];

    private const TIMEOUT_SECONDS = 20;

    /** Status HTTP da última chamada (0 = sem resposta: timeout, erro de rede ou sem chave; null = nenhuma chamada). */
    private ?int $lastStatus = null;

    public function __construct(private string $apiKey) {}

    /** Endereço da API pelo prefixo da chave; null = chave vazia ou de formato desconhecido. */
    public static function baseUrlFor(string $apiKey): ?string
    {
        foreach (self::KEY_PREFIXES as $prefix => $url) {
            if (str_starts_with($apiKey, $prefix) && strlen($apiKey) > strlen($prefix)) {
                return $url;
            }
        }

        return null;
    }

    /** A chave tem formato válido (sandbox ou produção). */
    public function configured(): bool
    {
        return self::baseUrlFor($this->apiKey) !== null;
    }

    /** Status HTTP da última chamada (0 = sem resposta; null = nenhuma chamada). */
    public function lastStatus(): ?int
    {
        return $this->lastStatus;
    }

    /**
     * Corpo da resposta; null em falha (HTTP ≠ 2xx, timeout, sem chave), para não confundir erro com dado.
     *
     * @param  array<string, mixed>  $data  query (GET/DELETE) ou corpo JSON (POST/PUT)
     * @return array<string, mixed>|null
     */
    public function send(string $method, string $uri, array $data = []): ?array
    {
        $this->lastStatus = 0;

        if (! $this->configured()) {
            return null;
        }

        try {
            $client = $this->client();
            $response = in_array($method, ['GET', 'DELETE'], true)
                ? $client->send($method, $uri, $data === [] ? [] : ['query' => $data])
                : $client->send($method, $uri, ['json' => $data]);
            $this->lastStatus = $response->status();

            if (! $response->successful()) {
                Log::warning('Asaas '.$method.' '.self::logUri($uri).' falhou', ['status' => $response->status(), 'errors' => self::errorCodes($response)]);

                return null;
            }

            return (array) $response->json();
        } catch (Throwable $e) {
            Log::error('Asaas '.$method.' '.self::logUri($uri).': '.class_basename($e));

            return null;
        }
    }

    private function client(): PendingRequest
    {
        return Http::baseUrl((string) self::baseUrlFor($this->apiKey))
            ->withHeaders(['access_token' => $this->apiKey, 'User-Agent' => (Str::slug((string) config('app.name')) ?: 'rifa').'/1.0'])
            ->acceptJson()
            ->timeout(self::TIMEOUT_SECONDS);
    }

    /**
     * @return list<string>
     */
    private static function errorCodes(Response $response): array
    {
        return array_values(array_filter(array_map(
            fn ($error): string => is_array($error) ? (string) ($error['code'] ?? '') : '',
            (array) data_get($response->json(), 'errors', []),
        )));
    }

    /** Caminho sem ids (para agrupar no log). */
    private static function logUri(string $uri): string
    {
        return (string) preg_replace('#/(pay|cus)_[^/]+#', '/{id}', $uri);
    }
}
