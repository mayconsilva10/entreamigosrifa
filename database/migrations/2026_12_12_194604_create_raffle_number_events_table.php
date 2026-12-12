<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Números de uma reserva que voltaram a ficar livres (cancelados pelo dono, reserva vencida ou pagamento não concluído).
 * raffle_numbers só guarda números ocupados; sem este registro o histórico da rifa perde as reservas canceladas.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('raffle_number_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('raffle_id')->constrained()->cascadeOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
            $table->string('type', 20);
            $table->json('numbers');
            $table->timestamp('created_at')->nullable();

            $table->index(['raffle_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('raffle_number_events');
    }
};
