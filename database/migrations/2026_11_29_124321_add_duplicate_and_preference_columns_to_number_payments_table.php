<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * duplicate_mp_payment_ids: ids de outros pagamentos aprovados no mesmo link do Checkout Pro (o dono devolve no Mercado Pago).
     * preference_expired_at: quando a preferência do Checkout Pro aprovado foi expirada (null = ainda falta expirar).
     */
    public function up(): void
    {
        Schema::table('number_payments', function (Blueprint $table) {
            $table->json('duplicate_mp_payment_ids')->nullable()->after('issue_numbers');
            $table->timestamp('preference_expired_at')->nullable()->after('mp_preference_id');
        });
    }

    public function down(): void
    {
        Schema::table('number_payments', function (Blueprint $table) {
            $table->dropColumn(['duplicate_mp_payment_ids', 'preference_expired_at']);
        });
    }
};
