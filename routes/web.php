<?php

use App\Http\Controllers\Admin;
use App\Http\Controllers\Api\V1Controller;
use App\Http\Controllers\GatewayWebhookController;
use App\Http\Controllers\MercadoPagoController;
use App\Http\Controllers\PlatformGatewayWebhookController;
use App\Http\Controllers\Website;
use App\Http\Middleware\BlockDuringImpersonation;
use App\Http\Middleware\EnsureCustomerCanUsePanel;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Site público
|--------------------------------------------------------------------------
*/
Route::get('/', [Website\HomeController::class, 'index']);
Route::get('/terms-of-service', [Website\HomeController::class, 'terms']);
Route::get('/privacy-policy', [Website\HomeController::class, 'privacy']);
Route::get('/sortitionListAll', [Website\HomeController::class, 'listAll']);
Route::get('/sortitionList/{categorie}', fn () => '<h1>EM CONSTRUÇÃO</h1>');

Route::get('/share/{shareCode}', [Website\SharedController::class, 'show']);
Route::get('/share/{shareCode}/mine', [Website\SharedController::class, 'mine']);
Route::get('/checkout/{shareCode}/{idCustomer}', [Website\SharedController::class, 'numbersOfCustomer'])->whereNumber('idCustomer');
Route::post('/customer/fastRegister', [Website\CustomerController::class, 'fastRegister']);
Route::get('/website/logout', [Website\CustomerController::class, 'logout']);

Route::get('/checkoutFinish/{shareCode}', [Website\CheckoutController::class, 'finish']);
Route::middleware('auth:website')->group(function () {
    Route::get('/getMercadoPagoCheckOut/{shareCode}', [Website\CheckoutController::class, 'mercadoPago']);
    // Pix direto na conta do dono da rifa + status para a baixa automática na própria página
    Route::post('/checkout/{shareCode}/pix', [Website\CheckoutController::class, 'pix'])->middleware('throttle:10,1');
    Route::get('/checkout/{shareCode}/pix/{paymentId}', [Website\CheckoutController::class, 'pixStatus'])->whereNumber('paymentId');
});

/*
|--------------------------------------------------------------------------
| Painel do dono da rifa (/admin)
|--------------------------------------------------------------------------
*/
Route::middleware('guest:admin')->group(function () {
    Route::get('/admin/login', [Admin\LoginController::class, 'show']);
    Route::post('/admin/login', [Admin\LoginController::class, 'login']);
    Route::post('/newCustomer', [Admin\LoginController::class, 'register']);
    // Redefinição de senha pelo link enviado pela equipe da plataforma
    Route::get('/admin/reset-password/{token}', [Admin\PasswordResetController::class, 'show'])->name('admin.password.reset');
    Route::post('/admin/reset-password', [Admin\PasswordResetController::class, 'update'])->middleware('throttle:10,1')->name('admin.password.update');
});
Route::post('/admin/login-google', [Admin\LoginController::class, 'loginGoogle']);
Route::get('/admin/account-recovery', [Admin\LoginController::class, 'accountRecovery']);
Route::get('/admin/logout', [Admin\LoginController::class, 'logout']);
// Fim do "entrar como dono" (faixa no topo do /admin); volta para o detalhe do dono na gestão
Route::post('/admin/impersonation/leave', [Admin\ImpersonationController::class, 'leave'])->name('admin.impersonation.leave');

// Retorno e webhook antigos do Mercado Pago (liberação de rifas; cobranças emitidas antes do webhook genérico)
Route::get('/admin/payments/notificationMp', [MercadoPagoController::class, 'back']);
Route::post('/admin/payments/notificationMp', [MercadoPagoController::class, 'webhook']);

// Webhook das taxas de liberação recebidas na conta da plataforma, em qualquer gateway do registro
Route::post('/webhooks/{gateway}/platform', PlatformGatewayWebhookController::class)
    ->where('gateway', '[a-z0-9_]+')
    ->middleware('throttle:gateway-webhook')
    ->name('webhooks.gateway.platform');

// Webhook dos pagamentos de números recebidos na conta do dono (baixa automática); a rota do Mercado Pago é a antiga
Route::post('/webhooks/mercadopago/owner/{owner}', [GatewayWebhookController::class, 'mercadoPagoOwner'])
    ->whereNumber('owner')
    ->middleware('throttle:gateway-webhook')
    ->name('webhooks.mercadopago.owner');
Route::post('/webhooks/{gateway}/owner/{owner}', [GatewayWebhookController::class, 'owner'])
    ->where('gateway', '[a-z0-9_]+')
    ->whereNumber('owner')
    ->middleware('throttle:gateway-webhook')
    ->name('webhooks.gateway.owner');

Route::middleware(['auth:admin', EnsureCustomerCanUsePanel::class])->prefix('admin')->group(function () {
    Route::get('/', [Admin\HomeController::class, 'index']);

    // Configurações da conta
    Route::controller(Admin\CustomerController::class)->group(function () {
        Route::get('/customers', 'index');
        Route::get('/customer/profile', 'profile');
        Route::post('/customer/editProfile', 'updateProfile');
        Route::get('/customer/payment', 'payment');
        Route::post('/customer/setPayments', 'updatePayments')->middleware(BlockDuringImpersonation::class);
        Route::get('/customer/social', 'social');
        Route::post('/customer/social', 'updateSocial');
        Route::get('/customer/notification', 'notification');
        Route::post('/customer/notification', 'updateNotification');
        Route::get('/customer/getPassword', 'password')->middleware(BlockDuringImpersonation::class);
        Route::post('/customer/setPassword', 'updatePassword')->middleware(BlockDuringImpersonation::class);
        Route::get('/customer/payments-history', 'paymentsHistory');
    });

    // Conexão da conta Mercado Pago (OAuth)
    // Dinheiro e senha: bloqueados enquanto a gestão está "vendo como" o dono
    Route::controller(Admin\MercadoPagoConnectController::class)->prefix('customer/mercadopago')->middleware(BlockDuringImpersonation::class)->group(function () {
        Route::get('/connect', 'connect')->name('admin.mercadopago.connect');
        Route::get('/callback', 'callback')->name('admin.mercadopago.callback');
        Route::post('/disconnect', 'disconnect');
        Route::post('/token', 'storeToken')->middleware('throttle:10,1')->name('admin.mercadopago.token');
    });

    // Gateways de pagamento: gateway ativo, conexão por chave de API e desconexão (qualquer gateway do registro)
    Route::controller(Admin\GatewayConnectController::class)->prefix('customer/gateways')->middleware(BlockDuringImpersonation::class)->group(function () {
        Route::post('/active', 'activate')->name('admin.gateways.active');
        Route::post('/{gateway}/key', 'storeKey')->where('gateway', '[a-z0-9_]+')->middleware('throttle:10,1')->name('admin.gateways.key');
        Route::post('/{gateway}/webhook-secret', 'storeWebhookSecret')->where('gateway', '[a-z0-9_]+')->middleware('throttle:10,1')->name('admin.gateways.webhook_secret');
        Route::post('/{gateway}/disconnect', 'disconnect')->where('gateway', '[a-z0-9_]+')->name('admin.gateways.disconnect');
    });

    // Rifas
    Route::controller(Admin\RaffleController::class)->prefix('sortition')->group(function () {
        Route::get('/', 'index');
        Route::get('/create', 'create');
        Route::post('/create', 'store');
        Route::post('/delete', 'destroy');
        Route::post('/fastRegisterCustomersNumbers', 'assignNumbers');
        Route::get('/viewSortition/{shareCode}', 'preview');
        Route::post('/{raffleId}/duplicate', 'duplicate')->whereNumber('raffleId');
        Route::get('/{raffleId}/edit', 'edit')->whereNumber('raffleId');
        Route::post('/{raffleId}/edit', 'update')->whereNumber('raffleId');
        Route::post('/{raffleId}/deleteImageSortition', 'deleteImage')->whereNumber('raffleId');
        Route::get('/{raffleId}/list', 'marked')->whereNumber('raffleId');
        Route::post('/{raffleId}/confirmNumbersCustomers', 'confirmNumbers')->whereNumber('raffleId');
        Route::post('/{raffleId}/cancelNumbersCustomers', 'cancelNumbers')->whereNumber('raffleId');
        Route::get('/{raffleId}/listSortition', 'manage')->whereNumber('raffleId');
        Route::get('/{raffleId}/winnerLottery', 'winners')->whereNumber('raffleId');
        Route::post('/{raffleId}/winnerLottery', 'addWinner')->whereNumber('raffleId');
        Route::get('/{raffleId}/winnerPreview', 'previewWinner')->whereNumber('raffleId');
        Route::post('/{raffleId}/deleteWinnerLottery/{index}', 'deleteWinner')->whereNumber(['raffleId', 'index']);
        Route::post('/{raffleId}/executeFinishLottery', 'finish')->whereNumber('raffleId');
        Route::post('/{raffleId}/payments/{paymentId}/check', 'checkPayment')
            ->whereNumber(['raffleId', 'paymentId'])
            ->middleware('throttle:mercadopago-check');
        Route::post('/{raffleId}/payments/{paymentId}/resolve', 'resolvePaymentIssue')->whereNumber(['raffleId', 'paymentId'])->middleware(BlockDuringImpersonation::class);
    });

    // Pagamento da liberação da rifa
    Route::get('/{raffleId}/checkout', [Admin\CheckoutController::class, 'index'])->whereNumber('raffleId')->middleware(BlockDuringImpersonation::class);
    Route::get('/{raffleId}/checkout/status', [Admin\CheckoutController::class, 'status'])->whereNumber('raffleId');
    Route::get('/{raffleId}/checkout/return', [Admin\CheckoutController::class, 'returnFromCheckout'])->whereNumber('raffleId');
    Route::post('/{raffleId}/checkout/pix', [Admin\CheckoutController::class, 'pix'])->whereNumber('raffleId')
        ->middleware(['throttle:10,1', BlockDuringImpersonation::class]);
    Route::post('/{raffleId}/checkout/coupon', [Admin\CheckoutController::class, 'applyCoupon'])->whereNumber('raffleId')
        ->middleware([BlockDuringImpersonation::class, 'throttle:10,1']);
    Route::post('/{raffleId}/checkout/coupon/remove', [Admin\CheckoutController::class, 'removeCoupon'])->whereNumber('raffleId')
        ->middleware(BlockDuringImpersonation::class);
});

/*
|--------------------------------------------------------------------------
| API v1 (chamada pelo JavaScript das páginas, usa a sessão)
|--------------------------------------------------------------------------
*/
Route::prefix('api/v1')->group(function () {
    Route::get('/', [V1Controller::class, 'details']);
    Route::post('/auth', [V1Controller::class, 'token']);
    Route::get('/customers/getDataCustomers', [V1Controller::class, 'customerByPhone'])->middleware(['auth:admin', EnsureCustomerCanUsePanel::class]);
    Route::match(['get', 'post'], '/setNumberCustomer/{shareCode}/{idCustomer}', [V1Controller::class, 'toggleNumber'])->whereNumber('idCustomer');
    Route::post('/reserveNumbers/{shareCode}', [V1Controller::class, 'reserveNumbers']);
    Route::post('/reserveRandom/{shareCode}', [V1Controller::class, 'reserveRandom']);
    Route::get('/getNumbersCustomer/{shareCode}/{idCustomer}', [V1Controller::class, 'numbersOfCustomer'])->whereNumber('idCustomer');
    Route::post('/sortition/newCodeShared', [Admin\RaffleController::class, 'updateCodeShare'])->middleware(['auth:admin', EnsureCustomerCanUsePanel::class]);
});
