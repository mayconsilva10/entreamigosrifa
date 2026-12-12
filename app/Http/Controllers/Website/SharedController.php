<?php

namespace App\Http\Controllers\Website;

use App\Models\Customer;
use App\Models\NumberPayment;
use App\Models\Raffle;
use App\Services\Gateways\PaymentGateways;
use App\Services\MercadoPago;
use App\Services\NumberPaymentSync;
use App\Services\RafflePublicStats;
use App\Services\RaffleRelease;
use App\Support\Device;
use App\Support\GlobalNotice;
use App\Support\LegacyView;
use App\Support\Media;
use App\Support\OgImage;
use App\Support\RaffleHelpers;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Página pública da rifa: /share/{codigo}
 */
class SharedController extends SiteController
{
    public function show(Request $request, string $shareCode, RaffleRelease $release): RedirectResponse|string
    {
        $raffle = Raffle::query()->with('customer')->where('share_code', $shareCode)->firstOrFail();

        // Suspensa pela gestão: sem números, reserva nem pagamento (o motivo só aparece para o dono no /admin)
        if ($raffle->isSuspended()) {
            return $this->renderMasterShared(__('raffle.unavailable_title'), LegacyView::render('website/shared/unavailable'));
        }

        // Rifa ainda não liberada: mostra o pagamento da liberação
        if ($raffle->status === Raffle::STATUS_AWAITING_PAYMENT) {
            if ($release->sync($raffle)) {
                return redirect('/share/'.$raffle->share_code);
            }

            return $this->awaitingRelease($raffle);
        }

        if ($raffle->status === Raffle::STATUS_FINISHED) {
            return $this->renderMasterShared(
                e($raffle->title).' | '.__('raffle.page_draw'),
                $this->winnersPage($raffle),
                $this->metas($raffle),
                $this->viteAssets(),
            );
        }

        $isMobile = Device::isMobile($request);

        return $this->renderMasterShared(
            e($raffle->title).' | Entre Amigos Rifa',
            $this->raffle($request, $raffle, $isMobile),
            $this->metas($raffle),
            $this->viteAssets(),
            $isMobile ? 'rf-mobile' : '',
        );
    }

    /**
     * Rifa ainda não liberada: card "em preparação" no padrão das telas de pagamento do site.
     * O dono logado no painel vai direto ao checkout da liberação; os demais visitantes só veem o aviso.
     */
    private function awaitingRelease(Raffle $raffle): string
    {
        $checkoutUrl = e(url('/admin/'.$raffle->id.'/checkout'));
        $isOwner = auth('admin')->id() === $raffle->customer_id;

        $action = $isOwner
            ? '<a class="rf-btn rf-btn--primary rf-btn--block" href="'.$checkoutUrl.'"><i class="bi bi-unlock-fill" aria-hidden="true"></i> '.e(__('raffle.awaiting_owner_button')).'</a>'
            : '<p class="rf-finish__note"><a href="'.$checkoutUrl.'">'.e(__('raffle.awaiting_owner_link')).'</a></p>';

        return LegacyView::render('website/shared/awaiting_release', [
            'site_notice' => GlobalNotice::site(),
            'raffle' => $this->raffleSummary($raffle),
            'text' => e(__($isOwner ? 'raffle.awaiting_owner_text' : 'raffle.awaiting_text')),
            'action' => $action,
            'viteAssets' => $this->viteTags(['resources/css/raffle.css']),
        ]);
    }

    /** Página da rifa: layout próprio para smartphone ou o layout responsivo padrão (desktop/tablet). */
    private function raffle(Request $request, Raffle $raffle, bool $isMobile): string
    {
        $visitor = $this->visitor();
        $owner = $raffle->customer;
        $qtd = max(1, $raffle->total_numbers);

        $mine = $raffle->numbersOfCustomer($visitor?->id);
        $reservedByMe = $mine['reserved'];
        $totalPay = round($raffle->number_price * count($reservedByMe), 2);

        $counts = $raffle->numberCounts();
        $taken = $counts['paid'] + $counts['reserved'];
        $rules = trim(preg_replace('/\s+/', ' ', strip_tags(html_entity_decode((string) $raffle->draw_rules))));

        $vars = [
            'titleSortition' => e($raffle->title),
            'description' => $raffle->description,
            'price' => $raffle->formatMoney($raffle->number_price),
            'shared' => $raffle->share_code,
            'date_lottery' => RaffleHelpers::dateLottery($raffle),
            'date_countdown' => $this->drawCountdown($raffle),
            'message' => $this->status($request),
            'phone_whatsapp' => '+55'.$owner->phone,
            'name_customer' => e($visitor?->shortName() ?? ''),
            'nameProprietary' => e($owner->name),
            'imageProfileProprietary' => $owner->photoUrl(),
            'pageSocial' => RaffleHelpers::socialLinks($owner),
            'slides' => $this->slides($raffle),
            'soldPercent' => (int) floor($taken * 100 / $qtd),
            'qtdNumbers' => $raffle->total_numbers,
            'availableNumbers' => max(0, (int) $raffle->total_numbers - $taken),
            'draw_rules' => $raffle->draw_rules,
            'rulesSummary' => e(Str::limit($rules, 180)),
            'rulesHidden' => $rules === '' && trim(strip_tags((string) $raffle->description)) === '' ? 'd-none' : '',
            // Pix da reserva já existente (atualizado via AJAX após cada nova reserva)
            'pagePaymentPix' => $reservedByMe ? RaffleHelpers::ownerPix($owner, $totalPay, implode(',', $reservedByMe)) : '',
            'raffleData' => $this->raffleData($raffle, $mine, $visitor),
        ];

        // Valor arrecadado (só números pagos) junto da barra, quando o dono ligou show_raised
        $raised = $raffle->show_raised
            ? '<strong>'.e($raffle->formatMoney(round($raffle->number_price * $counts['paid'], 2))).'</strong> '.e(__('raffle.raised'))
            : '';
        $vars['raisedSuffix'] = $raised === '' ? '' : ' · '.$raised;
        $vars['progressRight'] = $raised !== '' ? $raised
            : e(str_replace('{{availableNumbers}}', (string) $vars['availableNumbers'], __('raffle.stat_available')));

        // Barra de progresso só quando o dono deixou visível (show_progress)
        $vars['progressSection'] = $raffle->show_progress
            ? LegacyView::render($isMobile ? 'website/shared/progress_mobile' : 'website/shared/progress', $vars)
            : '';
        $vars['statsSection'] = $this->publicStats($raffle);
        $vars['purchaseAlerts'] = $raffle->show_purchase_alerts ? LegacyView::render('website/shared/purchase_alerts') : '';

        // Seletor de números e checkout são os mesmos nos dois layouts (mesmo contrato com o raffle.js)
        $vars['pickerSection'] = $this->picker($raffle, $vars);
        $vars['checkoutSection'] = LegacyView::render('website/shared/checkout', $vars);

        return LegacyView::render($isMobile ? 'website/shared/shared_mobile' : 'website/shared/shared', $vars);
    }

    /**
     * Bloco abaixo da barra: participantes + compras na última hora (show_participants) e top 3 (show_ranking).
     * Some por inteiro quando as duas opções estão desligadas ou ainda não há vendas.
     */
    private function publicStats(Raffle $raffle): string
    {
        if (! $raffle->show_participants && ! $raffle->show_ranking) {
            return '';
        }

        $stats = app(RafflePublicStats::class);
        $participants = $raffle->show_participants ? $stats->participants($raffle) : 0;
        $participantsBlock = $participants > 0 ? LegacyView::render('website/shared/public_participants', [
            'participantsLabel' => e(trans_choice('raffle.stats_participants', $participants)),
            'lastHourLabel' => e(trans_choice('raffle.stats_last_hour', $stats->purchasesLastHour($raffle))),
        ]) : '';

        $ranking = $raffle->show_ranking ? $stats->ranking($raffle) : [];
        $items = '';
        foreach ($ranking as $index => $buyer) {
            $items .= LegacyView::render('website/shared/public_ranking_item', [
                'position' => $index + 1,
                'positionLabel' => e(__('raffle.ranking_position', ['position' => $index + 1])),
                'name' => e($buyer['name']),
                'numbersLabel' => e(trans_choice('raffle.ranking_numbers', $buyer['numbers'])),
            ]);
        }
        $rankingBlock = $items !== '' ? LegacyView::render('website/shared/public_ranking', ['rankingItems' => $items]) : '';

        if ($participantsBlock === '' && $rankingBlock === '') {
            return '';
        }

        return LegacyView::render('website/shared/public_stats', [
            'participantsBlock' => $participantsBlock,
            'rankingBlock' => $rankingBlock,
        ]);
    }

    /**
     * Seletor conforme o modelo da rifa: modo random = só o painel de quantidade (sem abas nem grade);
     * modo pick = grade, com a aba Surpresinha apenas quando allow_random está ligado.
     *
     * @param  array<string, mixed>  $vars
     */
    private function picker(Raffle $raffle, array $vars): string
    {
        if ($raffle->isRandomMode()) {
            $vars['pickerTitle'] = e(__('raffle.random_mode_title'));
            $vars['pickerTabs'] = '';
            $vars['pickerGrid'] = '';
            $vars['pickerLucky'] = LegacyView::render('website/shared/picker_lucky', $vars + [
                'luckyPanelAria' => 'role="region" aria-labelledby="rf-picker-title"',
                'luckyHint' => e(__('raffle.random_mode_hint')),
            ]);

            return LegacyView::render('website/shared/picker', $vars);
        }

        $withLucky = $raffle->allowsRandomPick();
        $vars['pickerTitle'] = e(__('raffle.pick_title'));
        $vars['pickerTabs'] = $withLucky ? LegacyView::render('website/shared/picker_tabs', $vars) : '';
        $vars['pickerLucky'] = $withLucky ? LegacyView::render('website/shared/picker_lucky', $vars + [
            'luckyPanelAria' => 'role="tabpanel" aria-labelledby="rf-tab-lucky" x-show="mode === \'lucky\'" x-cloak',
            'luckyHint' => e(__('raffle.lucky_hint')),
        ]) : '';
        $vars['pickerGrid'] = LegacyView::render('website/shared/picker_grid', $vars + [
            'gridPanelAria' => $withLucky ? 'role="tabpanel" aria-labelledby="rf-tab-pick" x-show="mode === \'pick\'"' : '',
        ]);

        return LegacyView::render('website/shared/picker', $vars);
    }

    /** "em X dias" / "hoje" / "amanhã" até o sorteio; vazio se sem data ou já passou. */
    private function drawCountdown(Raffle $raffle): string
    {
        if (! $raffle->draw_date) {
            return '';
        }

        $days = (int) now()->startOfDay()->diffInDays($raffle->draw_date->copy()->startOfDay(), false);

        return match (true) {
            $days < 0 => '',
            $days === 0 => __('raffle.countdown_today'),
            $days === 1 => __('raffle.countdown_tomorrow'),
            default => __('raffle.countdown_days', ['count' => $days]),
        };
    }

    /** Slides da galeria do prêmio (Swiper 4:5 + GLightbox). */
    private function slides(Raffle $raffle): string
    {
        $html = '';
        foreach ($raffle->photosList() as $key => $path) {
            $html .= LegacyView::render('website/shared/photo_slide', [
                'local' => Media::url($path),
                'alt' => e(__('raffle.photo_alt', ['title' => $raffle->title, 'number' => $key + 1])),
                'loading' => $key === 0 ? 'eager' : 'lazy',
            ]);
        }

        return $html !== '' ? $html : LegacyView::render('website/shared/photo_slide', [
            'local' => url('storage/images/system/favicon.ico'),
            'alt' => e($raffle->title),
            'loading' => 'eager',
        ]);
    }

    /**
     * Estado compacto da grade para o front (window.__RAFFLE__):
     * status = um caractere por número, na ordem (D disponível, R reservado, U pago/indisponível).
     *
     * @param  array{reserved: list<int>, paid: list<int>}  $mine
     */
    private function raffleData(Raffle $raffle, array $mine, ?Customer $visitor): string
    {
        $gateway = app(PaymentGateways::class)->forRaffle($raffle);

        $data = [
            'shareCode' => $raffle->share_code,
            'price' => (float) $raffle->number_price,
            'currency' => $raffle->currency ?: config('rifa.default_currency'),
            'locale' => str_replace('_', '-', app()->getLocale()),
            'i18n' => trans('raffle_js'),
            'total' => (int) $raffle->total_numbers,
            'status' => $raffle->statusString(),
            'mine' => $mine,
            'drawDate' => RaffleHelpers::dateLottery($raffle),
            'customer' => $visitor ? ['id' => $visitor->id, 'name' => $visitor->shortName(), 'hasEmail' => filled($visitor->email)] : null,
            // Modelo e limites (o servidor valida de novo na reserva; o cliente só espelha)
            'mode' => $raffle->isRandomMode() ? Raffle::MODE_RANDOM : Raffle::MODE_PICK,
            'allowRandom' => $raffle->allowsRandomPick(),
            'minPerOrder' => $raffle->minPerOrder(),
            'maxPerOrder' => $raffle->maxPerOrder(),
            'requireEmail' => (bool) $raffle->require_email,
            'showProgress' => (bool) $raffle->show_progress,
            'reservationMinutes' => $raffle->reservation_minutes,
            // Prazo real da reserva já existente do visitante (null = sem expiração ou nada reservado)
            'reservationExpiresAt' => $raffle->reservationExpiresAtFor($visitor?->id)?->toIso8601String(),
            // Avisos "Maria comprou o nº 036": só compras pagas e só quando o dono ligou a opção
            'purchaseAlerts' => $raffle->show_purchase_alerts ? app(RafflePublicStats::class)->recentPurchases($raffle) : [],
            'endpoints' => [
                'finish' => url('/checkoutFinish/'.$raffle->share_code),
                'myNumbers' => url('/checkout/'.$raffle->share_code),
                'mine' => url('/share/'.$raffle->share_code.'/mine'),
                'reserve' => url('/api/v1/reserveNumbers/'.$raffle->share_code),
                'reserveRandom' => url('/api/v1/reserveRandom/'.$raffle->share_code),
                'register' => url('/customer/fastRegister'),
                'mercadoPago' => $gateway?->supportsCheckout() ? url('/getMercadoPagoCheckOut/'.$raffle->share_code) : null,
                // Pix na conta Mercado Pago do dono, com baixa automática
                'pix' => $gateway ? url('/checkout/'.$raffle->share_code.'/pix') : null,
            ],
        ];

        return json_encode($data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE);
    }

    /** Tags do Vite (CSS/JS isolados da página da rifa); vazio se não houver build nem dev server. */
    private function viteAssets(): string
    {
        return $this->viteTags(['resources/css/raffle.css', 'resources/js/raffle.js']);
    }

    /** Página do resultado: um cartão por prêmio, na ordem em que os números foram registrados. */
    private function winnersPage(Raffle $raffle): string
    {
        $items = '';
        $default = url('storage/images/profile/profile_default.png');

        foreach ($raffle->winnersList() as $position => $winner) {
            // Colaboradores do cadastro rápido não têm e-mail: procura também pelo telefone
            $customer = match (true) {
                ! empty($winner->email) => Customer::query()->where('email', $winner->email)->first(),
                ! empty($winner->phone) => Customer::query()->where('phone', $winner->phone)->first(),
                default => null,
            };

            $prize = (string) ($winner->prize ?? '');

            $items .= LegacyView::render('website/shared/customers/winners', [
                'number' => e($raffle->label((int) $winner->number)),
                'name_winner' => e($winner->name ?: __('raffle.no_winner')),
                'prize' => $prize !== '' ? '<p class="rf-winner__prize"><i class="bi bi-gift" aria-hidden="true"></i> '.str_replace('{{', '{&#123;', e($prize)).'</p>' : '',
                'photo' => $customer ? $customer->photoUrl() : $default,
                'place' => e(__('raffle.winners_place', ['position' => $position + 1])),
                'highlight' => $position === 0 ? ' rf-winner--first' : '',
            ]);
        }

        return LegacyView::render('website/shared/winner', [
            'pageItensWinners' => $items,
            'title' => e($raffle->title),
            'drawDate' => $raffle->draw_date
                ? '<p class="rf-winners__date"><i class="bi bi-calendar-event" aria-hidden="true"></i> '.e(__('raffle.winners_draw_date', ['date' => $raffle->draw_date->translatedFormat(__('common.date_format'))])).'</p>'
                : '',
        ]);
    }

    /** Meta OG/Twitter: foto do prêmio + preço e data do sorteio no texto da prévia. */
    private function metas(Raffle $raffle): array
    {
        $description = trim(preg_replace('/\s+/', ' ', strip_tags(html_entity_decode((string) $raffle->description))));
        $price = $raffle->formatMoney($raffle->number_price);
        $offer = __('raffle.og_offer', ['price' => $price, 'date' => RaffleHelpers::dateLottery($raffle)]);
        $photo = $raffle->photosList()[0] ?? null;

        $counts = $raffle->numberCounts();
        $taken = $counts['paid'] + $counts['reserved'];
        $card = OgImage::url($raffle, (int) floor($taken * 100 / max(1, $raffle->total_numbers)));

        return [
            'meta_title' => $raffle->title.' · '.$price,
            'meta_description' => Str::limit($description !== '' ? $offer.'. '.$description : $offer, 200),
            'meta_image' => $card ?? ($photo ? Media::url($photo) : url('storage/images/system/favicon.ico')),
            'meta_image_size' => $card
                ? '<meta property="og:image:width" content="1200" />'
                    .'<meta property="og:image:height" content="630" />'
                    .'<meta property="og:image:type" content="image/jpeg" />'
                : '',
            'meta_image_alt' => $raffle->title,
            'meta_url' => url('/share/'.$raffle->share_code),
        ];
    }

    private function status(Request $request): string
    {
        return $this->statusMessage($request, [
            'created' => ['success', __('raffle.status_created')],
            'invalid_phone' => ['danger', __('raffle.status_invalid_phone')],
            'not_register_customer_fast' => ['warning', __('raffle.status_not_registered')],
            'not_selected_number' => ['warning', __('raffle.status_not_selected')],
            'payment_failed' => ['warning', __('raffle.status_payment_failed')],
        ]);
    }

    /**
     * Números do colaborador logado nesta rifa (drawer "Consultar meus números").
     * Inclui o Pix do dono para o total reservado quando não há Mercado Pago
     * e o pagamento pendente (Pix para voltar a pagar ou Checkout Pro em análise).
     */
    public function mine(string $shareCode, NumberPaymentSync $sync): JsonResponse
    {
        $visitor = $this->visitor();
        if (! $visitor) {
            return response()->json(['message' => __('raffle.status_not_registered')], 401);
        }

        $raffle = Raffle::query()->with('customer')->where('share_code', $shareCode)->firstOrFail();
        $pending = $this->pendingPaymentOf($raffle, $visitor, $sync);
        ['reserved' => $reserved, 'paid' => $paid] = $raffle->numbersOfCustomer($visitor->id);
        $totalPay = round($raffle->number_price * count($reserved), 2);

        return response()->json([
            'customer' => ['id' => $visitor->id, 'name' => $visitor->shortName()],
            'reserved' => $reserved,
            'paid' => $paid,
            'total_pay' => $totalPay,
            'total_pay_label' => $raffle->formatMoney($totalPay),
            'expires_at' => $reserved ? $raffle->reservationExpiresAtFor($visitor->id)?->toIso8601String() : null,
            'pix_html' => $reserved && ! $raffle->isSuspended() && ! MercadoPago::acceptsNumberPayments($raffle)
                ? RaffleHelpers::ownerPix($raffle->customer, $totalPay, implode(',', $reserved))
                : null,
            'pending_payment' => $pending ? [
                'id' => $pending->id,
                'method' => $pending->method,
                'numbers' => $pending->numbers,
                'total_pay_label' => $raffle->formatMoney($pending->amount),
                'expires_at' => $pending->expires_at?->toIso8601String(),
                'in_review' => $pending->method === NumberPayment::METHOD_CHECKOUT_PRO
                    && $pending->gatewayStatus()?->isOpen() === true,
            ] : null,
        ]);
    }

    /**
     * Pagamento pendente e ainda válido (ou Checkout Pro em análise) do colaborador nesta rifa (conferido na API no máximo a cada poucos segundos).
     * Só quando a rifa aceita o Mercado Pago do dono; o QR Code não vai nesta resposta.
     */
    private function pendingPaymentOf(Raffle $raffle, Customer $visitor, NumberPaymentSync $sync): ?NumberPayment
    {
        if (! MercadoPago::acceptsNumberPayments($raffle)) {
            return null;
        }

        $pending = NumberPayment::query()
            ->where('raffle_id', $raffle->id)
            ->where('customer_id', $visitor->id)
            ->pending()
            ->latest('id')
            ->first();

        $pending = $pending ? $sync->syncIfStale($pending) : null;

        return $pending?->isPending() && (! $pending->isExpired() || $pending->isInReview()) ? $pending : null;
    }

    /** Lista simples dos números de um colaborador. */
    public function numbersOfCustomer(string $shareCode, int $idCustomer): string
    {
        $raffle = Raffle::query()->where('share_code', $shareCode)->firstOrFail();

        $html = '';
        foreach ($raffle->takenNumbers()->where('customer_id', $idCustomer)->orderBy('number')->pluck('number') as $number) {
            $html .= LegacyView::render('website/checkout/list', ['number' => $number, 'css' => '', 'category' => '']);
        }

        return $this->renderMaster('Entre Amigos', $html, 'index');
    }
}
