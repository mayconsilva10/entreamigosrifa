<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Platform\CustomerImpersonation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;

/**
 * Botão "Voltar para a gestão" da faixa do /admin: encerra o "entrar como dono" (auditado) e volta para o detalhe do dono.
 * O caminho da gestão só aparece no redirect, e só para quem ainda está logado nela.
 */
class ImpersonationController extends Controller
{
    public function leave(CustomerImpersonation $impersonation): RedirectResponse
    {
        $customerId = $impersonation->stop();

        if ($customerId !== null && Auth::guard('platform')->check() && Route::has('platform.customers.show')) {
            return redirect()->route('platform.customers.show', $customerId);
        }

        return redirect('/admin/login');
    }
}
