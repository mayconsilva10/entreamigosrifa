<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Baixa automática: confere pagamentos pendentes caso algum webhook do Mercado Pago se perca
Schedule::command('payments:sync-pending')->everyFiveMinutes()->withoutOverlapping();

// Tokens OAuth dos donos (validade de 180 dias)
Schedule::command('mercadopago:refresh-tokens')->daily()->withoutOverlapping();

// Reserva manual com prazo (reservation_minutes da rifa): devolve ao sorteio os números vencidos sem pagamento vivo
Schedule::command('raffles:release-expired-reservations')->everyFiveMinutes()->withoutOverlapping();
