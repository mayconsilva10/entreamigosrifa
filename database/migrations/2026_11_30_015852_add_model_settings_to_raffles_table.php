<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Modelo da rifa (escolher números ou só quantidade) e configurações avançadas: limites por reserva,
 * expiração da reserva manual, dados obrigatórios e opções de exibição. Os defaults mantêm o comportamento atual.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('raffles', function (Blueprint $table) {
            $table->string('selection_mode', 10)->default('pick');
            $table->boolean('allow_random')->default(true);
            $table->unsignedInteger('min_per_order')->default(1);
            $table->unsignedInteger('max_per_order')->nullable();
            $table->unsignedInteger('reservation_minutes')->nullable();
            $table->boolean('require_email')->default(false);
            $table->boolean('show_progress')->default(true);
            $table->boolean('show_participants')->default(false);
            $table->boolean('show_ranking')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('raffles', function (Blueprint $table) {
            $table->dropColumn([
                'selection_mode', 'allow_random', 'min_per_order', 'max_per_order', 'reservation_minutes',
                'require_email', 'show_progress', 'show_participants', 'show_ranking',
            ]);
        });
    }
};
