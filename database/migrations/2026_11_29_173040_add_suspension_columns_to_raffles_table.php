<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Suspensão da rifa pela gestão (nunca apaga dados): a página pública fica indisponível e não aceita reserva nem pagamento.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('raffles', function (Blueprint $table) {
            $table->timestamp('suspended_at')->nullable()->index();
            $table->string('suspended_reason', 500)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('raffles', function (Blueprint $table) {
            $table->dropIndex(['suspended_at']);
            $table->dropColumn(['suspended_at', 'suspended_reason']);
        });
    }
};
