<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const CHUNK = 1000;

    /**
     * Números com dono (armazenamento esparso): só existe linha para número reservado (R) ou pago (I).
     * Número sem linha = disponível. Substitui a coluna JSON raffles.numbers (um item por número).
     * unique(raffle_id, number) impede que dois compradores fiquem com o mesmo número.
     */
    public function up(): void
    {
        Schema::create('raffle_numbers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('raffle_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('number');
            $table->char('situation', 1);
            $table->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
            $table->dateTime('reserved_at')->nullable();

            $table->unique(['raffle_id', 'number']);
            $table->index(['raffle_id', 'customer_id']);
            $table->index(['raffle_id', 'situation']);
        });

        $customerIds = DB::table('customers')->pluck('id')->flip();

        DB::table('raffles')->select(['id', 'numbers'])->orderBy('id')->chunkById(50, function ($raffles) use ($customerIds) {
            foreach ($raffles as $raffle) {
                $this->copyLegacyNumbers((int) $raffle->id, (string) $raffle->numbers, $customerIds);
            }
        });

        Schema::table('raffles', function (Blueprint $table) {
            $table->dropColumn('numbers');
        });
    }

    public function down(): void
    {
        Schema::table('raffles', function (Blueprint $table) {
            $table->json('numbers')->nullable()->after('total_numbers');
        });

        DB::table('raffles')->select(['id', 'total_numbers'])->orderBy('id')->chunkById(50, function ($raffles) {
            foreach ($raffles as $raffle) {
                $taken = DB::table('raffle_numbers')->where('raffle_id', $raffle->id)->get()->keyBy('number');
                $list = [];
                for ($number = 1; $number <= (int) $raffle->total_numbers; $number++) {
                    $row = $taken->get($number);
                    $list[] = [
                        'pay' => $row?->situation === 'I' ? 'S' : 'N',
                        'number' => $number,
                        'situation' => $row->situation ?? 'D',
                        'customer_id' => $row?->customer_id,
                        'date' => $row?->reserved_at ? Carbon::parse($row->reserved_at)->format('Y-m-d H:i') : null,
                    ];
                }
                DB::table('raffles')->where('id', $raffle->id)->update(['numbers' => json_encode($list)]);
            }
        });

        Schema::dropIfExists('raffle_numbers');
    }

    /** Copia do JSON legado só os números reservados/pagos que ainda têm comprador. */
    private function copyLegacyNumbers(int $raffleId, string $json, Collection $customerIds): void
    {
        $rows = [];

        foreach ((array) (json_decode($json) ?: []) as $item) {
            $situation = $item->situation ?? 'D';
            $customerId = (int) ($item->customer_id ?? 0);
            if (! in_array($situation, ['R', 'I'], true) || ! $customerIds->has($customerId)) {
                continue;
            }

            $rows[(int) $item->number] = [
                'raffle_id' => $raffleId,
                'number' => (int) $item->number,
                'situation' => $situation,
                'customer_id' => $customerId,
                'reserved_at' => $this->legacyDate($item->date ?? null),
            ];
        }

        foreach (array_chunk(array_values($rows), self::CHUNK) as $chunk) {
            DB::table('raffle_numbers')->insert($chunk);
        }
    }

    private function legacyDate(mixed $date): ?string
    {
        if (! is_string($date) || $date === '') {
            return null;
        }

        try {
            return Carbon::parse($date)->format('Y-m-d H:i:s');
        } catch (Throwable) {
            return null;
        }
    }
};
