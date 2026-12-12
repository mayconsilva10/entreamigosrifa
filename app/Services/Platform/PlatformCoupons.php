<?php

namespace App\Services\Platform;

use App\Models\Coupon;
use App\Models\PlatformAdmin;
use App\Services\PlatformAudit;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;

/**
 * Cupons de desconto na tarifa de liberação (gestão, Gate platform.coupons.manage).
 * Cupom nunca é apagado (as rifas guardam o uso): só desativado/reativado. Toda mudança é auditada (coupon.*).
 */
class PlatformCoupons
{
    /** Formato do código (depois de Coupon::normalizeCode): letras, números, "-" e "_". */
    public const CODE_PATTERN = '/^[A-Z0-9_-]{3,40}$/';

    /** Teto do desconto em valor fixo. */
    public const FIXED_MAX = 100000;

    public const MAX_USES_MAX = 1000000;

    public const NOTE_MAX = 200;

    /** @return Collection<int, Coupon> */
    public function all(): Collection
    {
        return Coupon::query()
            ->with('creator:id,name')
            ->withCount('raffles')
            ->orderByRaw('disabled_at is not null')
            ->latest('id')
            ->get();
    }

    /**
     * Regras de criação (o código já normalizado).
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public static function rules(array $input): array
    {
        $percent = ($input['discount_type'] ?? null) === Coupon::TYPE_PERCENT;

        return [
            'code' => ['required', 'string', 'regex:'.self::CODE_PATTERN, Rule::unique('coupons', 'code')],
            'discount_type' => ['required', Rule::in(Coupon::TYPES)],
            'discount_value' => ['required', 'numeric', 'gt:0', 'max:'.($percent ? 100 : self::FIXED_MAX)],
            'max_uses' => ['nullable', 'integer', 'min:1', 'max:'.self::MAX_USES_MAX],
            'expires_at' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:'.now(config('app.timezone'))->toDateString()],
            'note' => ['nullable', 'string', 'max:'.self::NOTE_MAX],
        ];
    }

    /**
     * Código em maiúsculas, vírgula decimal aceita e campos opcionais vazios viram null.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public static function normalize(array $input): array
    {
        $value = trim((string) ($input['discount_value'] ?? ''));

        return [
            'code' => Coupon::normalizeCode((string) ($input['code'] ?? '')),
            'discount_type' => (string) ($input['discount_type'] ?? ''),
            'discount_value' => str_replace(',', '.', $value),
            'max_uses' => trim((string) ($input['max_uses'] ?? '')) === '' ? null : trim((string) $input['max_uses']),
            'expires_at' => trim((string) ($input['expires_at'] ?? '')) === '' ? null : trim((string) $input['expires_at']),
            'note' => trim((string) ($input['note'] ?? '')) === '' ? null : trim((string) $input['note']),
        ];
    }

    /**
     * Cria o cupom (validade até o fim do dia escolhido, no fuso da aplicação).
     *
     * @param  array{code: string, discount_type: string, discount_value: float|string, max_uses: int|string|null, expires_at: ?string, note: ?string}  $data
     */
    public function create(array $data, PlatformAdmin $admin): Coupon
    {
        $coupon = Coupon::query()->create([
            'code' => $data['code'],
            'discount_type' => $data['discount_type'],
            'discount_value' => round((float) $data['discount_value'], 2),
            'max_uses' => $data['max_uses'] === null ? null : (int) $data['max_uses'],
            'expires_at' => $data['expires_at'] === null ? null : Carbon::createFromFormat('Y-m-d', $data['expires_at'], config('app.timezone'))->endOfDay(),
            'note' => $data['note'],
            'platform_admin_id' => $admin->getKey(),
        ]);

        PlatformAudit::record('coupon.created', $coupon, ['after' => [
            'code' => $coupon->code,
            'discount_type' => $coupon->discount_type,
            'discount_value' => $coupon->discount_value,
            'max_uses' => $coupon->max_uses,
            'expires_at' => $coupon->expires_at?->toIso8601String(),
        ]]);

        return $coupon;
    }

    /** @return 'ok'|'unchanged' */
    public function disable(Coupon $coupon): string
    {
        if ($coupon->isDisabled()) {
            return 'unchanged';
        }

        $coupon->forceFill(['disabled_at' => now()])->save();
        PlatformAudit::record('coupon.disabled', $coupon, ['before' => ['disabled' => false], 'after' => ['disabled' => true]]);

        return 'ok';
    }

    /** @return 'ok'|'unchanged' */
    public function enable(Coupon $coupon): string
    {
        if (! $coupon->isDisabled()) {
            return 'unchanged';
        }

        $coupon->forceFill(['disabled_at' => null])->save();
        PlatformAudit::record('coupon.enabled', $coupon, ['before' => ['disabled' => true], 'after' => ['disabled' => false]]);

        return 'ok';
    }
}
