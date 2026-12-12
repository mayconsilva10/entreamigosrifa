<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Configurações que antes só mudavam pelo .env (nulos = valores de config/rifa.php), editadas na gestão.
     * support_url = link de suporte (menu do painel e site); pix_reservation_minutes = validade do Pix automático (mín. 30).
     * notice_* = aviso global opcional exibido no /admin e no site (texto, tipo info|warning|danger, liga/desliga).
     */
    public function up(): void
    {
        Schema::table('platform_settings', function (Blueprint $table) {
            $table->string('support_url', 500)->nullable()->after('release_fee_cap_percent');
            $table->unsignedSmallInteger('pix_reservation_minutes')->nullable()->after('support_url');
            $table->boolean('notice_enabled')->default(false)->after('pix_reservation_minutes');
            $table->string('notice_type', 20)->nullable()->after('notice_enabled');
            $table->text('notice_text')->nullable()->after('notice_type');
        });
    }

    public function down(): void
    {
        Schema::table('platform_settings', function (Blueprint $table) {
            $table->dropColumn(['support_url', 'pix_reservation_minutes', 'notice_enabled', 'notice_type', 'notice_text']);
        });
    }
};
