<?php

namespace App\Services\Platform;

use App\Models\PlatformSetting;
use App\Services\PlatformAudit;
use Illuminate\Support\Facades\DB;

/**
 * Configurações da plataforma (linha id = 1 de platform_settings), por seção: tarifa, geral e aviso global.
 * Valida, grava só o que mudou e audita "settings.updated" com antes/depois (valores em vigor, já com o fallback de config/rifa.php).
 */
class PlatformSettingsActions
{
    /** Seção => campos editados nela. */
    public const SECTIONS = [
        'fees' => ['price_per_number', 'release_fee_minimum', 'release_fee_cap_percent'],
        'general' => ['support_url', 'pix_reservation_minutes'],
        'notice' => ['notice_enabled', 'notice_type', 'notice_text'],
    ];

    public const PRICE_MAX = 1000;

    public const MINIMUM_MAX = 100000;

    public const PIX_MAX_MINUTES = 1440;

    public const NOTICE_MAX = 500;

    /**
     * Regras de validação de cada seção.
     *
     * @return array<string, list<string>>
     */
    public static function rules(string $section): array
    {
        return match ($section) {
            'fees' => [
                'price_per_number' => ['required', 'numeric', 'min:0', 'max:'.self::PRICE_MAX],
                'release_fee_minimum' => ['required', 'numeric', 'min:0', 'max:'.self::MINIMUM_MAX],
                'release_fee_cap_percent' => ['required', 'numeric', 'min:0', 'max:100'],
            ],
            'general' => [
                'support_url' => ['nullable', 'url:http,https', 'max:500'],
                'pix_reservation_minutes' => ['required', 'integer', 'min:'.PlatformSetting::PIX_MIN_MINUTES, 'max:'.self::PIX_MAX_MINUTES],
            ],
            'notice' => [
                'notice_enabled' => ['boolean'],
                'notice_type' => ['required', 'in:'.implode(',', PlatformSetting::NOTICE_TYPES)],
                'notice_text' => ['nullable', 'required_if:notice_enabled,1', 'string', 'max:'.self::NOTICE_MAX],
            ],
        };
    }

    /**
     * Entrada do formulário normalizada para validar (vírgula decimal aceita, textos aparados).
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public static function normalize(string $section, array $input): array
    {
        $decimal = fn ($value) => is_string($value) ? str_replace(',', '.', trim($value)) : $value;

        return match ($section) {
            'fees' => [
                'price_per_number' => $decimal($input['price_per_number'] ?? null),
                'release_fee_minimum' => $decimal($input['release_fee_minimum'] ?? null),
                'release_fee_cap_percent' => $decimal($input['release_fee_cap_percent'] ?? null),
            ],
            'general' => [
                'support_url' => trim((string) ($input['support_url'] ?? '')) ?: null,
                'pix_reservation_minutes' => trim((string) ($input['pix_reservation_minutes'] ?? '')),
            ],
            'notice' => [
                'notice_enabled' => filter_var($input['notice_enabled'] ?? false, FILTER_VALIDATE_BOOLEAN) ? 1 : 0,
                'notice_type' => (string) ($input['notice_type'] ?? 'info'),
                'notice_text' => trim(str_replace(["\r\n", "\r"], "\n", (string) ($input['notice_text'] ?? ''))) ?: null,
            ],
        };
    }

    /**
     * Valores em vigor de cada campo (com fallback de config/rifa.php), para o formulário e o "antes" da auditoria.
     *
     * @return array<string, mixed>
     */
    public function current(): array
    {
        $row = PlatformSetting::query()->find(1);
        $notice = PlatformSetting::globalNotice();

        return [
            'price_per_number' => PlatformSetting::pricePerNumber(),
            'release_fee_minimum' => PlatformSetting::releaseFeeMinimum(),
            'release_fee_cap_percent' => PlatformSetting::releaseFeeCapPercent(),
            'support_url' => PlatformSetting::supportUrl(),
            'pix_reservation_minutes' => PlatformSetting::pixReservationMinutes(),
            'notice_enabled' => $notice !== null,
            'notice_type' => in_array($row?->notice_type, PlatformSetting::NOTICE_TYPES, true) ? $row->notice_type : 'info',
            'notice_text' => (string) $row?->notice_text,
        ];
    }

    /**
     * Grava a seção (dados já validados). Retorna false se nada mudou.
     *
     * @param  array<string, mixed>  $values
     */
    public function update(string $section, array $values): bool
    {
        $after = $this->cast($section, $values);
        $current = $this->current();

        $before = [];
        $changed = [];
        foreach ($after as $field => $value) {
            if ($this->differs($current[$field], $value)) {
                $before[$field] = $current[$field];
                $changed[$field] = $value;
            }
        }

        // Link de suporte vazio = volta ao padrão de config/rifa.php (não é mudança se o padrão já está em vigor).
        if ($section === 'general' && $after['support_url'] === null && $current['support_url'] === (string) config('rifa.support_url')) {
            unset($before['support_url'], $changed['support_url']);
        }

        if ($changed === []) {
            return false;
        }

        DB::transaction(function () use ($section, $after, $before, $changed): void {
            $setting = PlatformSetting::query()->lockForUpdate()->find(1)
                ?? (new PlatformSetting)->forceFill(['id' => 1, 'price_per_number' => PlatformSetting::pricePerNumber()]);

            $setting->forceFill($after)->save();

            PlatformAudit::record('settings.updated', $setting, ['before' => $before, 'after' => ['section' => $section, ...$changed]]);
        });

        return true;
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private function cast(string $section, array $values): array
    {
        return match ($section) {
            'fees' => [
                'price_per_number' => round((float) $values['price_per_number'], 4),
                'release_fee_minimum' => round((float) $values['release_fee_minimum'], 2),
                'release_fee_cap_percent' => round((float) $values['release_fee_cap_percent'], 2),
            ],
            'general' => [
                'support_url' => $values['support_url'] ?? null,
                'pix_reservation_minutes' => (int) $values['pix_reservation_minutes'],
            ],
            'notice' => [
                'notice_enabled' => (bool) $values['notice_enabled'],
                'notice_type' => (string) $values['notice_type'],
                'notice_text' => $values['notice_text'] ?? null,
            ],
        };
    }

    private function differs(mixed $current, mixed $value): bool
    {
        if (is_float($value) || is_int($value)) {
            return abs((float) $current - (float) $value) > 0.00001;
        }

        if (is_bool($value)) {
            return (bool) $current !== $value;
        }

        return (string) $current !== (string) $value;
    }
}
