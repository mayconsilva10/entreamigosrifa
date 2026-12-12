<?php

namespace App\Services;

use App\Models\PlatformAdmin;
use App\Models\PlatformAuditLog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Auditoria da gestão: toda ação de escrita chama record(). Autor = usuário logado no guard "platform"
 * (ou o informado), IP e user agent da requisição atual. Nunca grave tokens ou senhas em $changes.
 */
class PlatformAudit
{
    /**
     * @param  array<string, mixed>  $changes  {before, after} ou contexto da ação
     */
    public static function record(string $action, ?Model $subject = null, array $changes = [], ?PlatformAdmin $actor = null): PlatformAuditLog
    {
        $request = request();
        $actor ??= auth('platform')->user();

        return PlatformAuditLog::query()->create([
            'platform_admin_id' => $actor?->getKey(),
            'action' => $action,
            'subject_type' => $subject?->getMorphClass(),
            'subject_id' => $subject?->getKey(),
            'changes' => $changes === [] ? null : $changes,
            'ip' => $request->ip(),
            'user_agent' => Str::limit((string) $request->userAgent(), 250, ''),
        ]);
    }

    /**
     * Rótulo traduzido da ação (platform.audit.actions). As chaves têm ponto ("customer.blocked"), então são lidas
     * do array do grupo: __('platform.audit.actions.customer.blocked') procuraria um array "customer" e não acharia.
     * Ação sem tradução aparece como foi gravada.
     */
    public static function label(string $action): string
    {
        $labels = __('platform.audit.actions');
        $label = is_array($labels) ? ($labels[$action] ?? null) : null;

        return is_string($label) && $label !== '' ? $label : $action;
    }

    /** Rótulo traduzido do tipo de objeto (platform.audit.subjects.{customer|raffle|...}); sem tradução = nome da classe. */
    public static function subjectLabel(?string $subjectType): string
    {
        if ($subjectType === null || $subjectType === '') {
            return '—';
        }

        $key = Str::snake(class_basename($subjectType));
        $labels = __('platform.audit.subjects');
        $label = is_array($labels) ? ($labels[$key] ?? null) : null;

        return is_string($label) ? $label : class_basename($subjectType);
    }
}
