<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Situação no Mercado Pago e ocorrências da baixa (para o dono ver o que aconteceu, não só no log).
     * issue = numbers_taken | raffle_closed | duplicate | refunded_after_approval | chargeback | amount_mismatch.
     * issue_numbers = números envolvidos na ocorrência.
     */
    public function up(): void
    {
        Schema::table('number_payments', function (Blueprint $table) {
            $table->string('mp_status', 30)->nullable()->after('mp_payment_id');
            $table->string('mp_status_detail', 60)->nullable()->after('mp_status');
            $table->string('issue', 40)->nullable()->index()->after('mp_status_detail');
            $table->json('issue_numbers')->nullable()->after('issue');
            $table->timestamp('refunded_at')->nullable()->after('paid_at');
        });
    }

    public function down(): void
    {
        Schema::table('number_payments', function (Blueprint $table) {
            $table->dropIndex(['issue']);
            $table->dropColumn(['mp_status', 'mp_status_detail', 'issue', 'issue_numbers', 'refunded_at']);
        });
    }
};
