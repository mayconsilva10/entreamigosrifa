<?php

namespace App\Models;

use Database\Factories\RaffleNumberEventFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Números de uma reserva que voltaram a ficar livres, para o histórico da rifa.
 *
 * @property int $id
 * @property int $raffle_id
 * @property int|null $customer_id
 * @property string $type
 * @property list<int> $numbers
 * @property Carbon|null $created_at
 */
class RaffleNumberEvent extends Model
{
    /** @use HasFactory<RaffleNumberEventFactory> */
    use HasFactory;

    /** Dono cancelou a reserva na gestão da rifa. */
    public const CANCELLED = 'cancelled';

    /** Reserva passou do prazo sem pagamento (comando agendado). */
    public const EXPIRED = 'expired';

    /** Pagamento automático (Pix/Checkout Pro) terminou sem pagar. */
    public const PAYMENT_FAILED = 'payment_failed';

    public const UPDATED_AT = null;

    protected $fillable = ['raffle_id', 'customer_id', 'type', 'numbers'];

    protected function casts(): array
    {
        return [
            'customer_id' => 'integer',
            'numbers' => 'array',
        ];
    }

    /**
     * Registra os números liberados (nada é gravado se a lista estiver vazia).
     *
     * @param  list<int>  $numbers
     */
    public static function record(Raffle $raffle, ?int $customerId, string $type, array $numbers): void
    {
        $numbers = array_values(array_unique(array_map('intval', $numbers)));
        if ($numbers === []) {
            return;
        }
        sort($numbers);

        static::query()->create([
            'raffle_id' => $raffle->id,
            'customer_id' => $customerId,
            'type' => $type,
            'numbers' => $numbers,
        ]);
    }

    public function raffle(): BelongsTo
    {
        return $this->belongsTo(Raffle::class, 'raffle_id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'customer_id');
    }
}
