<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Pagamentos dos números feitos pelo colaborador direto na conta Mercado Pago do dono da rifa.
     * numbers = números cobertos por este pagamento (só eles são confirmados na aprovação).
     * mp_payment_id = id do pagamento no Mercado Pago (Pix direto ou Checkout Pro).
     */
    public function up(): void
    {
        Schema::create('number_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('raffle_id')->constrained()->cascadeOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
            $table->string('method', 20);
            $table->string('status', 20)->default('pending');
            $table->decimal('amount', 12, 2);
            $table->json('numbers');
            $table->string('mp_payment_id', 40)->nullable()->unique();
            $table->text('qr_code')->nullable();
            $table->longText('qr_code_base64')->nullable();
            $table->dateTime('expires_at')->nullable();
            $table->dateTime('paid_at')->nullable();
            $table->dateTime('checked_at')->nullable();
            $table->timestamps();

            $table->index(['raffle_id', 'customer_id', 'status']);
            $table->index(['status', 'expires_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('number_payments');
    }
};
