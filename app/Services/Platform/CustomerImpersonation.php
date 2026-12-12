<?php

namespace App\Services\Platform;

use App\Models\Customer;
use App\Models\PlatformAdmin;
use App\Services\PlatformAudit;
use Illuminate\Support\Facades\Auth;

/**
 * "Entrar como dono" (só Owner): loga no guard "admin" como o dono, na mesma sessão em que o usuário da gestão continua logado.
 * Início e fim são auditados. Enquanto durar, ações de dinheiro e de senha do /admin ficam bloqueadas (BlockDuringImpersonation)
 * e a sessão só vale enquanto o usuário da gestão estiver logado e ainda puder entrar como dono (EnsureCustomerCanUsePanel).
 */
class CustomerImpersonation
{
    public const SESSION_KEY = 'platform_impersonation';

    public const ABILITY = 'platform.customers.impersonate';

    public function start(PlatformAdmin $admin, Customer $customer, string $reason = ''): void
    {
        Auth::guard('admin')->login($customer);
        session()->put(self::SESSION_KEY, [
            'admin_id' => $admin->getKey(),
            'customer_id' => $customer->getKey(),
            'started_at' => now()->getTimestamp(),
        ]);

        PlatformAudit::record('customer.impersonation_started', $customer, array_filter(['reason' => $reason]), $admin);
    }

    /**
     * Encerra a sessão como dono (logout só do guard "admin"; a sessão da gestão continua). Retorna o id do dono, ou null se não havia.
     */
    public function stop(): ?int
    {
        $data = $this->data();
        if ($data === null) {
            return null;
        }

        session()->forget(self::SESSION_KEY);
        Auth::guard('admin')->logout();

        $customer = Customer::query()->find($data['customer_id']);
        PlatformAudit::record('customer.impersonation_ended', $customer, [
            'customer_id' => $data['customer_id'],
            'duration_seconds' => max(0, now()->getTimestamp() - $data['started_at']),
        ], PlatformAdmin::query()->find($data['admin_id']));

        return $data['customer_id'];
    }

    /** Há uma sessão "entrar como" aberta para o dono logado no guard "admin". */
    public function active(): bool
    {
        $data = $this->data();

        return $data !== null && (int) Auth::guard('admin')->id() === $data['customer_id'];
    }

    /** A sessão "entrar como" ainda é válida: usuário da gestão logado, ativo e com permissão. */
    public function stillAllowed(): bool
    {
        $data = $this->data();
        $admin = Auth::guard('platform')->user();

        return $data !== null && $admin instanceof PlatformAdmin
            && (int) $admin->getKey() === $data['admin_id']
            && $admin->canPerform(self::ABILITY);
    }

    /**
     * @return array{admin_id: int, customer_id: int, started_at: int}|null
     */
    public function data(): ?array
    {
        $data = session(self::SESSION_KEY);

        if (! is_array($data) || ! isset($data['admin_id'], $data['customer_id'], $data['started_at'])) {
            return null;
        }

        return [
            'admin_id' => (int) $data['admin_id'],
            'customer_id' => (int) $data['customer_id'],
            'started_at' => (int) $data['started_at'],
        ];
    }
}
