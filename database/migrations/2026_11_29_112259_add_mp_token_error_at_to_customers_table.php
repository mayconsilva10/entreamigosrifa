<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Quando o token Mercado Pago do dono foi recusado (renovação com invalid_grant ou 401 na API):
     * o painel pede para reconectar a conta.
     */
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->dateTime('mp_token_error_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->dropColumn('mp_token_error_at');
        });
    }
};
