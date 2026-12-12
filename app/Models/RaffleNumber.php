<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Número com dono de uma rifa (tabela raffle_numbers, armazenamento esparso).
 *
 * Só existe linha para número reservado (Raffle::RESERVED) ou pago (Raffle::UNAVAILABLE);
 * número sem linha está disponível.
 *
 * @property int $id
 * @property int $raffle_id
 * @property int $number
 * @property string $situation
 * @property int|null $customer_id
 * @property Carbon|null $reserved_at
 * @property Carbon|null $paid_at
 */
class RaffleNumber extends Model
{
    public $timestamps = false;

    protected $fillable = ['raffle_id', 'number', 'situation', 'customer_id', 'reserved_at', 'paid_at'];

    protected function casts(): array
    {
        return [
            'number' => 'integer',
            'customer_id' => 'integer',
            'reserved_at' => 'datetime',
            'paid_at' => 'datetime',
        ];
    }

    public function raffle(): BelongsTo
    {
        return $this->belongsTo(Raffle::class, 'raffle_id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'customer_id');
    }

    public function isPaid(): bool
    {
        return $this->situation === Raffle::UNAVAILABLE;
    }

    /** Data da reserva no formato legado "Y-m-d H:i" (agrupa reservas feitas no mesmo minuto). */
    public function legacyDate(): ?string
    {
        return $this->reserved_at?->format('Y-m-d H:i');
    }

    /**
     * Item no formato do JSON legado, usado pelas respostas antigas da API.
     *
     * @return object{pay: string, number: int, situation: string, customer_id: int|null, date: string|null}
     */
    public function toLegacy(): object
    {
        return (object) [
            'pay' => $this->isPaid() ? 'S' : 'N',
            'number' => $this->number,
            'situation' => $this->situation,
            'customer_id' => $this->customer_id,
            'date' => $this->legacyDate(),
        ];
    }

    /** @return object{pay: string, number: int, situation: string, customer_id: null, date: null} */
    public static function availableLegacy(int $number): object
    {
        return (object) ['pay' => 'N', 'number' => $number, 'situation' => Raffle::AVAILABLE, 'customer_id' => null, 'date' => null];
    }
}
