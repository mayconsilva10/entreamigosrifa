<?php

namespace App\Support;

use DateTimeInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Última execução dos comandos agendados (cache "platform.heartbeat.<comando>"), lida pela tela Operação da gestão.
 * Cada comando agendado chama beat() no fim, com sucesso ou falha parcial.
 */
final class Heartbeat
{
    public static function key(string $command): string
    {
        return 'platform.heartbeat.'.$command;
    }

    public static function beat(string $command): void
    {
        Cache::forever(self::key($command), now()->getTimestamp());
    }

    public static function last(string $command): ?Carbon
    {
        $value = Cache::get(self::key($command));

        if ($value instanceof DateTimeInterface) {
            return Carbon::instance($value);
        }

        return is_numeric($value) ? Carbon::createFromTimestamp((int) $value, config('app.timezone')) : null;
    }
}
