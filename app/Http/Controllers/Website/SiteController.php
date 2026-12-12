<?php

namespace App\Http\Controllers\Website;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\Raffle;
use App\Support\GlobalNotice;
use App\Support\LegacyView;
use App\Support\Media;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;

/**
 * Base do site público.
 */
abstract class SiteController extends Controller
{
    /** Colaborador logado no site (cadastro rápido por telefone). */
    protected function visitor(): ?Customer
    {
        return auth('website')->user();
    }

    /**
     * Tags do Vite para as entradas informadas; vazio se não houver build nem dev server.
     *
     * @param  list<string>  $entries
     */
    protected function viteTags(array $entries): string
    {
        if (! is_file(public_path('hot')) && ! is_file(public_path('build/manifest.json'))) {
            return '';
        }

        return Vite::__invoke($entries)->toHtml();
    }

    protected function renderMaster(string $title, string $content, string $css = ''): string
    {
        return LegacyView::render('website/__master', [
            'title' => $title.' | Entre Amigos',
            'content' => $content,
            'css_style' => $css,
        ]);
    }

    protected function renderMasterShared(string $title, string $content, array $metas = [], string $viteAssets = '', string $bodyClass = ''): string
    {
        return LegacyView::render('website/shared/__master', [
            'title' => $title,
            'site_notice' => GlobalNotice::site(),
            'content' => $content,
            'css_style' => '',
            'meta_title' => e($metas['meta_title'] ?? 'Entre Amigos Rifa'),
            'meta_description' => e($metas['meta_description'] ?? ''),
            'meta_image' => $metas['meta_image'] ?? url('/'),
            'meta_image_alt' => e($metas['meta_image_alt'] ?? 'Entre Amigos Rifa'),
            'meta_image_size' => $metas['meta_image_size'] ?? '',
            'meta_url' => $metas['meta_url'] ?? url()->current(),
            'viteAssets' => $viteAssets,
            'bodyClass' => $bodyClass,
        ]);
    }

    /** Foto e título da rifa no topo do card, para o visitante saber de qual rifa se trata (cards rf-finish). */
    protected function raffleSummary(Raffle $raffle): string
    {
        $photo = $raffle->photosList()[0] ?? null;
        $image = $photo ? '<img class="rf-finish__thumb" src="'.e(Media::url($photo)).'" alt="" width="56" height="56">' : '';

        return '<div class="rf-finish__raffle">'.$image
            .'<div><small>'.e(__('raffle.finish_raffle_label')).'</small><strong>'.e($raffle->title).'</strong></div></div>';
    }

    protected function header(bool $innerPage = true): string
    {
        return LegacyView::render('website/site/header', [
            'link' => $innerPage ? url('/') : '',
            'css_style' => $innerPage ? 'header-inner-pages' : '',
        ]);
    }

    protected function alert(string $css, string $message): string
    {
        return LegacyView::render('website/alert/status', ['css' => $css, 'message' => $message]);
    }

    /** @param  array<string, array{0: string, 1: string}>  $messages */
    protected function statusMessage(Request $request, array $messages): string
    {
        $status = $request->query('status');
        if (! $status || ! isset($messages[$status])) {
            return '';
        }

        return $this->alert($messages[$status][0], $messages[$status][1]);
    }
}
