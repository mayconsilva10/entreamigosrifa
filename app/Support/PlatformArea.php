<?php

namespace App\Support;

/**
 * Onde fica a gestão da plataforma (prefixo secreto) e quem pode chegar nela (lista de IPs).
 * Falha fechada: fora do ambiente local, sem PLATFORM_PATH as rotas nem são registradas.
 */
class PlatformArea
{
    /** Prefixo padrão, só no ambiente local. */
    public const LOCAL_DEFAULT_PATH = 'gestao';

    /** Prefixo das rotas da gestão, ou null quando a gestão não deve existir neste ambiente. */
    public static function path(): ?string
    {
        $path = trim((string) config('rifa.platform_path'), " /\t\n\r");

        if ($path !== '') {
            return $path;
        }

        return app()->environment('local') ? self::LOCAL_DEFAULT_PATH : null;
    }

    /**
     * IPs/CIDRs liberados (vazio = qualquer IP).
     *
     * @return list<string>
     */
    public static function allowedIps(): array
    {
        $ips = array_map('trim', explode(',', (string) config('rifa.platform_allowed_ips')));

        return array_values(array_filter($ips, fn (string $ip) => $ip !== ''));
    }
}
