<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Conta do dono em cada gateway de pagamento (uma por gateway). credentials = tokens criptografados (cast encrypted:array);
     * external_account_id = id da conta recebedora no gateway; is_active = gateway que cobra os novos pagamentos do dono.
     */
    public function up(): void
    {
        Schema::create('gateway_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->string('gateway', 30);
            $table->string('external_account_id', 60)->nullable();
            $table->text('credentials')->nullable();
            $table->string('public_key', 150)->nullable();
            $table->dateTime('token_expires_at')->nullable();
            $table->dateTime('token_error_at')->nullable();
            $table->boolean('is_active')->default(false);
            $table->timestamps();

            $table->unique(['customer_id', 'gateway']);
            $table->index(['gateway', 'external_account_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gateway_accounts');
    }
};
