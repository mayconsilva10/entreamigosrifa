<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cliente do comprador cadastrado na conta do dono num gateway (ex.: Asaas exige cliente com CPF para cobrar).
 * Guarda só o id do cliente no gateway, nunca o CPF.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gateway_customers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('gateway_account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->string('external_account_id', 60);
            $table->string('external_customer_id', 60);
            $table->timestamps();

            $table->unique(['gateway_account_id', 'customer_id', 'external_account_id'], 'gateway_customers_account_buyer_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gateway_customers');
    }
};
