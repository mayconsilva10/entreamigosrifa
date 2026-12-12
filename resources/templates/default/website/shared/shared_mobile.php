<!-- Layout próprio para smartphone (detectado no servidor pelo User-Agent / Client Hints) -->
<header class="rf-m-appbar">
    <img src="{{imageProfileProprietary}}" alt="" class="rf-m-appbar__photo" width="36" height="36">
    <div class="rf-m-appbar__text">
        <small>{{t:raffle.organized_by}}</small>
        <strong>{{nameProprietary}}</strong>
    </div>
    <button type="button" class="rf-m-appbar__btn" onclick="shareRaffle(this)" aria-label="{{t:raffle.share}}">
        <i class="bi bi-share" aria-hidden="true"></i>
    </button>
</header>

<div class="rf-page rf-page--mobile">
    {{message}}

    <section class="rf-hero rf-m-hero" aria-labelledby="rf-title">
        <!-- Foto do prêmio: altura limitada para o título e o preço caberem na primeira tela -->
        <div class="rf-hero__media rf-m-hero__media">
            <div class="swiper rf-hero__swiper">
                <div class="swiper-wrapper">
                    {{slides}}
                </div>
                <div class="swiper-pagination"></div>
            </div>
            <span class="rf-hero__zoom"><i class="bi bi-zoom-in" aria-hidden="true"></i> {{t:raffle.tap_to_zoom}}</span>
            {{purchaseAlerts}}
        </div>

        <!-- Cartão sobreposto à foto (mesmo visual do celular de demonstração da home) -->
        <div class="rf-m-card">
            <div class="rf-m-card__row">
                <span class="rf-m-tag">{{t:raffle.mobile_tag}}</span>
                <span class="rf-badge">{{date_countdown}}</span>
            </div>

            <h1 id="rf-title" class="rf-hero__title rf-m-card__title">{{titleSortition}}</h1>

            <p class="rf-m-price">
                <strong class="rf-m-price__value">{{price}}</strong>
                <span>{{t:raffle.per_number}}</span>
            </p>

            <dl class="rf-m-facts">
                <div>
                    <dt><i class="bi bi-calendar-event" aria-hidden="true"></i> {{t:raffle.stat_draw}}</dt>
                    <dd>{{date_lottery}}</dd>
                </div>
                <div>
                    <dt><i class="bi bi-ticket-detailed" aria-hidden="true"></i> {{t:raffle.stat_numbers}}</dt>
                    <dd>{{qtdNumbers}}</dd>
                </div>
            </dl>

            {{progressSection}}
            {{statsSection}}

            <div class="rf-m-card__buy">
                <a class="rf-btn rf-btn--cta rf-btn--block rf-m-card__cta" href="#numeros">
                    {{t:raffle.cta_pick}} <i class="bi bi-arrow-down" aria-hidden="true"></i>
                </a>
                <p class="rf-m-card__pix"><i class="bi bi-qr-code" aria-hidden="true"></i> {{t:raffle.trust_pix}}</p>
            </div>

            <!-- Atalhos em formato de app -->
            <nav class="rf-m-actions" aria-label="{{t:raffle.how_it_works}}">
                <a href="#" class="rf-m-action" x-data @click.prevent="$dispatch('rf-checkout', 'lookup')">
                    <span class="rf-m-action__icon"><i class="bi bi-search" aria-hidden="true"></i></span>
                    <span>{{t:raffle.bar_view_mine}}</span>
                </a>
                <a href="https://wa.me/{{phone_whatsapp}}?text={{t:raffle.whatsapp_owner_message}}" class="rf-m-action" target="_blank" rel="noopener">
                    <span class="rf-m-action__icon rf-m-action__icon--whats"><i class="bi bi-whatsapp" aria-hidden="true"></i></span>
                    <span>{{t:raffle.talk}}</span>
                </a>
                <button type="button" class="rf-m-action" onclick="shareRaffle(this)">
                    <span class="rf-m-action__icon"><i class="bi bi-share" aria-hidden="true"></i></span>
                    <span>{{t:raffle.share_short}}</span>
                </button>
            </nav>

        </div>
    </section>

    {{pickerSection}}

    <!-- Quem organiza: redes sociais e contato no fim da página -->
    <footer class="rf-m-owner">
        <img src="{{imageProfileProprietary}}" alt="" class="rf-m-owner__photo" width="48" height="48" loading="lazy">
        <div class="rf-m-owner__text">
            <small>{{t:raffle.organized_by}}</small>
            <strong>{{nameProprietary}}</strong>
        </div>
        <div class="rf-owner__social social rf-m-owner__social">{{pageSocial}}</div>
    </footer>

</div>

{{checkoutSection}}
