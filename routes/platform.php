<?php

use App\Http\Controllers\Platform;
use App\Http\Middleware\EnsurePlatformAdminIsActive;
use App\Services\Platform\PlatformOperations;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Gestão da plataforma (prefixo secreto rifa.platform_path, rotas platform.*)
|--------------------------------------------------------------------------
| Registrado em bootstrap/app.php com PreventIndexing + RestrictPlatformAccessByIp no grupo inteiro.
| Visitante sem login recebe 404 em tudo, exceto no login. Toda rota de escrita usa "can:platform.*" e PlatformAudit.
*/
Route::get('/login', [Platform\LoginController::class, 'show'])->name('login');
Route::post('/login', [Platform\LoginController::class, 'login'])->middleware('throttle:20,1')->name('login.attempt');

// Definir senha pelo link do convite/redefinição (uso único, 24 h). Token ou e-mail inválido = 404, como o resto da gestão
Route::get('/password/{token}', [Platform\PasswordSetupController::class, 'show'])->where('token', '[A-Za-z0-9]{20,128}')
    ->middleware('throttle:20,1')->name('password.setup');
Route::post('/password', [Platform\PasswordSetupController::class, 'store'])->middleware('throttle:10,1')->name('password.setup.store');

Route::middleware(EnsurePlatformAdminIsActive::class)->group(function () {
    Route::get('/', [Platform\DashboardController::class, 'index'])->middleware('can:platform.dashboard')->name('dashboard');
    Route::post('/logout', [Platform\LoginController::class, 'logout'])->name('logout');

    // Donos de rifa: leitura para todos os papéis; escrita com platform.customers.manage; "entrar como" só Owner
    Route::controller(Platform\CustomerController::class)->prefix('customers')->name('customers.')->group(function () {
        Route::get('/', 'index')->middleware('can:platform.customers.view')->name('index');
        Route::get('/{customer}', 'show')->whereNumber('customer')->middleware('can:platform.customers.view')->name('show');

        Route::middleware('can:platform.customers.manage')->whereNumber('customer')->group(function () {
            Route::post('/{customer}', 'update')->name('update');
            Route::post('/{customer}/block', 'block')->name('block');
            Route::post('/{customer}/unblock', 'unblock')->name('unblock');
            Route::post('/{customer}/password-reset', 'sendPasswordReset')->middleware('throttle:10,1')->name('password');
            Route::post('/{customer}/mercadopago/disconnect', 'disconnectMercadoPago')->name('mercadopago.disconnect');
        });

        Route::post('/{customer}/impersonate', 'impersonate')->whereNumber('customer')
            ->middleware('can:platform.customers.impersonate')->name('impersonate');
    });

    // Rifas: leitura para todos; suspender/reativar/finalizar com raffles.manage, liberar com finance.manage, excluir só Owner
    Route::controller(Platform\RaffleController::class)->prefix('raffles')->name('raffles.')->group(function () {
        Route::get('/', 'index')->middleware('can:platform.raffles.view')->name('index');
        Route::get('/{raffle}', 'show')->whereNumber('raffle')->middleware('can:platform.raffles.view')->name('show');

        Route::whereNumber('raffle')->group(function () {
            Route::post('/{raffle}/suspend', 'suspend')->middleware('can:platform.raffles.manage')->name('suspend');
            Route::post('/{raffle}/reactivate', 'reactivate')->middleware('can:platform.raffles.manage')->name('reactivate');
            Route::post('/{raffle}/finish', 'finish')->middleware('can:platform.raffles.manage')->name('finish');
            Route::post('/{raffle}/release', 'release')->middleware('can:platform.finance.manage')->name('release');
            Route::post('/{raffle}/delete', 'destroy')->middleware('can:platform.raffles.delete')->name('destroy');
        });
    });

    // Financeiro (tarifas de liberação): leitura e CSV com finance.view; conferir/estornar com finance.manage
    Route::controller(Platform\FinanceController::class)->prefix('finance')->name('finance.')->group(function () {
        Route::get('/', 'index')->middleware('can:platform.finance.view')->name('index');
        Route::get('/export', 'export')->middleware(['can:platform.finance.view', 'throttle:10,1'])->name('export');
        Route::get('/{transaction}', 'show')->whereNumber('transaction')->middleware('can:platform.finance.view')->name('show');

        Route::middleware('can:platform.finance.manage')->whereNumber('transaction')->group(function () {
            Route::post('/{transaction}/check', 'check')->middleware('throttle:20,1')->name('check');
            Route::post('/{transaction}/refund', 'refund')->name('refund');
        });
    });

    // Pagamentos de números (todos os donos): leitura com payments.view; sincronizar/resolver com payments.manage (sem reembolso)
    Route::controller(Platform\PaymentController::class)->prefix('payments')->name('payments.')->group(function () {
        Route::get('/', 'index')->middleware('can:platform.payments.view')->name('index');
        Route::get('/{payment}', 'show')->whereNumber('payment')->middleware('can:platform.payments.view')->name('show');

        Route::middleware('can:platform.payments.manage')->whereNumber('payment')->group(function () {
            Route::post('/{payment}/sync', 'sync')->middleware('throttle:20,1')->name('sync');
            Route::post('/{payment}/resolve', 'resolve')->name('resolve');
        });
    });

    // Cupons de desconto na tarifa de liberação (Owner e Finance): criar, desativar e reativar. Cupom nunca é apagado
    Route::controller(Platform\CouponController::class)->prefix('coupons')->name('coupons.')
        ->middleware('can:platform.coupons.manage')->group(function () {
            Route::get('/', 'index')->name('index');
            Route::post('/', 'store')->middleware('throttle:20,1')->name('store');

            Route::whereNumber('coupon')->group(function () {
                Route::post('/{coupon}/disable', 'disable')->name('disable');
                Route::post('/{coupon}/enable', 'enable')->name('enable');
            });
        });

    // Configurações da plataforma: tudo só com platform.settings.manage (Owner); histórico vem da auditoria (settings.updated)
    Route::controller(Platform\SettingsController::class)->prefix('settings')->name('settings.')
        ->middleware('can:platform.settings.manage')->group(function () {
            Route::get('/', 'index')->name('index');
            Route::post('/fees', 'updateFees')->name('fees');
            Route::post('/general', 'updateGeneral')->name('general');
            Route::post('/notice', 'updateNotice')->name('notice');
        });

    // Recebimento da plataforma (taxa de liberação): conectar/testar/desconectar cada gateway do registro e escolher o ativo
    Route::controller(Platform\GatewaySettingsController::class)->prefix('settings/gateways')->name('settings.gateways.')
        ->middleware('can:platform.settings.manage')->group(function () {
            Route::post('/active', 'activate')->middleware('throttle:10,1')->name('activate');

            Route::where(['gateway' => '[a-z0-9_-]{2,30}'])->group(function () {
                Route::post('/{gateway}/connect', 'connect')->middleware('throttle:10,1')->name('connect');
                Route::post('/{gateway}/test', 'test')->middleware('throttle:10,1')->name('test');
                Route::post('/{gateway}/disconnect', 'disconnect')->name('disconnect');
            });
        });

    // Operação (saúde do sistema): ver com operations.view; rodar comandos e reenviar/apagar jobs com operations.manage (Owner)
    Route::controller(Platform\OperationsController::class)->prefix('operations')->name('operations.')->group(function () {
        Route::get('/', 'index')->middleware('can:platform.operations.view')->name('index');

        Route::middleware('can:platform.operations.manage')->group(function () {
            Route::post('/run/{command}', 'run')->whereIn('command', array_keys(PlatformOperations::COMMANDS))
                ->middleware('throttle:6,1')->name('run');
            Route::post('/failed-jobs/{job}/retry', 'retry')->where('job', '[A-Za-z0-9-]{1,64}')->middleware('throttle:30,1')->name('failed-jobs.retry');
            Route::post('/failed-jobs/{job}/delete', 'forget')->where('job', '[A-Za-z0-9-]{1,64}')->middleware('throttle:30,1')->name('failed-jobs.destroy');
        });
    });

    // Equipe (só Owner): convidar, mudar papel, desativar/reativar, reenviar link. Nunca deixa a gestão sem Owner ativo
    Route::controller(Platform\TeamController::class)->prefix('team')->name('team.')
        ->middleware('can:platform.team.manage')->group(function () {
            Route::get('/', 'index')->name('index');
            Route::post('/', 'invite')->middleware('throttle:10,1')->name('invite');

            Route::whereNumber('member')->group(function () {
                Route::post('/{member}/role', 'updateRole')->name('role');
                Route::post('/{member}/disable', 'disable')->name('disable');
                Route::post('/{member}/enable', 'enable')->name('enable');
                Route::post('/{member}/link', 'resendLink')->middleware('throttle:10,1')->name('link');
            });
        });

    // Auditoria (só Owner): lista com filtros e detalhe com antes/depois
    Route::controller(Platform\AuditController::class)->prefix('audit')->name('audit.')
        ->middleware('can:platform.audit.view')->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('/{log}', 'show')->whereNumber('log')->name('show');
        });

    // Minha conta (todos os papéis): trocar senha e sair dos outros dispositivos
    Route::controller(Platform\AccountController::class)->prefix('account')->name('account.')
        ->middleware('can:platform.account.manage')->group(function () {
            Route::get('/', 'index')->name('index');
            Route::post('/password', 'updatePassword')->middleware('throttle:10,1')->name('password');
            Route::post('/sessions', 'logoutOtherDevices')->middleware('throttle:10,1')->name('sessions');
        });
});
