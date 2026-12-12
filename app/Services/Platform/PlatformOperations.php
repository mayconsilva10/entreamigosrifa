<?php

namespace App\Services\Platform;

use App\Services\Gateways\Platform\PlatformGateways;
use App\Services\PlatformAudit;
use App\Support\Heartbeat;
use App\Support\PersonalData;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\Console\Output\BufferedOutput;
use Throwable;

/**
 * Tela Operação da gestão: heartbeat dos comandos agendados, failed_jobs (reenviar/apagar), gateway da taxa de liberação
 * e credenciais do Mercado Pago (só sim/não), debug ligado em produção e últimos erros do laravel.log com tokens/e-mails mascarados.
 * Toda escrita (rodar comando, reenviar/apagar job) é auditada; nenhum segredo sai daqui.
 */
class PlatformOperations
{
    /**
     * Comandos que a gestão acompanha e pode rodar: slug da rota => [comando, intervalo agendado em minutos].
     *
     * @var array<string, array{command: string, interval: int}>
     */
    public const COMMANDS = [
        'sync-pending' => ['command' => 'payments:sync-pending', 'interval' => 5],
        'refresh-tokens' => ['command' => 'mercadopago:refresh-tokens', 'interval' => 1440],
        'release-reservations' => ['command' => 'raffles:release-expired-reservations', 'interval' => 5],
    ];

    /** Atrasado quando a última execução passou de LATE_FACTOR × intervalo. */
    public const LATE_FACTOR = 2;

    public const FAILED_JOBS_LIMIT = 20;

    public const LOG_LIMIT = 50;

    public const LOG_MESSAGE_MAX = 400;

    /** Só o fim do arquivo é lido (log grande não pesa na tela). */
    private const LOG_TAIL_BYTES = 1048576;

    private const RUN_LOCK_SECONDS = 900;

    public const ERROR_LEVELS = ['ERROR', 'CRITICAL', 'ALERT', 'EMERGENCY'];

    /**
     * @return array<string, array{command: string, interval: int, last: Carbon|null, late: bool}>
     */
    public function heartbeats(): array
    {
        $heartbeats = [];
        foreach (self::COMMANDS as $slug => $definition) {
            $last = Heartbeat::last($definition['command']);
            $heartbeats[$slug] = $definition + [
                'last' => $last,
                'late' => $last === null || $last->lt(now()->subMinutes($definition['interval'] * self::LATE_FACTOR)),
            ];
        }

        return $heartbeats;
    }

    /**
     * Configuração sensível reduzida a sim/não (nunca o valor). platform_gateway = há gateway que cobra a taxa de
     * liberação (conta ativa na gestão ou, sem ela, o token do Mercado Pago no .env como reserva).
     *
     * @return array{platform_gateway: bool, mp_oauth: bool, mp_webhook: bool, debug_in_production: bool, debug: bool, environment: string}
     */
    public function checks(): array
    {
        $filled = fn (string $key): bool => trim((string) config('services.mercadopago.'.$key)) !== '';

        return [
            'platform_gateway' => app(PlatformGateways::class)->active() !== null,
            'mp_oauth' => $filled('client_id') && $filled('client_secret'),
            'mp_webhook' => $filled('webhook_secret'),
            'debug' => (bool) config('app.debug'),
            'debug_in_production' => (bool) config('app.debug') && app()->environment('production'),
            'environment' => (string) app()->environment(),
        ];
    }

    /**
     * Jobs que falharam: total + os mais recentes (sem payload; exceção só na 1ª linha, mascarada).
     *
     * @return array{count: int, items: list<array{id: string, job: string, connection: string, queue: string, failed_at: Carbon|null, exception: string}>}
     */
    public function failedJobs(): array
    {
        if (! $this->hasFailedJobsTable()) {
            return ['count' => 0, 'items' => []];
        }

        $items = [];
        foreach ($this->failedJobsQuery()->orderByDesc('id')->limit(self::FAILED_JOBS_LIMIT)->get() as $row) {
            $items[] = [
                'id' => (string) ($row->uuid ?? $row->id),
                'job' => $this->jobName((string) $row->payload),
                'connection' => (string) $row->connection,
                'queue' => (string) $row->queue,
                'failed_at' => $row->failed_at ? Carbon::parse($row->failed_at) : null,
                'exception' => Str::limit(self::mask(strtok((string) $row->exception, "\n") ?: ''), self::LOG_MESSAGE_MAX),
            ];
        }

        return ['count' => $this->failedJobsQuery()->count(), 'items' => $items];
    }

    /** Nome do job a partir do payload (displayName), sem expor os dados dele. */
    private function jobName(string $payload): string
    {
        $data = json_decode($payload, true);
        $name = is_array($data) ? (string) ($data['displayName'] ?? $data['job'] ?? '') : '';

        return $name === '' ? '—' : class_basename($name);
    }

    /**
     * Roda um dos comandos acompanhados na hora (síncrono, um por vez) e audita. Resultado = código de saída + última linha mascarada.
     *
     * @return array{status: 'ok'|'failed'|'busy', output: string}
     */
    public function run(string $slug): array
    {
        $command = self::COMMANDS[$slug]['command'];
        $lock = Cache::lock('platform.operations.run.'.$slug, self::RUN_LOCK_SECONDS);

        if (! $lock->get()) {
            return ['status' => 'busy', 'output' => ''];
        }

        $buffer = new BufferedOutput;

        try {
            $exitCode = Artisan::call($command, [], $buffer);
        } catch (Throwable $e) {
            report($e);
            $exitCode = 1;
        } finally {
            $lock->release();
        }

        $lines = array_values(array_filter(array_map('trim', explode("\n", $buffer->fetch()))));
        $output = Str::limit(self::mask((string) end($lines)), 300);

        PlatformAudit::record('operations.command_run', null, ['after' => ['command' => $command, 'exit_code' => $exitCode]]);

        return ['status' => $exitCode === 0 ? 'ok' : 'failed', 'output' => $output];
    }

    /** Job falho existente (uuid ou id) com nome para a auditoria; null se não houver. */
    public function findFailedJob(string $id): ?array
    {
        if (! $this->hasFailedJobsTable()) {
            return null;
        }

        $column = Schema::connection($this->failedJobsConnection())->hasColumn($this->failedJobsTable(), 'uuid') ? 'uuid' : 'id';
        $row = $this->failedJobsQuery()->where($column, $id)->first();

        return $row === null ? null : ['id' => (string) $row->{$column}, 'job' => $this->jobName((string) $row->payload)];
    }

    public function retryFailedJob(string $id): bool
    {
        return $this->failedJobAction($id, 'queue:retry', ['id' => [$id]], 'operations.failed_job_retried');
    }

    public function forgetFailedJob(string $id): bool
    {
        return $this->failedJobAction($id, 'queue:forget', ['id' => $id], 'operations.failed_job_deleted');
    }

    /** @param  array<string, mixed>  $arguments */
    private function failedJobAction(string $id, string $command, array $arguments, string $action): bool
    {
        $job = $this->findFailedJob($id);
        if ($job === null) {
            return false;
        }

        $exitCode = Artisan::call($command, $arguments, new BufferedOutput);
        PlatformAudit::record($action, null, ['after' => ['job_id' => $job['id'], 'job' => $job['job'], 'exit_code' => $exitCode]]);

        return $exitCode === 0;
    }

    /**
     * Últimos erros (nível error ou mais grave) do log mais recente: só a 1ª linha de cada entrada, mascarada, mais novo primeiro.
     *
     * @return list<array{date: Carbon|null, level: string, message: string}>
     */
    public function recentErrors(?string $path = null): array
    {
        $path ??= $this->logFile();
        if ($path === null || ! is_file($path) || ! is_readable($path)) {
            return [];
        }

        $size = (int) filesize($path);
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            return [];
        }

        if ($size > self::LOG_TAIL_BYTES) {
            fseek($handle, -self::LOG_TAIL_BYTES, SEEK_END);
        }
        $content = (string) stream_get_contents($handle);
        fclose($handle);

        $levels = implode('|', self::ERROR_LEVELS);
        preg_match_all('/^\[(\d{4}-\d{2}-\d{2}[T ][0-9:.]+(?:[+-]\d{2}:?\d{2}|Z)?)\]\s+[\w.-]+\.('.$levels.'):\s?(.*)$/m', $content, $matches, PREG_SET_ORDER);

        $entries = [];
        foreach (array_slice($matches, -self::LOG_LIMIT) as [, $date, $level, $message]) {
            try {
                $when = Carbon::parse($date);
            } catch (Throwable) {
                $when = null;
            }

            $entries[] = ['date' => $when, 'level' => $level, 'message' => Str::limit(self::mask(trim($message)), self::LOG_MESSAGE_MAX)];
        }

        return array_reverse($entries);
    }

    /** laravel.log (canal single) ou o laravel-AAAA-MM-DD.log mais recente (canal daily). */
    private function logFile(): ?string
    {
        $files = glob(storage_path('logs/laravel*.log')) ?: [];
        usort($files, fn (string $a, string $b): int => filemtime($b) <=> filemtime($a));

        return $files[0] ?? null;
    }

    /**
     * Mascara segredos e dados pessoais de um texto de log: pares chave=valor sensíveis, Bearer, tokens do Mercado Pago,
     * e-mails, sequências longas opacas, CPF/telefones e o caminho da aplicação no servidor.
     */
    public static function mask(string $text): string
    {
        $text = str_replace([base_path().DIRECTORY_SEPARATOR, str_replace('\\', '/', base_path()).'/', str_replace('\\', '\\\\', base_path()).'\\\\'], '', $text);

        $text = (string) preg_replace(
            '/((?:access_token|refresh_token|client_secret|webhook_secret|secret|password|passwd|token|api_key|apikey|authorization|x-signature)(?:\\\\?["\'])?\s*(?:=>|[:=])\s*(?:\\\\?["\'])?)(?!\*\*\*)[^"\'\\\\\s,&}\]]+/i',
            '$1***',
            $text,
        );
        $text = (string) preg_replace('/\bBearer\s+[A-Za-z0-9._~+\/=-]+/i', 'Bearer ***', $text);
        $text = (string) preg_replace('/\b(APP_USR|TEST)-[A-Za-z0-9-]{6,}/', '$1-***', $text);
        $text = (string) preg_replace_callback(
            '/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i',
            fn (array $match): string => PersonalData::maskEmail($match[0]),
            $text,
        );
        $text = (string) preg_replace('/(?<![A-Za-z0-9_\/\\\\.-])[A-Za-z0-9_-]{32,}(?![A-Za-z0-9_-])/', '***', $text);
        $text = (string) preg_replace('/(?<!\d)\d{3}\.\d{3}\.\d{3}-\d{2}(?!\d)/', '***.***.***-**', $text);

        return (string) preg_replace_callback('/(?<![\d.])\d{10,14}(?![\d.])/', fn (array $match): string => '****'.substr($match[0], -4), $text);
    }

    private function hasFailedJobsTable(): bool
    {
        try {
            return Schema::connection($this->failedJobsConnection())->hasTable($this->failedJobsTable());
        } catch (Throwable) {
            return false;
        }
    }

    private function failedJobsQuery(): Builder
    {
        return DB::connection($this->failedJobsConnection())->table($this->failedJobsTable());
    }

    private function failedJobsConnection(): ?string
    {
        return config('queue.failed.database');
    }

    private function failedJobsTable(): string
    {
        return (string) config('queue.failed.table', 'failed_jobs');
    }
}
