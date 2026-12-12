<a class="st-skip" href="#main">{{t:site.skip}}</a>

<div class="st-root" x-data="landing">
  {{header}}

  <main id="main">
    <!-- ===== Hero ===== -->
    <section class="st-hero" aria-labelledby="st-hero-title">
      <div class="st-hero__bg" aria-hidden="true">
        <span class="st-blob st-blob--1"></span><span class="st-blob st-blob--2"></span><span class="st-blob st-blob--3"></span>
      </div>
      <div class="st-container st-hero__grid">
        <div class="st-hero__copy">
          <p class="st-badge st-rise" style="--d:0"><i class="bi bi-stars" aria-hidden="true"></i>{{t:site.hero.badge}}</p>
          <h1 class="st-hero__title st-rise" style="--d:1" id="st-hero-title">
            {{t:site.hero.title_1}} <span class="st-gradient-text">{{t:site.hero.title_2}}</span>
          </h1>
          <p class="st-hero__subtitle st-rise" style="--d:2">{{t:site.hero.subtitle}}</p>

          <form class="st-ask st-rise" style="--d:3" @submit.prevent="startFromHero()">
            <label class="st-ask__label" for="st-hero-prize">{{t:site.hero.label}}</label>
            <div class="st-ask__box">
              <i class="bi bi-gift" aria-hidden="true"></i>
              <input id="st-hero-prize" type="text" maxlength="255" autocomplete="off" x-model="title"
                     placeholder="{{t:site.hero.placeholder}}">
              <button type="submit" class="st-btn st-btn--primary">
                <span>{{t:site.hero.submit}}</span><i class="bi bi-arrow-right" aria-hidden="true"></i>
              </button>
            </div>
          </form>

          <div class="st-ideas st-rise" style="--d:4">
            <span class="st-ideas__label">{{t:site.hero.ideas}}</span>
            <template x-for="idea in ideas.slice(0, 4)" :key="idea.title">
              <button type="button" class="st-chip" @click="pickIdea(idea, true)">
                <i class="bi" :class="idea.icon" aria-hidden="true"></i><span x-text="idea.title"></span>
              </button>
            </template>
          </div>

          <ul class="st-proof st-rise" style="--d:5">
            <li><i class="bi bi-check-circle-fill" aria-hidden="true"></i>{{t:site.hero.proof_1}}</li>
            <li><i class="bi bi-check-circle-fill" aria-hidden="true"></i>{{t:site.hero.proof_2}}</li>
            <li><i class="bi bi-check-circle-fill" aria-hidden="true"></i>{{t:site.hero.proof_3}}</li>
          </ul>
        </div>

        <div class="st-hero__visual st-rise" style="--d:2" role="img" aria-label="{{t:site.hero.demo_label}}">
          <div class="st-float st-float--1" aria-hidden="true"><i class="bi bi-qr-code"></i>Pix</div>
          <div class="st-float st-float--2" aria-hidden="true"><i class="bi bi-trophy-fill"></i>Federal</div>
          <div class="st-float st-float--3" aria-hidden="true"><i class="bi bi-whatsapp"></i>WhatsApp</div>
          {{phone_demo}}
        </div>
      </div>
    </section>

    <!-- ===== Faixa de confiança ===== -->
    <section class="st-marquee" aria-label="{{t:site.trust.label}}">
      <div class="st-marquee__track">
        <ul>
          <li><i class="bi bi-qr-code" aria-hidden="true"></i>{{t:site.trust.pix}}</li>
          <li><i class="bi bi-lightning-charge-fill" aria-hidden="true"></i>{{t:site.trust.mp}}</li>
          <li><i class="bi bi-whatsapp" aria-hidden="true"></i>{{t:site.trust.whatsapp}}</li>
          <li><i class="bi bi-trophy-fill" aria-hidden="true"></i>{{t:site.trust.lottery}}</li>
          <li><i class="bi bi-people-fill" aria-hidden="true"></i>{{t:site.trust.panel}}</li>
        </ul>
        <ul aria-hidden="true">
          <li><i class="bi bi-qr-code"></i>{{t:site.trust.pix}}</li>
          <li><i class="bi bi-lightning-charge-fill"></i>{{t:site.trust.mp}}</li>
          <li><i class="bi bi-whatsapp"></i>{{t:site.trust.whatsapp}}</li>
          <li><i class="bi bi-trophy-fill"></i>{{t:site.trust.lottery}}</li>
          <li><i class="bi bi-people-fill"></i>{{t:site.trust.panel}}</li>
        </ul>
      </div>
    </section>

    <!-- ===== Simulador ===== -->
    <section class="st-section st-builder" id="builder" aria-labelledby="st-builder-title">
      <div class="st-container">
        <header class="st-section__head" data-reveal>
          <p class="st-eyebrow">{{t:site.builder.eyebrow}}</p>
          <h2 class="st-section__title" id="st-builder-title">{{t:site.builder.title}}</h2>
          <p class="st-section__subtitle">{{t:site.builder.subtitle}}</p>
        </header>

        <div class="st-builder__grid">
          <form class="st-card st-wizard" id="st-wizard" data-reveal @submit.prevent="next()" novalidate>
            <ol class="st-steps" aria-label="{{t:site.builder.steps_label}}">
              <li :class="{ 'is-active': step === 1, 'is-done': step > 1 }">
                <button type="button" @click="goTo(1)" :aria-current="step === 1 ? 'step' : null"><span class="st-steps__dot">1</span>{{t:site.builder.step_1}}</button>
              </li>
              <li :class="{ 'is-active': step === 2, 'is-done': step > 2 }">
                <button type="button" @click="goTo(2)" :aria-current="step === 2 ? 'step' : null"><span class="st-steps__dot">2</span>{{t:site.builder.step_2}}</button>
              </li>
              <li :class="{ 'is-active': step === 3 }">
                <button type="button" @click="goTo(3)" :aria-current="step === 3 ? 'step' : null"><span class="st-steps__dot">3</span>{{t:site.builder.step_3}}</button>
              </li>
            </ol>
            <div class="st-steps__bar" aria-hidden="true"><span :style="`width:${(step - 1) * 50}%`"></span></div>
            <p class="st-sr-only" aria-live="polite" x-text="$t('step_of', { step })"></p>

            <!-- Etapa 1: prêmio -->
            <fieldset class="st-pane" x-show="step === 1" x-transition:enter="st-pane--enter" x-transition:enter-start="st-pane--from">
              <legend class="st-pane__title">{{t:site.builder.q1}}</legend>
              <input class="st-input st-input--lg" id="st-title" type="text" maxlength="255" autocomplete="off" x-model="title" x-ref="title"
                     placeholder="{{t:site.hero.placeholder}}" :aria-invalid="error === 'title' ? 'true' : null" aria-describedby="st-title-hint st-title-error">
              <p class="st-hint" id="st-title-hint">{{t:site.builder.q1_hint}}</p>
              <p class="st-error" id="st-title-error" x-show="error === 'title'" x-text="$t('title_required')"></p>
              <div class="st-ideas st-ideas--grid">
                <template x-for="idea in ideas" :key="idea.title">
                  <button type="button" class="st-chip" :class="title === idea.title && 'is-active'" @click="pickIdea(idea)">
                    <i class="bi" :class="idea.icon" aria-hidden="true"></i><span x-text="idea.title"></span>
                  </button>
                </template>
              </div>
            </fieldset>

            <!-- Etapa 2: meta e formato -->
            <fieldset class="st-pane" x-show="step === 2" x-cloak x-transition:enter="st-pane--enter" x-transition:enter-start="st-pane--from">
              <legend class="st-pane__title">{{t:site.builder.q2}}</legend>
              <div class="st-money">
                <span class="st-money__symbol" aria-hidden="true" x-text="symbol"></span>
                <input class="st-input st-input--lg is-num" id="st-goal" type="text" inputmode="decimal" autocomplete="off" x-model="goalText" x-ref="goal"
                       :aria-invalid="error === 'goal' ? 'true' : null" aria-describedby="st-goal-hint st-goal-error" aria-label="{{t:site.builder.q2}}">
              </div>
              <div class="st-presets">
                <template x-for="preset in goalPresets" :key="preset">
                  <button type="button" class="st-chip st-chip--sm" :class="goal === preset && 'is-active'" @click="setGoal(preset)" x-text="money(preset, 0)"></button>
                </template>
              </div>
              <p class="st-hint" id="st-goal-hint">{{t:site.builder.q2_hint}}</p>
              <p class="st-error" id="st-goal-error" x-show="error === 'goal'" x-text="$t('goal_required')"></p>

              <div class="st-strategies" x-show="strategies.length" role="radiogroup" aria-labelledby="st-strategies-title">
                <p class="st-label" id="st-strategies-title">{{t:site.builder.strategies}}</p>
                <p class="st-hint">{{t:site.builder.strategies_hint}}</p>
                <div class="st-strategies__list">
                  <template x-for="(option, index) in strategies" :key="option.key">
                    <button type="button" role="radio" class="st-strategy" :class="strategy === option.key && 'is-active'"
                            :aria-checked="(strategy === option.key).toString()" @click="pickStrategy(option)">
                      <span class="st-strategy__badge" x-show="option.key === 'balanced'" x-text="$t('recommended')"></span>
                      <i class="bi st-strategy__icon" :class="option.icon" aria-hidden="true"></i>
                      <span class="st-strategy__name" x-text="option.name"></span>
                      <span class="st-strategy__line is-num" x-text="$t('strategy_line', { count: int(option.count), price: money(option.price) })"></span>
                      <span class="st-strategy__text" x-text="option.text"></span>
                    </button>
                  </template>
                </div>
              </div>

              <details class="st-custom" :open="strategy === null" @toggle="customOpen = $el.open">
                <summary><i class="bi bi-pencil-square" aria-hidden="true"></i>{{t:site.builder.custom}}</summary>
                <div class="st-custom__grid">
                  <div>
                    <label class="st-label" for="st-numbers">{{t:site.builder.numbers}}</label>
                    <input class="st-input is-num" id="st-numbers" type="number" min="1" :max="numbersMax" step="1" inputmode="numeric"
                           :value="numbers" @input="setNumbers($event.target.value)" :aria-invalid="error === 'numbers' ? 'true' : null">
                  </div>
                  <div>
                    <label class="st-label" for="st-price">{{t:site.builder.price}}</label>
                    <div class="st-money st-money--sm">
                      <span class="st-money__symbol" aria-hidden="true" x-text="symbol"></span>
                      <input class="st-input is-num" id="st-price" type="text" inputmode="decimal" autocomplete="off"
                             :value="priceText" @input="setPrice($event.target.value)" :aria-invalid="error === 'price' ? 'true' : null">
                    </div>
                  </div>
                </div>
                <p class="st-error" x-show="error === 'numbers'" x-text="$t('numbers_invalid', { max: int(numbersMax) })"></p>
                <p class="st-error" x-show="error === 'price'" x-text="$t('price_invalid')"></p>
              </details>
              <p class="st-warn" x-show="belowGoal" x-cloak><i class="bi bi-exclamation-triangle-fill" aria-hidden="true"></i><span x-text="$t('below_goal')"></span></p>
            </fieldset>

            <!-- Etapa 3: revisar -->
            <fieldset class="st-pane" x-show="step === 3" x-cloak x-transition:enter="st-pane--enter" x-transition:enter-start="st-pane--from">
              <legend class="st-pane__title">{{t:site.builder.q3}}</legend>
              <p class="st-review__prize"><i class="bi bi-gift" aria-hidden="true"></i><span x-text="title"></span></p>
              <dl class="st-summary">
                <div class="st-summary__main">
                  <dt>{{t:site.builder.summary_raise}}</dt>
                  <dd class="is-num" x-text="money(potential)"></dd>
                  <dd class="st-summary__formula is-num" x-text="$t('strategy_line', { count: int(numbers), price: money(price) })"></dd>
                </div>
                <div x-show="goal > 0 && !belowGoal">
                  <dt>{{t:site.builder.summary_goal}}</dt>
                  <dd x-text="$t('goal_line', { count: int(toGoal), percent: percentLabel(toGoal / numbers) })"></dd>
                </div>
                <div>
                  <dt>{{t:site.builder.summary_fee}}</dt>
                  <dd class="is-num" x-text="money(releaseCost)"></dd>
                  <dd class="st-summary__note" x-show="feeNote" x-text="feeNote"></dd>
                </div>
                <div>
                  <dt>{{t:site.builder.summary_net}}</dt>
                  <dd class="is-num st-summary__net" x-text="money(potential - releaseCost)"></dd>
                </div>
              </dl>
              <p class="st-warn" x-show="belowGoal"><i class="bi bi-exclamation-triangle-fill" aria-hidden="true"></i><span x-text="$t('below_goal')"></span></p>
              <a class="st-btn st-btn--cta st-btn--lg st-btn--block" :href="createHref">
                <i class="bi bi-lightning-charge-fill" aria-hidden="true"></i><span>{{t:site.builder.create}}</span>
              </a>
              <p class="st-hint st-center">{{t:site.builder.create_hint}}</p>
            </fieldset>

            <div class="st-wizard__nav" x-show="step < 3">
              <button type="button" class="st-btn st-btn--ghost" x-show="step > 1" @click="back()"><i class="bi bi-arrow-left" aria-hidden="true"></i>{{t:site.builder.back}}</button>
              <button type="submit" class="st-btn st-btn--primary st-wizard__next">{{t:site.builder.next}}<i class="bi bi-arrow-right" aria-hidden="true"></i></button>
            </div>
            <div class="st-wizard__nav" x-show="step === 3" x-cloak>
              <button type="button" class="st-btn st-btn--ghost" @click="back()"><i class="bi bi-arrow-left" aria-hidden="true"></i>{{t:site.builder.back}}</button>
            </div>
          </form>

          <div class="st-builder__preview" data-reveal>
            <div class="st-builder__sticky">
              <p class="st-sr-only">{{t:site.builder.preview_label}}</p>
              {{phone_builder}}
              <button type="button" class="st-btn st-btn--soft" @click="$dispatch('st-simulate')">
                <i class="bi bi-play-fill" aria-hidden="true"></i>
                <span x-show="!simulated">{{t:site.builder.simulate}}</span><span x-show="simulated" x-cloak>{{t:site.builder.simulate_again}}</span>
              </button>
            </div>
          </div>
        </div>
      </div>
    </section>

    <!-- ===== Como funciona ===== -->
    <section class="st-section st-section--tint" id="how" aria-labelledby="st-how-title">
      <div class="st-container">
        <header class="st-section__head" data-reveal>
          <p class="st-eyebrow">{{t:site.how.eyebrow}}</p>
          <h2 class="st-section__title" id="st-how-title">{{t:site.how.title}}</h2>
        </header>
        <ol class="st-how" data-reveal>
          <li class="st-how__step" style="--d:0">
            <span class="st-how__icon"><i class="bi bi-magic" aria-hidden="true"></i></span>
            <span class="st-how__num" aria-hidden="true">01</span>
            <h3>{{t:site.how.step_1_title}}</h3>
            <p>{{t:site.how.step_1_text}}</p>
          </li>
          <li class="st-how__step" style="--d:1">
            <span class="st-how__icon"><i class="bi bi-share-fill" aria-hidden="true"></i></span>
            <span class="st-how__num" aria-hidden="true">02</span>
            <h3>{{t:site.how.step_2_title}}</h3>
            <p>{{t:site.how.step_2_text}}</p>
          </li>
          <li class="st-how__step" style="--d:2">
            <span class="st-how__icon"><i class="bi bi-trophy-fill" aria-hidden="true"></i></span>
            <span class="st-how__num" aria-hidden="true">03</span>
            <h3>{{t:site.how.step_3_title}}</h3>
            <p>{{t:site.how.step_3_text}}</p>
          </li>
        </ol>
      </div>
    </section>

    <!-- ===== Dicas ===== -->
    <section class="st-section" id="tips" aria-labelledby="st-tips-title">
      <div class="st-container">
        <header class="st-section__head" data-reveal>
          <p class="st-eyebrow">{{t:site.tips.eyebrow}}</p>
          <h2 class="st-section__title" id="st-tips-title">{{t:site.tips.title}}</h2>
          <p class="st-section__subtitle">{{t:site.tips.subtitle}}</p>
        </header>
        <ul class="st-tips">
          <li class="st-tip" data-reveal style="--d:0"><i class="bi bi-wallet2" aria-hidden="true"></i><h3>{{t:site.tips.price_title}}</h3><p>{{t:site.tips.price_text}}</p></li>
          <li class="st-tip" data-reveal style="--d:1"><i class="bi bi-calendar-event" aria-hidden="true"></i><h3>{{t:site.tips.date_title}}</h3><p>{{t:site.tips.date_text}}</p></li>
          <li class="st-tip" data-reveal style="--d:2"><i class="bi bi-shield-check" aria-hidden="true"></i><h3>{{t:site.tips.lottery_title}}</h3><p>{{t:site.tips.lottery_text}}</p></li>
          <li class="st-tip" data-reveal style="--d:0"><i class="bi bi-camera" aria-hidden="true"></i><h3>{{t:site.tips.photo_title}}</h3><p>{{t:site.tips.photo_text}}</p></li>
          <li class="st-tip" data-reveal style="--d:1"><i class="bi bi-megaphone" aria-hidden="true"></i><h3>{{t:site.tips.waves_title}}</h3><p>{{t:site.tips.waves_text}}</p></li>
          <li class="st-tip" data-reveal style="--d:2"><i class="bi bi-graph-up-arrow" aria-hidden="true"></i><h3>{{t:site.tips.progress_title}}</h3><p>{{t:site.tips.progress_text}}</p></li>
        </ul>
      </div>
    </section>

    <!-- ===== Preço ===== -->
    <section class="st-section st-section--tint" id="pricing" aria-labelledby="st-pricing-title">
      <div class="st-container st-pricing">
        <div class="st-pricing__copy" data-reveal>
          <p class="st-eyebrow">{{t:site.pricing.eyebrow}}</p>
          <h2 class="st-section__title" id="st-pricing-title">{{t:site.pricing.title}}</h2>
          <p class="st-section__subtitle">{{t:site.pricing.subtitle}}</p>
          <ul class="st-checks">
            <li><i class="bi bi-check-circle-fill" aria-hidden="true"></i>{{t:site.pricing.free_1}}</li>
            <li><i class="bi bi-check-circle-fill" aria-hidden="true"></i>{{t:site.pricing.free_2}}</li>
            <li><i class="bi bi-check-circle-fill" aria-hidden="true"></i>{{t:site.pricing.free_3}}</li>
          </ul>
          <a class="st-btn st-btn--primary st-btn--lg" href="#builder">{{t:site.pricing.cta}}<i class="bi bi-arrow-right" aria-hidden="true"></i></a>
        </div>
        <div class="st-card st-pricing__card" data-reveal>
          <p class="st-pricing__fee"><span class="is-num">{{fee}}</span><small>{{t:site.phone.per_number}}</small></p>
          <table class="st-table">
            <thead><tr><th scope="col">{{t:site.pricing.col_numbers}}</th><th scope="col">{{t:site.pricing.col_cost}}</th></tr></thead>
            <tbody>{{pricing_rows}}</tbody>
          </table>
          <p class="st-pricing__limits">{{fee_limits}}</p>
        </div>
      </div>
    </section>

    <!-- ===== Dúvidas ===== -->
    <section class="st-section" id="faq" aria-labelledby="st-faq-title">
      <div class="st-container st-faq">
        <header class="st-section__head st-faq__head" data-reveal>
          <p class="st-eyebrow">{{t:site.faq.eyebrow}}</p>
          <h2 class="st-section__title" id="st-faq-title">{{t:site.faq.title}}</h2>
          <p class="st-section__subtitle">{{t:site.faq.subtitle}}
            <a href="{{support_url}}" target="_blank" rel="noopener"><i class="bi bi-whatsapp" aria-hidden="true"></i> {{t:site.faq.support}}</a></p>
        </header>
        <div class="st-faq__list" data-reveal>
          <details class="st-qa" open><summary>{{t:site.faq.q1}}<i class="bi bi-chevron-down" aria-hidden="true"></i></summary><p>{{t:site.faq.a1}} {{fee_limits}}</p></details>
          <details class="st-qa"><summary>{{t:site.faq.q2}}<i class="bi bi-chevron-down" aria-hidden="true"></i></summary><p>{{t:site.faq.a2}}</p></details>
          <details class="st-qa"><summary>{{t:site.faq.q3}}<i class="bi bi-chevron-down" aria-hidden="true"></i></summary><p>{{t:site.faq.a3}}</p></details>
          <details class="st-qa"><summary>{{t:site.faq.q4}}<i class="bi bi-chevron-down" aria-hidden="true"></i></summary><p>{{t:site.faq.a4}}</p></details>
          <details class="st-qa"><summary>{{t:site.faq.q5}}<i class="bi bi-chevron-down" aria-hidden="true"></i></summary><p>{{t:site.faq.a5}}</p></details>
          <details class="st-qa"><summary>{{t:site.faq.q6}}<i class="bi bi-chevron-down" aria-hidden="true"></i></summary><p>{{t:site.faq.a6}}</p></details>
          <details class="st-qa"><summary>{{t:site.faq.q7}}<i class="bi bi-chevron-down" aria-hidden="true"></i></summary><p>{{t:site.faq.a7}}</p></details>
        </div>
      </div>
    </section>

    <!-- ===== CTA final ===== -->
    <section class="st-final" aria-labelledby="st-final-title">
      <div class="st-container st-final__inner" data-reveal>
        <h2 id="st-final-title">{{t:site.final.title}}</h2>
        <p>{{t:site.final.subtitle}}</p>
        <a class="st-btn st-btn--light st-btn--lg" href="#builder">{{t:site.final.cta}}<i class="bi bi-arrow-right" aria-hidden="true"></i></a>
      </div>
    </section>
  </main>

  {{footer}}
</div>

<script type="application/json" id="st-data">{{data}}</script>
