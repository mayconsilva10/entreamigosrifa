<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Avisos "Fulano comprou o nº X" na página da rifa (compras pagas reais, só o primeiro nome).
 * Desligado por padrão: expõe o primeiro nome de quem comprou, então o dono precisa ligar.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('raffles', function (Blueprint $table) {
            $table->boolean('show_purchase_alerts')->default(false)->after('show_ranking');
        });
    }

    public function down(): void
    {
        Schema::table('raffles', function (Blueprint $table) {
            $table->dropColumn('show_purchase_alerts');
        });
    }
};
