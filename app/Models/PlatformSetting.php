<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

/**
 * Configuração da plataforma (linha id = 1). Colunas nulas usam os valores de config/rifa.php.
 * A linha fica em cache por 1 minuto (memorizada por requisição); salvar ou apagar pelo model invalida o cache.
 */
class PlatformSetting extends Model
{
    /** Moeda em que a tarifa de liberação é cobrada (Mercado Pago). */
    public const FEE_CURRENCY = 'BRL';

    /** Validade mínima do Pix automático (exigência do Mercado Pago). */
    public const PIX_MIN_MINUTES = 30;

    /** Tipos do aviso global (cores no /admin e no site). */
    public const NOTICE_TYPES = ['info', 'warning', 'danger'];

    private const CACHE_KEY = 'platform_settings.row';

    private const CACHE_SECONDS = 60;

    protected $fillable = [
        'price_per_number', 'release_fee_minimum', 'release_fee_cap_percent',
        'support_url', 'pix_reservation_minutes', 'notice_enabled', 'notice_type', 'notice_text',
    ];

    protected function casts(): array
    {
        return [
            'price_per_number' => 'float',
            'release_fee_minimum' => 'float',
            'release_fee_cap_percent' => 'float',
            'pix_reservation_minutes' => 'integer',
            'notice_enabled' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::saved(fn () => static::forgetCache());
        static::deleted(fn () => static::forgetCache());
    }

    public static function forgetCache(): void
    {
        Cache::memo()->forget(self::CACHE_KEY);
    }

    /** Valor cobrado por número gerado para liberar uma rifa. */
    public static function pricePerNumber(): float
    {
        return static::settingValue('price_per_number');
    }

    /** Valor mínimo da tarifa de liberação por rifa (0 = sem mínimo). */
    public static function releaseFeeMinimum(): float
    {
        return max(0, static::settingValue('release_fee_minimum'));
    }

    /** Teto da tarifa de liberação, em % do valor total da rifa (0 = sem teto). */
    public static function releaseFeeCapPercent(): float
    {
        return max(0, static::settingValue('release_fee_cap_percent'));
    }

    /**
     * Tarifa de liberação: números × tarifa por número, limitada ao teto (% do valor total da rifa)
     * e nunca abaixo do mínimo. O teto só vale quando o bilhete está na moeda da tarifa,
     * pois não há conversão de câmbio.
     */
    public static function releaseFee(int $numbers, float $numberPrice, ?string $currency = null): float
    {
        return static::releaseFeeFor(static::releaseFeeRule(), $numbers, $numberPrice, $currency);
    }

    /**
     * Mesma regra de releaseFee() com valores informados (simulador da gestão, antes de salvar).
     * Espelho em JS: resources/js/admin/release-fee.js.
     *
     * @param  array{fee: float, feeMinimum: float, feeCapPercent: float}  $rule
     */
    public static function releaseFeeFor(array $rule, int $numbers, float $numberPrice, ?string $currency = null): float
    {
        $numbers = max(0, $numbers);
        $fee = $numbers * max(0, (float) $rule['fee']);

        $capPercent = max(0, (float) $rule['feeCapPercent']);
        $currency = $currency ?: (string) config('rifa.default_currency', self::FEE_CURRENCY);
        if ($capPercent > 0 && $numberPrice > 0 && $currency === self::FEE_CURRENCY) {
            $fee = min($fee, $numbers * $numberPrice * $capPercent / 100);
        }

        return round(max($fee, max(0, (float) $rule['feeMinimum'])), 2);
    }

    /**
     * Regra da tarifa para o JavaScript (simulador da home e formulário da rifa), espelho de releaseFee().
     *
     * @return array{fee: float, feeMinimum: float, feeCapPercent: float, feeCurrency: string}
     */
    public static function releaseFeeRule(): array
    {
        return [
            'fee' => static::pricePerNumber(),
            'feeMinimum' => static::releaseFeeMinimum(),
            'feeCapPercent' => static::releaseFeeCapPercent(),
            'feeCurrency' => self::FEE_CURRENCY,
        ];
    }

    /** Link de suporte (menu do painel, login e site). */
    public static function supportUrl(): string
    {
        $url = static::row()['support_url'] ?? null;

        return (string) (is_string($url) && $url !== '' ? $url : config('rifa.support_url'));
    }

    /** Validade do Pix automático em minutos (mínimo 30). */
    public static function pixReservationMinutes(): int
    {
        return max(self::PIX_MIN_MINUTES, (int) (static::row()['pix_reservation_minutes'] ?? config('rifa.pix_reservation_minutes', self::PIX_MIN_MINUTES)));
    }

    /**
     * Aviso global ligado (exibido no /admin e no site), ou null.
     *
     * @return array{type: string, text: string}|null
     */
    public static function globalNotice(): ?array
    {
        $row = static::row();
        $text = trim((string) ($row['notice_text'] ?? ''));

        if (! (bool) ($row['notice_enabled'] ?? false) || $text === '') {
            return null;
        }

        $type = in_array($row['notice_type'] ?? null, self::NOTICE_TYPES, true) ? (string) $row['notice_type'] : 'info';

        return ['type' => $type, 'text' => $text];
    }

    private static function settingValue(string $key): float
    {
        return (float) (static::row()[$key] ?? config('rifa.'.$key));
    }

    /**
     * Colunas cruas da linha id = 1 ([] se não existir).
     *
     * @return array<string, mixed>
     */
    private static function row(): array
    {
        return Cache::memo()->remember(self::CACHE_KEY, self::CACHE_SECONDS, fn (): array => static::query()->find(1)?->getAttributes() ?? []);
    }
}
