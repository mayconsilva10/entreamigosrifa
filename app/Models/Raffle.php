<?php

namespace App\Models;

use App\Http\Requests\ReserveNumbersRequest;
use App\Support\Money;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Rifa (tabela raffles).
 *
 * Os números com dono ficam em raffle_numbers (RaffleNumber), só reservados/pagos;
 * número sem linha está disponível. Assim o custo não cresce com total_numbers.
 * A coluna winners guarda os números sorteados: [{"number","name","email","phone","prize"}]
 */
class Raffle extends Model
{
    use HasFactory;

    public const STATUS_AWAITING_PAYMENT = 1;

    public const STATUS_ACTIVE = 2;

    public const STATUS_FINISHED = 3;

    /** Disponível */
    public const AVAILABLE = 'D';

    /** Reservado (aguardando pagamento do colaborador) */
    public const RESERVED = 'R';

    /** Indisponível (pago/confirmado) */
    public const UNAVAILABLE = 'I';

    /**
     * Referência (minutos) para marcar reserva como "atrasada" no painel quando a rifa não tem reservation_minutes.
     * O prazo real é reservation_minutes (raffles:release-expired-reservations libera as vencidas).
     */
    public const RESERVATION_MINUTES = 30;

    /** Modelo: o colaborador escolhe os números na grade. */
    public const MODE_PICK = 'pick';

    /** Modelo: o colaborador informa só a quantidade e o servidor sorteia números livres. */
    public const MODE_RANDOM = 'random';

    /** @var list<string> */
    public const MODES = [self::MODE_PICK, self::MODE_RANDOM];

    /**
     * Prazos aceitos para a expiração da reserva manual (minutos); null = sem expiração automática.
     * Mínimo de 30 por causa da validade mínima do Pix.
     *
     * @var list<int|null>
     */
    public const EXPIRATION_OPTIONS = [null, 30, 60, 180, 360, 720, 1440];

    /**
     * Defaults iguais aos da migration, para instâncias ainda não recarregadas do banco.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'selection_mode' => self::MODE_PICK,
        'allow_random' => true,
        'min_per_order' => 1,
        'require_email' => false,
        'show_progress' => true,
        'show_participants' => false,
        'show_ranking' => false,
        'show_purchase_alerts' => false,
        'show_raised' => false,
    ];

    protected $fillable = [
        'share_code', 'customer_id', 'total_numbers', 'winners',
        'draw_date', 'number_price', 'currency', 'title', 'description', 'draw_rules', 'photos', 'status',
        'selection_mode', 'allow_random', 'min_per_order', 'max_per_order', 'reservation_minutes',
        'require_email', 'show_progress', 'show_participants', 'show_ranking', 'show_purchase_alerts', 'show_raised',
    ];

    protected function casts(): array
    {
        return [
            'draw_date' => 'datetime',
            'number_price' => 'float',
            'status' => 'integer',
            'total_numbers' => 'integer',
            'suspended_at' => 'datetime',
            'allow_random' => 'boolean',
            'min_per_order' => 'integer',
            'max_per_order' => 'integer',
            'reservation_minutes' => 'integer',
            'require_email' => 'boolean',
            'show_progress' => 'boolean',
            'show_participants' => 'boolean',
            'show_ranking' => 'boolean',
            'show_purchase_alerts' => 'boolean',
            'show_raised' => 'boolean',
        ];
    }

    /** Modelo "só quantidade": os números são sorteados pelo servidor. */
    public function isRandomMode(): bool
    {
        return $this->selection_mode === self::MODE_RANDOM;
    }

    /** Aba Surpresinha disponível: sempre no modo random; no modo pick, quando allow_random está ligado. */
    public function allowsRandomPick(): bool
    {
        return $this->isRandomMode() || (bool) $this->allow_random;
    }

    /** Mínimo de números por reserva (nunca acima do máximo efetivo). */
    public function minPerOrder(): int
    {
        return min(max(1, (int) $this->min_per_order), $this->maxPerOrder());
    }

    /** Máximo efetivo por reserva: o menor entre max_per_order, total de números e o teto da API. */
    public function maxPerOrder(): int
    {
        $limits = [max(1, (int) $this->total_numbers), ReserveNumbersRequest::MAX_NUMBERS];
        if ($this->max_per_order !== null && (int) $this->max_per_order > 0) {
            $limits[] = (int) $this->max_per_order;
        }

        return min($limits);
    }

    /** Quando uma reserva manual feita agora expira; null = sem expiração automática. */
    public function reservationExpiresAt(?CarbonInterface $from = null): ?CarbonInterface
    {
        $minutes = (int) $this->reservation_minutes;

        return $minutes > 0 ? ($from ?? now())->copy()->addMinutes($minutes) : null;
    }

    /**
     * Prazo real da reserva manual do colaborador: o número reservado há mais tempo é o primeiro a voltar ao sorteio
     * (raffles:release-expired-reservations). null = sem expiração automática ou sem números reservados.
     */
    public function reservationExpiresAtFor(?int $customerId): ?CarbonInterface
    {
        if (! $customerId || (int) $this->reservation_minutes <= 0) {
            return null;
        }

        $oldest = $this->takenNumbers()
            ->where('customer_id', $customerId)
            ->where('situation', self::RESERVED)
            ->whereNotNull('reserved_at')
            ->min('reserved_at');

        return $oldest ? $this->reservationExpiresAt(Carbon::parse($oldest)) : null;
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'customer_id');
    }

    /** Cupom aplicado pelo dono na tarifa de liberação. */
    public function coupon(): BelongsTo
    {
        return $this->belongsTo(Coupon::class, 'coupon_id');
    }

    /** Cupom aplicado que ainda dá desconto (ativo e dentro da validade); null quando não há ou deixou de valer. */
    public function usableCoupon(): ?Coupon
    {
        $coupon = $this->coupon_id ? $this->coupon : null;

        return $coupon?->isUsable() ? $coupon : null;
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class, 'raffle_id');
    }

    public function numberPayments(): HasMany
    {
        return $this->hasMany(NumberPayment::class, 'raffle_id');
    }

    /** Suspensa pela gestão da plataforma: página pública indisponível, sem reserva nem pagamento. */
    public function isSuspended(): bool
    {
        return $this->suspended_at !== null;
    }

    /** Suspende a venda (nenhum dado é apagado); o dono vê o motivo no /admin. */
    public function suspend(string $reason): void
    {
        $this->forceFill(['suspended_at' => now(), 'suspended_reason' => mb_substr(trim($reason), 0, 500)])->save();
    }

    public function reactivate(): void
    {
        $this->forceFill(['suspended_at' => null, 'suspended_reason' => null])->save();
    }

    /** Em andamento e não suspensa: aceita reserva e pagamento de números. */
    public function isOpenForSale(): bool
    {
        return $this->status === self::STATUS_ACTIVE && ! $this->isSuspended();
    }

    public function scopeNotSuspended(Builder $query): Builder
    {
        return $query->whereNull($query->qualifyColumn('suspended_at'));
    }

    /** Números reservados/pagos (os disponíveis não têm linha). */
    public function takenNumbers(): HasMany
    {
        return $this->hasMany(RaffleNumber::class, 'raffle_id');
    }

    /** Números que saíram de uma reserva (cancelados, vencidos, pagamento não concluído). */
    public function numberEvents(): HasMany
    {
        return $this->hasMany(RaffleNumberEvent::class, 'raffle_id');
    }

    /** Carrega paid_numbers_count e reserved_numbers_count numa única consulta (listas do painel). */
    public function scopeWithNumberCounts(Builder $query): Builder
    {
        return $query->withCount([
            'takenNumbers as paid_numbers_count' => fn ($numbers) => $numbers->where('situation', self::UNAVAILABLE),
            'takenNumbers as reserved_numbers_count' => fn ($numbers) => $numbers->where('situation', self::RESERVED),
        ]);
    }

    /**
     * Quantidade de números pagos e reservados (usa os contadores de withNumberCounts quando carregados).
     *
     * @return array{paid: int, reserved: int}
     */
    public function numberCounts(): array
    {
        if (array_key_exists('paid_numbers_count', $this->attributes) && array_key_exists('reserved_numbers_count', $this->attributes)) {
            return ['paid' => (int) $this->paid_numbers_count, 'reserved' => (int) $this->reserved_numbers_count];
        }

        $counts = $this->takenNumbers()->selectRaw('situation, count(*) as aggregate')->groupBy('situation')->pluck('aggregate', 'situation');

        return ['paid' => (int) ($counts[self::UNAVAILABLE] ?? 0), 'reserved' => (int) ($counts[self::RESERVED] ?? 0)];
    }

    /** Quantos números ainda estão livres. */
    public function availableCount(): int
    {
        $counts = $this->numberCounts();

        return max(0, (int) $this->total_numbers - $counts['paid'] - $counts['reserved']);
    }

    /**
     * Números do comprador nesta rifa, em ordem crescente.
     *
     * @return array{reserved: list<int>, paid: list<int>}
     */
    public function numbersOfCustomer(?int $customerId): array
    {
        $mine = ['reserved' => [], 'paid' => []];
        if (! $customerId) {
            return $mine;
        }

        $rows = $this->takenNumbers()->where('customer_id', $customerId)->orderBy('number')->get(['number', 'situation']);
        foreach ($rows as $row) {
            $mine[$row->isPaid() ? 'paid' : 'reserved'][] = $row->number;
        }

        return $mine;
    }

    /**
     * Estado da grade: um caractere por número, na ordem (D disponível, R reservado, U pago).
     * Mesmo formato lido pelo JavaScript da página pública e do painel.
     */
    public function statusString(): string
    {
        $total = max(0, (int) $this->total_numbers);
        $status = str_repeat('D', $total);

        $taken = $this->takenNumbers()->where('number', '<=', $total)->toBase()->get(['number', 'situation']);
        foreach ($taken as $row) {
            $status[(int) $row->number - 1] = $row->situation === self::UNAVAILABLE ? 'U' : 'R';
        }

        return $status;
    }

    /** @return array<int, string> */
    public function photosList(): array
    {
        return array_values((array) (json_decode((string) $this->photos, true) ?: []));
    }

    /** @return array<int, object> */
    public function winnersList(): array
    {
        return array_values((array) (json_decode((string) $this->winners) ?: []));
    }

    /** Número com zeros à esquerda conforme o total da rifa. */
    public function label(int $number): string
    {
        return str_pad((string) $number, strlen((string) $this->total_numbers), '0', STR_PAD_LEFT);
    }

    /** Valor formatado no idioma atual; sem moeda = moeda padrão (config rifa.default_currency). */
    public static function money(float $value, ?string $currency = null): string
    {
        return Money::format($value, $currency);
    }

    /** Valor formatado na moeda desta rifa. */
    public function formatMoney(float $value): string
    {
        return Money::format($value, $this->currency ?: null);
    }
}
