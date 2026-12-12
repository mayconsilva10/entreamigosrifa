<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * released_at: quando a reserva dos números foi liberada automaticamente (pagamento terminou sem pagar).
     * issue_resolved_at/issue_resolved_by: o dono marcou a ocorrência como resolvida (deixa de contar como pendência).
     */
    public function up(): void
    {
        Schema::table('number_payments', function (Blueprint $table) {
            $table->timestamp('released_at')->nullable()->after('refunded_at');
            $table->timestamp('issue_resolved_at')->nullable()->after('issue_numbers');
            $table->unsignedBigInteger('issue_resolved_by')->nullable()->after('issue_resolved_at');
        });
    }

    public function down(): void
    {
        Schema::table('number_payments', function (Blueprint $table) {
            $table->dropColumn(['released_at', 'issue_resolved_at', 'issue_resolved_by']);
        });
    }
};
