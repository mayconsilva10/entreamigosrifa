<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Momento em que o número virou pago (gateway ou confirmação manual do dono).
     * Fonte única para "compras na última hora" e desempate do ranking; números pagos antes desta coluna ficam null.
     */
    public function up(): void
    {
        Schema::table('raffle_numbers', function (Blueprint $table) {
            $table->dateTime('paid_at')->nullable()->after('reserved_at');
            $table->index(['raffle_id', 'paid_at']);
        });
    }

    public function down(): void
    {
        Schema::table('raffle_numbers', function (Blueprint $table) {
            $table->dropIndex(['raffle_id', 'paid_at']);
            $table->dropColumn('paid_at');
        });
    }
};
