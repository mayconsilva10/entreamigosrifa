<?php

namespace App\Support;

use App\Models\PlatformSetting;

/**
 * Aviso global da plataforma (configurado na gestão): faixa no topo do /admin e do site. Vazio quando desligado.
 */
final class GlobalNotice
{
    /** Tom do componente admin/components/notice para cada tipo do aviso. */
    private const ADMIN_TONES = ['info' => 'info', 'warning' => 'pending', 'danger' => 'danger'];

    private const ICONS = ['info' => 'bi-info-circle-fill', 'warning' => 'bi-exclamation-triangle-fill', 'danger' => 'bi-exclamation-octagon-fill'];

    /** Faixa do painel do dono (/admin). */
    public static function admin(): string
    {
        $notice = PlatformSetting::globalNotice();
        if ($notice === null) {
            return '';
        }

        return '<div class="adm-global-notice">'.LegacyView::render('admin/components/notice', [
            'tone' => self::ADMIN_TONES[$notice['type']],
            'role' => $notice['type'] === 'danger' ? 'alert' : 'status',
            'icon' => self::ICONS[$notice['type']],
            'message' => self::text($notice['text']),
        ]).'</div>';
    }

    /** Faixa do site público (landing e página da rifa). */
    public static function site(): string
    {
        $notice = PlatformSetting::globalNotice();
        if ($notice === null) {
            return '';
        }

        return LegacyView::render('website/site/global_notice', [
            'type' => $notice['type'],
            'role' => $notice['type'] === 'danger' ? 'alert' : 'status',
            'icon' => self::ICONS[$notice['type']],
            'message' => self::text($notice['text']),
        ]);
    }

    /** Texto do Owner escapado e sem "{{" (não pode virar variável de outra view do LegacyView). */
    private static function text(string $value): string
    {
        return str_replace('{{', '{&#123;', e($value));
    }
}
