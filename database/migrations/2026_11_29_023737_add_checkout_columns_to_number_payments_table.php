<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Preferência do Checkout Pro do pagamento, para reaproveitar o mesmo link (mesmos números e valor)
     * e expirá-la no Mercado Pago quando o pagamento for substituído.
     */
    public function up(): void
    {
        Schema::table('number_payments', function (Blueprint $table) {
            $table->string('mp_preference_id', 80)->nullable()->after('mp_payment_id');
            $table->string('checkout_url', 500)->nullable()->after('mp_preference_id');
        });
    }

    public function down(): void
    {
        Schema::table('number_payments', function (Blueprint $table) {
            $table->dropColumn(['mp_preference_id', 'checkout_url']);
        });
    }
};
