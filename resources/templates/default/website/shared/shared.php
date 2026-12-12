<div class="rf-page">
    {{message}}

    <!-- Hero: galeria + informações essenciais -->
    <section class="rf-hero" aria-labelledby="rf-title">
        <div class="rf-hero__media">
            <div class="swiper rf-hero__swiper">
                <div class="swiper-wrapper">
                    {{slides}}
                </div>
                <div class="swiper-pagination"></div>
            </div>
            <span class="rf-hero__zoom"><i class="bi bi-zoom-in" aria-hidden="true"></i> {{t:raffle.tap_to_zoom}}</span>
            {{purchaseAlerts}}
        </div>

        <div class="rf-hero__info">
            <h1 id="rf-title" class="rf-hero__title">{{titleSortition}}</h1>

            <div class="rf-hero__price">
                <span class="rf-hero__price-value">{{price}}</span>
                <span class="rf-hero__price-unit">{{t:raffle.per_number}}</span>
            </div>

            <!-- Dados-chave: quando é o sorteio e quantos números existem -->
            <dl class="rf-stats">
                <div class="rf-stat">
                    <dt><i class="bi bi-calendar-event" aria-hidden="true"></i> {{t:raffle.stat_draw}}</dt>
                    <dd class="rf-stat__value">{{date_lottery}}</dd>
                    <dd class="rf-stat__sub"><span class="rf-badge">{{date_countdown}}</span></dd>
                </div>
                <div class="rf-stat">
                    <dt><i class="bi bi-ticket-detailed" aria-hidden="true"></i> {{t:raffle.stat_numbers}}</dt>
                    <dd class="rf-stat__value">{{qtdNumbers}}</dd>
                    <dd class="rf-stat__sub">{{t:raffle.stat_available}}</dd>
                </div>
            </dl>

            {{progressSection}}
            {{statsSection}}

            <div class="rf-hero__actions">
                <a class="rf-btn rf-btn--cta rf-hero__cta" href="#numeros">
                    <i class="bi bi-hand-index-thumb" aria-hidden="true"></i> {{t:raffle.cta_pick}}
                </a>
                <button type="button" class="rf-btn rf-btn--outline rf-hero__share" onclick="shareRaffle(this)" aria-label="{{t:raffle.share}}">
                    <i class="bi bi-share" aria-hidden="true"></i> <span>{{t:raffle.share_short}}</span>
                </button>
            </div>

            <!-- Selos de confiança (compactos, dentro do hero) -->
            <ul class="rf-trust__list" aria-label="{{t:raffle.how_it_works}}">
                <li><i class="bi bi-lightning-charge" aria-hidden="true"></i> {{t:raffle.trust_pix}}</li>
                <li><i class="bi bi-ticket" aria-hidden="true"></i> {{t:raffle.trust_instant}}</li>
                <li><i class="bi bi-bell" aria-hidden="true"></i> {{t:raffle.trust_notified}}</li>
            </ul>
        </div>

        <!-- Rodapé do hero: quem organiza a rifa -->
        <footer class="rf-owner">
            <img src="{{imageProfileProprietary}}" alt="" class="rf-owner__photo" width="44" height="44" loading="lazy">
            <div class="rf-owner__text">
                <small>{{t:raffle.organized_by}}</small>
                <strong>{{nameProprietary}}</strong>
            </div>
            <div class="rf-owner__social social">{{pageSocial}}</div>
            <a class="rf-btn rf-btn--ghost rf-owner__whats" href="https://wa.me/{{phone_whatsapp}}?text={{t:raffle.whatsapp_owner_message}}" target="_blank" rel="noopener">
                <i class="bi bi-whatsapp" aria-hidden="true"></i> {{t:raffle.talk}}
            </a>
        </footer>
    </section>

    {{pickerSection}}

</div>

{{checkoutSection}}
