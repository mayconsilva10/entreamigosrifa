<?php

namespace App\Models;

use App\Support\Money;
use Database\Factories\CouponFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * Cupom de desconto na tarifa de liberação (criado na gestão, aplicado pelo dono na tela de pagamento).
 * Cada rifa com coupon_id conta um uso. Desativar ou vencer tira o desconto das rifas que ainda não pagaram.
 */
class Coupon extends Model
{
    /** @use HasFactory<CouponFactory> */
    use HasFactory;

    /** Desconto em % da tarifa. */
    public const TYPE_PERCENT = 'percent';

    /** Desconto em valor fixo (moeda da tarifa). */
    public const TYPE_FIXED = 'fixed';

    /** @var list<string> */
    public const TYPES = [self::TYPE_PERCENT, self::TYPE_FIXED];

    protected $fillable = ['code', 'discount_type', 'discount_value', 'max_uses', 'expires_at', 'note', 'platform_admin_id'];

    protected function casts(): array
    {
        return [
            'discount_value' => 'float',
            'max_uses' => 'integer',
            'expires_at' => 'datetime',
            'disabled_at' => 'datetime',
        ];
    }

    /** Código como é gravado e comparado: sem espaços e em maiúsculas. */
    public static function normalizeCode(?string $code): string
    {
        return Str::upper((string) preg_replace('/\s+/', '', (string) $code));
    }

    public function raffles(): HasMany
    {
        return $this->hasMany(Raffle::class, 'coupon_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(PlatformAdmin::class, 'platform_admin_id');
    }

    public function isDisabled(): bool
    {
        return $this->disabled_at !== null;
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    /** Ativo e dentro da validade: o desconto vale. */
    public function isUsable(): bool
    {
        return ! $this->isDisabled() && ! $this->isExpired();
    }

    /** Rifas que já usaram o cupom (usa raffles_count quando carregado com withCount). */
    public function usesCount(): int
    {
        return (int) ($this->raffles_count ?? $this->raffles()->count());
    }

    /** Atingiu o limite de usos (não aceita novas rifas; as que já aplicaram continuam com o desconto). */
    public function isExhausted(): bool
    {
        return $this->max_uses !== null && $this->usesCount() >= $this->max_uses;
    }

    /** Desconto sobre a tarifa informada, nunca acima dela. */
    public function discountFor(float $fee): float
    {
        $fee = max(0, $fee);
        $discount = $this->discount_type === self::TYPE_PERCENT
            ? $fee * min(100, max(0, $this->discount_value)) / 100
            : max(0, $this->discount_value);

        return round(min($fee, $discount), 2);
    }

    /** "10%" ou "R$ 5,00". */
    public function discountLabel(): string
    {
        return $this->discount_type === self::TYPE_PERCENT
            ? Money::percent($this->discount_value)
            : Money::format($this->discount_value, PlatformSetting::FEE_CURRENCY);
    }
}
