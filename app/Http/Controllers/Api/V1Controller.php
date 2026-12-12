<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\ReserveNumbersRequest;
use App\Http\Requests\ReserveRandomRequest;
use App\Models\Customer;
use App\Models\Raffle;
use App\Models\RaffleNumber;
use App\Services\MercadoPago;
use App\Services\RaffleNumbers;
use App\Support\RaffleHelpers;
use Firebase\JWT\JWT;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

/**
 * Endpoints /api/v1 usados pelo JavaScript das páginas (rodam com sessão, grupo "web").
 */
class V1Controller extends Controller
{
    public function details(): array
    {
        return ['name' => 'API - Entre Amigos Rifa', 'version' => 'v1.0.0'];
    }

    /** Gera um JWT (HS256) com e-mail/senha. */
    public function token(Request $request): JsonResponse
    {
        $customer = Customer::query()->where('email', (string) $request->input('email'))->first();

        if (! $request->filled(['email', 'password']) || ! $customer?->password || ! Hash::check((string) $request->input('password'), $customer->password)) {
            return response()->json(['error' => 'O usuário ou senha são inválidos'], 400);
        }

        return response()->json(['publicKey' => JWT::encode(['email' => $customer->email], (string) config('services.jwt.key'), 'HS256')], 201);
    }

    /** Nome do cliente pelo telefone (autopreenchimento no cadastro rápido do painel). */
    public function customerByPhone(Request $request): array
    {
        $customer = Customer::query()->where('phone', Customer::onlyDigitsPhone($request->query('phone')))->first();

        return ['name' => $customer->name ?? ''];
    }

    /**
     * Colaborador clica num número: reserva (D -> R) ou desfaz a própria reserva (R -> D).
     * Resposta no formato esperado pelo JavaScript de website/shared/shared.php.
     */
    public function toggleNumber(Request $request, string $shareCode, int $idCustomer, RaffleNumbers $raffleNumbers): array
    {
        $visitor = auth('website')->user();

        if (! $visitor || $visitor->id !== $idCustomer) {
            return ['status' => 2, 'error' => __('raffle.register_to_pick')];
        }

        $selectedNumber = (int) $request->input('id', 1);
        $raffle = Raffle::query()->with('customer')->where('share_code', $shareCode)->where('status', Raffle::STATUS_ACTIVE)->notSuspended()->first();

        if (! $raffle) {
            return ['status' => 2, 'error' => __('raffle.not_found')];
        }
        if ($selectedNumber < 1 || $selectedNumber > (int) $raffle->total_numbers) {
            return ['status' => 2, 'error' => __('raffle.invalid_number')];
        }

        $current = $raffle->takenNumbers()->where('number', $selectedNumber)->first();
        $response = (array) ($current?->toLegacy() ?? RaffleNumber::availableLegacy($selectedNumber));

        if ($current?->isPaid()) {
            return $response + ['status' => 2, 'msg' => __('raffle.number_already_paid', ['number' => $selectedNumber])];
        }

        if ($current?->customer_id === $visitor->id && in_array($selectedNumber, $raffleNumbers->lockedNumbers($raffle, $visitor->id), true)) {
            return $response + ['status' => 2, 'msg' => __('raffle.number_locked_payment', ['number' => $selectedNumber])];
        }

        if (! $current) {
            $rejection = $this->rejectEmailMissing($raffle, $visitor)
                ?? ($raffle->isRandomMode() ? $this->rejection('numbers', __('raffle.random_mode_only')) : null)
                ?? $this->rejectAboveMax($raffle, $visitor, 1, [$selectedNumber]);
            if ($rejection) {
                $error = $rejection->getData(true);

                return $response + ['status' => 2, 'msg' => $error['message'], 'needs_email' => (bool) ($error['needs_email'] ?? false)];
            }
        }

        if (! $current && $raffleNumbers->reserve($raffle, $visitor->id, [$selectedNumber])['reserved'] !== []) {
            $response['status'] = 1;
            $response['msg'] = __('raffle.number_reserved', ['number' => $selectedNumber]);
        } elseif ($current?->customer_id === $visitor->id && $raffleNumbers->release($raffle, $visitor->id, $selectedNumber)) {
            $response['status'] = 1;
            $response['msg'] = __('raffle.number_removed', ['number' => $selectedNumber]);
        } else {
            return $response + ['status' => 2, 'msg' => __('raffle.number_taken')];
        }

        $mine = $raffle->takenNumbers()->where('customer_id', $visitor->id)->orderBy('number')->get();
        $reservedByMe = $mine->where('situation', Raffle::RESERVED)->pluck('number')->all();
        $total = round($raffle->number_price * count($reservedByMe), 2);

        return $response + [
            'total_pay' => $total,
            'total_pay_label' => $raffle->formatMoney($total),
            'selecteds_numbers' => $mine->map(fn (RaffleNumber $number) => $number->toLegacy())->all(),
            'pageHtmlPix' => RaffleHelpers::ownerPix($raffle->customer, $total, implode(',', $reservedByMe)),
        ];
    }

    /**
     * Reserva em lote do carrinho (D -> R).
     * Números já reservados pelo próprio visitante contam como reservados (idempotente);
     * os demais indisponíveis voltam em "conflicts". O total é sempre calculado no servidor.
     */
    public function reserveNumbers(ReserveNumbersRequest $request, string $shareCode, RaffleNumbers $raffleNumbers): JsonResponse
    {
        $visitor = auth('website')->user();
        $raffle = $this->reservableRaffle($shareCode);

        if (! $raffle) {
            return response()->json(['message' => __('raffle.not_found')], 404);
        }

        $requested = $request->numbers();
        $rejection = $this->rejectEmailMissing($raffle, $visitor)
            ?? ($raffle->isRandomMode() ? $this->rejection('numbers', __('raffle.random_mode_only')) : null)
            ?? $this->rejectBelowMin($raffle, count($requested))
            ?? $this->rejectAboveMax($raffle, $visitor, count($requested), $requested);
        if ($rejection) {
            return $rejection;
        }

        $result = $raffleNumbers->reserve($raffle, $visitor->id, $requested);
        $reserved = array_values(array_filter($requested, fn (int $number) => in_array($number, $result['reserved'], true)));
        $conflicts = array_values(array_filter($requested, fn (int $number) => ! in_array($number, $result['reserved'], true)));

        return $this->reservationResponse($raffle, $visitor, $reserved, $conflicts);
    }

    /**
     * Reserva uma quantidade de números sorteados no servidor (modo random ou aba Surpresinha).
     * Mesmas regras e mesmo formato de resposta de reserveNumbers(); "conflicts" vem sempre vazio.
     */
    public function reserveRandom(ReserveRandomRequest $request, string $shareCode, RaffleNumbers $raffleNumbers): JsonResponse
    {
        $visitor = auth('website')->user();
        $raffle = $this->reservableRaffle($shareCode);

        if (! $raffle) {
            return response()->json(['message' => __('raffle.not_found')], 404);
        }

        $quantity = $request->quantity();
        $rejection = $this->rejectEmailMissing($raffle, $visitor)
            ?? (! $raffle->allowsRandomPick() ? $this->rejection('quantity', __('raffle.random_not_allowed')) : null)
            ?? $this->rejectBelowMin($raffle, $quantity, 'quantity')
            ?? $this->rejectAboveMax($raffle, $visitor, $quantity, [], 'quantity');
        if ($rejection) {
            return $rejection;
        }

        return $this->reservationResponse($raffle, $visitor, $raffleNumbers->reserveRandom($raffle, $visitor->id, $quantity), []);
    }

    private function reservableRaffle(string $shareCode): ?Raffle
    {
        return Raffle::query()->with('customer')->where('share_code', $shareCode)->where('status', Raffle::STATUS_ACTIVE)->notSuspended()->first();
    }

    /** Rifa exige e-mail e o colaborador ainda não tem: o front pede o e-mail (cadastro rápido) e tenta de novo. */
    private function rejectEmailMissing(Raffle $raffle, Customer $visitor): ?JsonResponse
    {
        if (! $raffle->require_email || filled($visitor->email)) {
            return null;
        }

        return response()->json([
            'message' => __('raffle.needs_email'),
            'needs_email' => true,
            'errors' => ['email' => [__('raffle.needs_email')]],
        ], 422);
    }

    /** Mínimo de números por pedido. */
    private function rejectBelowMin(Raffle $raffle, int $quantity, string $field = 'numbers'): ?JsonResponse
    {
        $min = $raffle->minPerOrder();

        return $quantity < $min ? $this->rejection($field, trans_choice('raffle.min_per_order', $min, ['min' => $min])) : null;
    }

    /**
     * Máximo por colaborador: soma o que ele já tem reservado nesta rifa
     * (números do pedido que já são dele não contam duas vezes). Sem $requested, conta $quantity números novos.
     *
     * @param  list<int>  $requested
     */
    private function rejectAboveMax(Raffle $raffle, Customer $visitor, int $quantity, array $requested = [], string $field = 'numbers'): ?JsonResponse
    {
        $alreadyReserved = $raffle->numbersOfCustomer($visitor->id)['reserved'];
        $newNumbers = $requested === [] ? $quantity : count(array_diff($requested, $alreadyReserved));
        $max = $raffle->maxPerOrder();

        return count($alreadyReserved) + $newNumbers > $max ? $this->rejection($field, trans_choice('raffle.max_per_order', $max, ['max' => $max])) : null;
    }

    private function rejection(string $field, string $message): JsonResponse
    {
        return response()->json(['message' => $message, 'errors' => [$field => [$message]]], 422);
    }

    /**
     * Resposta comum das reservas em lote. O total é sempre calculado no servidor.
     *
     * @param  list<int>  $reserved
     * @param  list<int>  $conflicts
     */
    private function reservationResponse(Raffle $raffle, Customer $visitor, array $reserved, array $conflicts): JsonResponse
    {
        $reservedByMe = $raffle->numbersOfCustomer($visitor->id)['reserved'];
        $total = round($raffle->number_price * count($reservedByMe), 2);

        return response()->json([
            'reserved' => $reserved,
            'conflicts' => $conflicts,
            'my_reserved' => $reservedByMe,
            'total_pay' => $total,
            'total_pay_label' => $raffle->formatMoney($total),
            // Prazo real: o número reservado há mais tempo é o primeiro a ser liberado
            'expires_at' => $reservedByMe ? $raffle->reservationExpiresAtFor($visitor->id)?->toIso8601String() : null,
            // Pix do dono atualizado para o total reservado (só quando não há Mercado Pago)
            'pix_html' => $reservedByMe && ! MercadoPago::acceptsNumberPayments($raffle)
                ? RaffleHelpers::ownerPix($raffle->customer, $total, implode(',', $reservedByMe))
                : null,
        ]);
    }

    /** Endpoint legado: números do comprador e listas por situação no formato do JSON antigo. */
    public function numbersOfCustomer(string $shareCode, int $idCustomer): array
    {
        $raffle = Raffle::query()->where('share_code', $shareCode)->firstOrFail();
        $taken = $raffle->takenNumbers()->orderBy('number')->get()->keyBy('number');

        $available = [];
        for ($number = 1; $number <= (int) $raffle->total_numbers; $number++) {
            if (! $taken->has($number)) {
                $available[] = RaffleNumber::availableLegacy($number);
            }
        }

        $legacy = fn ($rows) => $rows->map(fn (RaffleNumber $number) => $number->toLegacy())->values()->all();
        $data = [
            'selecteds' => $legacy($taken->where('customer_id', $idCustomer)),
            'available' => $available,
            'unavailable' => $legacy($taken->where('situation', Raffle::UNAVAILABLE)),
            'reserved' => $legacy($taken->where('situation', Raffle::RESERVED)),
        ];

        return [
            'statistics' => ['total' => $raffle->total_numbers] + array_map('count', $data),
            'dataNumbers' => $data,
        ];
    }
}
