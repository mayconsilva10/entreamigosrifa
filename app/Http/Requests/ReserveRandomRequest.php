<?php

namespace App\Http\Requests;

/**
 * Reserva de uma quantidade de números sorteados pelo servidor (modo random ou aba Surpresinha).
 * Mesma autorização de ReserveNumbersRequest (visitante identificado no guard website).
 */
class ReserveRandomRequest extends ReserveNumbersRequest
{
    /** @return array<string, array<int, string>> */
    public function rules(): array
    {
        return [
            'quantity' => ['required', 'integer', 'min:1', 'max:'.self::MAX_NUMBERS],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'quantity.required' => __('raffle.quantity_required'),
            'quantity.integer' => __('raffle.quantity_required'),
            'quantity.min' => __('raffle.quantity_required'),
            'quantity.max' => __('raffle.max_numbers', ['max' => self::MAX_NUMBERS]),
        ];
    }

    public function quantity(): int
    {
        return (int) $this->validated('quantity');
    }
}
