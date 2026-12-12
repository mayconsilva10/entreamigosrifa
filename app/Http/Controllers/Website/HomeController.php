<?php

namespace App\Http\Controllers\Website;

use App\Http\Controllers\Admin\RaffleController;
use App\Models\PlatformSetting;
use App\Models\Raffle;
use App\Support\GlobalNotice;
use App\Support\LegacyView;
use App\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\Str;

class HomeController extends SiteController
{
    /** Quantidades usadas na tabela de preços da landing. */
    private const PRICING_EXAMPLES = [100, 1000, 10000];

    /**
     * Landing com o simulador "monte sua rifa": o rascunho segue para /admin/sortition/create?title=&numbers=&price=
     * (o login/cadastro, quando necessário, devolve a pessoa para lá via url.intended).
     */
    public function index(): string
    {
        $fee = PlatformSetting::pricePerNumber();
        $currency = (string) config('rifa.default_currency', 'BRL');

        $pricing = '';
        foreach (self::PRICING_EXAMPLES as $count) {
            $pricing .= LegacyView::render('website/site/landing/pricing_row', [
                'count' => e(number_format($count, 0, '', Money::separators()[1])),
                // Sem preço do bilhete não há teto: a tabela mostra números × tarifa, com o mínimo.
                'cost' => e(Money::format(PlatformSetting::releaseFee($count, 0, $currency), $currency)),
            ]);
        }

        $phone = fn (string $source) => LegacyView::render('website/site/landing/phone', ['source' => $source]);

        $content = LegacyView::render('website/site/landing/home', [
            'header' => $this->siteHeader(onHome: true),
            'footer' => $this->siteFooter(onHome: true),
            'fee' => e(Money::format($fee, $currency)),
            'fee_limits' => e($this->feeLimits($currency)),
            'pricing_rows' => $pricing,
            'phone_demo' => $phone('demo'),
            'phone_builder' => $phone('builder'),
            'support_url' => e(PlatformSetting::supportUrl()),
            'data' => $this->landingData($fee, $currency),
        ]);

        return $this->renderSite($content, __('site.meta.title'), __('site.meta.description'), url('/'));
    }

    public function terms(): string
    {
        return $this->legalPage('terms', '/privacy-policy', __('site.footer.privacy'));
    }

    public function privacy(): string
    {
        return $this->legalPage('privacy', '/terms-of-service', __('site.footer.terms'));
    }

    /**
     * "Encontrar uma rifa": as rifas não são listadas publicamente (só quem recebe o link participa).
     * A pessoa cola o link ou o código e é levada para /share/{código}.
     */
    public function listAll(Request $request): string|RedirectResponse
    {
        $input = mb_substr(trim((string) $request->query('code', '')), 0, 300);
        $code = $this->shareCodeFrom($input);

        if ($code !== '' && Raffle::query()->where('share_code', $code)->exists()) {
            return redirect('/share/'.$code);
        }

        $notFound = $input !== '';

        $content = LegacyView::render('website/site/landing/finder', [
            'header' => $this->siteHeader(),
            'footer' => $this->siteFooter(),
            'code' => e($input),
            'box_class' => $notFound ? 'is-invalid' : '',
            'invalid_attr' => $notFound ? 'aria-invalid="true"' : '',
            'error_ref' => $notFound ? ' st-finder-error' : '',
            'autofocus' => $notFound ? 'autofocus' : '',
            'error' => $notFound
                ? '<p class="st-finder__error" id="st-finder-error" role="alert"><i class="bi bi-exclamation-circle" aria-hidden="true"></i>'.e(__('site.finder.not_found')).'</p>'
                : '',
            'data' => $this->pageData(),
        ]);

        return $this->renderSite($content, __('site.finder.meta_title'), __('site.finder.meta_description'), url('/sortitionListAll'));
    }

    /** Aceita o link completo (…/share/{código}?x) ou só o código; devolve o código no formato salvo (slug). */
    private function shareCodeFrom(string $input): string
    {
        if (preg_match('#/share/([^/?\#\s]+)#i', $input, $match)) {
            $input = rawurldecode($match[1]);
        }

        return mb_substr(Str::slug($input), 0, 120);
    }

    /** Termos e privacidade: mesmo layout (resumo, índice que acompanha a leitura e texto completo). */
    private function legalPage(string $page, string $otherPath, string $otherLabel): string
    {
        $currency = (string) config('rifa.default_currency', 'BRL');
        $copy = (array) __('legal.'.$page, [
            'fee' => Money::format(PlatformSetting::pricePerNumber(), $currency),
            'limits' => $this->feeLimits($currency),
        ]);

        $summary = '';
        foreach ($copy['summary'] ?? [] as $index => $item) {
            $summary .= LegacyView::render('website/site/landing/legal_summary_item', [
                'index' => (string) $index,
                'icon' => e($item['icon']),
                'text' => e($item['text']),
            ]);
        }

        $toc = '';
        $sections = '';
        foreach ($copy['sections'] ?? [] as $index => $section) {
            $id = e($section['id']);
            $toc .= LegacyView::render('website/site/landing/legal_toc_item', ['id' => $id, 'title' => e($section['title'])]);
            $sections .= LegacyView::render('website/site/landing/legal_section', [
                'id' => $id,
                'number' => (string) ($index + 1),
                'title' => e($section['title']),
                'body' => $this->legalBody($section),
            ]);
        }

        $content = LegacyView::render('website/site/landing/legal', [
            'header' => $this->siteHeader(),
            'footer' => $this->siteFooter(),
            'eyebrow' => e($copy['eyebrow'] ?? ''),
            'page_title' => e($copy['title'] ?? ''),
            'intro' => e($copy['intro'] ?? ''),
            'summary' => $summary,
            'toc' => $toc,
            'sections' => $sections,
            'support_url' => e(PlatformSetting::supportUrl()),
            'other_url' => e(url($otherPath)),
            'other_label' => e($otherLabel),
            'data' => $this->pageData(),
        ]);

        return $this->renderSite($content, $copy['meta_title'] ?? '', $copy['meta_description'] ?? '', url()->current());
    }

    /** @param  array{paragraphs?: list<string>, items?: list<string>, after?: string}  $section */
    private function legalBody(array $section): string
    {
        $html = '';
        foreach ($section['paragraphs'] ?? [] as $paragraph) {
            // :limits pode vir vazio (sem mínimo nem teto): não deixa espaço duplo.
            $html .= '<p>'.e(preg_replace('/ {2,}/', ' ', trim($paragraph))).'</p>';
        }
        if (! empty($section['items'])) {
            $html .= '<ul>'.implode('', array_map(fn (string $item) => '<li>'.e($item).'</li>', $section['items'])).'</ul>';
        }
        if (! empty($section['after'])) {
            $html .= '<p>'.e($section['after']).'</p>';
        }

        return $html;
    }

    /** Na home os links do menu são âncoras locais (#how); nas outras páginas apontam para a home. */
    private function siteHeader(bool $onHome = false): string
    {
        return LegacyView::render('website/site/landing/header', [
            'home' => $onHome ? '' : e(url('/')),
            ...$this->loginLink(),
        ]);
    }

    private function siteFooter(bool $onHome = false): string
    {
        return LegacyView::render('website/site/landing/footer', [
            'home' => $onHome ? '' : e(url('/')),
            'support_url' => e(PlatformSetting::supportUrl()),
            'year' => date('Y'),
            ...$this->loginLink(),
        ]);
    }

    /** @return array{login_url: string, login_label: string} */
    private function loginLink(): array
    {
        $loggedIn = auth('admin')->check();

        return [
            'login_url' => e(url($loggedIn ? '/admin' : '/admin/login?tab=login')),
            'login_label' => e(__($loggedIn ? 'site.nav.panel' : 'site.nav.login')),
        ];
    }

    private function renderSite(string $content, string $title, string $description, string $url): string
    {
        return LegacyView::render('website/site/landing/__master', [
            'title' => e($title),
            'meta_description' => e($description),
            'meta_url' => e($url),
            'meta_image' => e(url('/storage/images/system/logo-site.png')),
            'site_notice' => GlobalNotice::site(),
            'content' => $content,
            'viteAssets' => $this->viteAssets(),
        ]);
    }

    /** Páginas internas usam o mesmo contrato JSON da landing (o menu lê os textos de site_js). */
    private function pageData(): string
    {
        return $this->landingData(PlatformSetting::pricePerNumber(), (string) config('rifa.default_currency', 'BRL'));
    }

    /** Frase com o mínimo e o teto da tarifa (vazia se nenhum estiver ativo). */
    private function feeLimits(string $currency): string
    {
        $minimum = PlatformSetting::releaseFeeMinimum();
        $capPercent = $currency === PlatformSetting::FEE_CURRENCY ? PlatformSetting::releaseFeeCapPercent() : 0;
        $params = ['minimum' => Money::format($minimum, $currency), 'percent' => Money::percent($capPercent)];

        return match (true) {
            $minimum > 0 && $capPercent > 0 => __('site.pricing.limits_both', $params),
            $minimum > 0 => __('site.pricing.limits_minimum', $params),
            $capPercent > 0 => __('site.pricing.limits_cap', $params),
            default => '',
        };
    }

    /** Contrato com resources/js/site.js (window via <script type="application/json" id="st-data">). */
    private function landingData(float $fee, string $currency): string
    {
        [$decimal, $thousands] = Money::separators();

        $json = json_encode([
            'locale' => str_replace('_', '-', app()->getLocale()),
            'currency' => $currency,
            'decimal' => $decimal,
            'thousands' => $thousands,
            ...PlatformSetting::releaseFeeRule(),
            'numbersMax' => RaffleController::NUMBERS_MAX,
            'createUrl' => url('/admin/sortition/create'),
            'i18n' => trans('site_js'),
        ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE);

        // Impede que "{{...}}" das traduções seja trocado por variáveis da view.
        return str_replace('{{', '{{', (string) $json);
    }

    /** Tags do Vite da landing; vazio se não houver build nem dev server. */
    private function viteAssets(): string
    {
        if (! is_file(public_path('hot')) && ! is_file(public_path('build/manifest.json'))) {
            return '';
        }

        return Vite::__invoke(['resources/css/site.css', 'resources/js/site.js'])->toHtml();
    }
}
