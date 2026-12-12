<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Conta Mercado Pago (user_id do recebedor) em que o pagamento foi gerado. Se o dono trocar de conta ou
     * desconectar, os pendentes da conta antiga deixam de ter baixa automática e o painel pede conferência manual.
     * Os pagamentos já existentes ficam com a conta conectada hoje.
     */
    public function up(): void
    {
        Schema::table('number_payments', function (Blueprint $table) {
            $table->string('mp_collector_id', 30)->nullable()->after('mp_preference_id');
        });

        DB::table('number_payments')->update([
            'mp_collector_id' => DB::raw('(select customers.mp_user_id from raffles join customers on customers.id = raffles.customer_id where raffles.id = number_payments.raffle_id)'),
        ]);
    }

    public function down(): void
    {
        Schema::table('number_payments', function (Blueprint $table) {
            $table->dropColumn('mp_collector_id');
        });
    }
};
