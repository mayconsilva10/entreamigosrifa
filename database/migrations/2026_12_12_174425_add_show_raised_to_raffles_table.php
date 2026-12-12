<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Valor arrecadado ("R$ 360,00 arrecadado") junto da barra de progresso da página da rifa.
 * Desligado por padrão: mostra publicamente quanto o dono já recebeu, então ele precisa ligar.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('raffles', function (Blueprint $table) {
            $table->boolean('show_raised')->default(false)->after('show_purchase_alerts');
        });
    }

    public function down(): void
    {
        Schema::table('raffles', function (Blueprint $table) {
            $table->dropColumn('show_raised');
        });
    }
};
