<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Limites da tarifa de liberação (nulos = valores de config/rifa.php).
     * release_fee_minimum = valor mínimo cobrado por rifa.
     * release_fee_cap_percent = teto, em % do valor total da rifa (números × preço do bilhete).
     */
    public function up(): void
    {
        Schema::table('platform_settings', function (Blueprint $table) {
            $table->decimal('release_fee_minimum', 10, 2)->nullable()->after('price_per_number');
            $table->decimal('release_fee_cap_percent', 5, 2)->nullable()->after('release_fee_minimum');
        });
    }

    public function down(): void
    {
        Schema::table('platform_settings', function (Blueprint $table) {
            $table->dropColumn(['release_fee_minimum', 'release_fee_cap_percent']);
        });
    }
};
