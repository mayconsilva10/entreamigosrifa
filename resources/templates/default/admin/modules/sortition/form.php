{{header}}

<form id="adm-raffle-form" class="adm-rform" method="post" enctype="multipart/form-data" x-data="raffleForm" @submit="onSubmit($event)">
  <div class="adm-rform__main">
    <!-- 1. Prêmio -->
    <section class="adm-card adm-fsection" aria-labelledby="sec-prize">
      <header class="adm-fsection__head">
        <span class="adm-fsection__step" aria-hidden="true">1</span>
        <div>
          <h2 class="adm-fsection__title" id="sec-prize">{{t:admin.raffle_form.sections.prize}}</h2>
          <p class="adm-hint">{{t:admin.raffle_form.sections.prize_hint}}</p>
        </div>
      </header>

      <div class="adm-field">
        <label class="adm-label" for="title">{{t:admin.raffle_form.fields.title}} <span class="adm-req" aria-hidden="true">*</span></label>
        <input class="adm-input" type="text" name="title" id="title" value="{{raffle_title}}" maxlength="255" required
               placeholder="{{t:admin.raffle_form.fields.title_placeholder}}" x-model="title" {{inv_title}} aria-describedby="title-hint{{desc_title}}">
        <div class="adm-field__meta">
          <span class="adm-hint" id="title-hint">{{t:admin.raffle_form.fields.title_hint}}</span>
          <span class="adm-hint adm-field__count" x-text="`${title.length}/255`"></span>
        </div>
        {{err_title}}
      </div>

      <div class="adm-field">
        <label class="adm-label" for="description">{{t:admin.raffle_form.fields.description}}</label>
        <textarea class="adm-input" name="description" id="description" rows="5" {{inv_description}} aria-describedby="description-hint{{desc_description}}">{{description}}</textarea>
        <span class="adm-hint" id="description-hint">{{t:admin.raffle_form.fields.description_hint}}</span>
        {{err_description}}
      </div>

      <div class="adm-field">
        <span class="adm-label" id="photos-label">{{t:admin.raffle_form.fields.photos}}</span>

        <ul class="adm-photos" x-show="photos.length || files.length" x-cloak aria-labelledby="photos-label">
          <template x-for="photo in photos" :key="'p' + photo.key">
            <li class="adm-photo">
              <img :src="photo.url" alt="" loading="lazy">
              <button type="button" class="adm-photo__remove" @click="removePhoto(photo)" :disabled="busy" :aria-label="$t('form_photo_remove')" :title="$t('form_photo_remove')">
                <i class="bi bi-trash" aria-hidden="true"></i>
              </button>
            </li>
          </template>
          <template x-for="item in files" :key="item.id">
            <li class="adm-photo is-new">
              <img :src="item.url" alt="">
              <span class="adm-photo__tag" x-text="$t('form_photo_new')"></span>
              <button type="button" class="adm-photo__remove" @click="removeFile(item.id)" :aria-label="$t('form_photo_discard', { name: item.name })" :title="$t('form_photo_discard', { name: item.name })">
                <i class="bi bi-x-lg" aria-hidden="true"></i>
              </button>
            </li>
          </template>
        </ul>

        <label class="adm-dropzone" :class="dragging && 'is-dragging'" for="photos"
               @dragover.prevent="dragging = true" @dragleave.prevent="dragging = false" @drop.prevent="onDrop($event)">
          <i class="bi bi-cloud-arrow-up" aria-hidden="true"></i>
          <span class="adm-dropzone__title">{{t:admin.raffle_form.fields.photos_drop}}</span>
          <span class="adm-hint" id="photos-hint">{{t:admin.raffle_form.fields.photos_hint}}</span>
          <input class="adm-dropzone__input" type="file" name="photos[]" id="photos" multiple accept="image/jpeg,image/png,image/webp"
                 x-ref="files" @change="onPick($event)" {{inv_photos}} aria-describedby="photos-hint{{desc_photos}}">
        </label>
        {{err_photos}}
      </div>
    </section>

    <!-- 2. Números e preço -->
    <section class="adm-card adm-fsection" aria-labelledby="sec-numbers">
      <header class="adm-fsection__head">
        <span class="adm-fsection__step" aria-hidden="true">2</span>
        <div>
          <h2 class="adm-fsection__title" id="sec-numbers">{{t:admin.raffle_form.sections.numbers}}</h2>
          <p class="adm-hint">{{t:admin.raffle_form.sections.numbers_hint}}</p>
        </div>
      </header>

      <div class="adm-fgrid">
        <div class="adm-field">
          <label class="adm-label" for="generated_numbers">{{t:admin.raffle_form.fields.numbers}} <span class="adm-req" aria-hidden="true">*</span></label>
          <input class="adm-input is-num" type="number" name="generated_numbers" id="generated_numbers" value="{{generated_numbers}}"
                 min="1" max="{{numbers_max}}" step="1" inputmode="numeric" required x-model.number="total"
                 {{numbers_locked}} {{inv_generated_numbers}} aria-describedby="numbers-hint{{desc_generated_numbers}}">
          <div class="adm-presets" x-show="!locked" role="group" aria-label="{{t:admin.raffle_form.fields.numbers_presets}}">
            <template x-for="preset in presets" :key="preset">
              <button type="button" class="adm-chip" :class="Number(total) === preset && 'is-active'" :aria-pressed="Number(total) === preset"
                      @click="total = preset" x-text="int(preset)"></button>
            </template>
          </div>
          <p class="adm-hint" id="numbers-hint">
            <span x-show="!locked">{{t:admin.raffle_form.fields.numbers_hint}}</span>
            <span class="adm-lock" x-show="locked" x-cloak><i class="bi bi-lock-fill" aria-hidden="true"></i>{{t:admin.raffle_form.fields.numbers_locked}}</span>
          </p>
          {{err_generated_numbers}}
        </div>

        <div class="adm-field">
          <label class="adm-label" for="price">{{t:admin.raffle_form.fields.price}} <span class="adm-req" aria-hidden="true">*</span></label>
          <div class="adm-input-group">
            <span class="adm-input-group__addon" aria-hidden="true">{{currency_symbol}}</span>
            <input class="adm-input is-num" type="text" name="price" id="price" value="{{price}}" inputmode="decimal" autocomplete="off" required
                   placeholder="0{{decimal_sep}}00" x-model="price"
                   x-mask:dynamic="$money($input, decimal, thousands)" {{price_locked}} {{inv_price}} aria-describedby="price-hint{{desc_price}}">
          </div>
          <p class="adm-hint" id="price-hint">
            <span x-show="!locked">{{t:admin.raffle_form.fields.price_hint}}</span>
            <span class="adm-lock" x-show="locked" x-cloak><i class="bi bi-lock-fill" aria-hidden="true"></i>{{t:admin.raffle_form.fields.price_locked}}</span>
          </p>
          {{err_price}}
        </div>
      </div>
    </section>

    <!-- 3. Sorteio -->
    <section class="adm-card adm-fsection" aria-labelledby="sec-draw">
      <header class="adm-fsection__head">
        <span class="adm-fsection__step" aria-hidden="true">3</span>
        <div>
          <h2 class="adm-fsection__title" id="sec-draw">{{t:admin.raffle_form.sections.draw}}</h2>
          <p class="adm-hint">{{t:admin.raffle_form.sections.draw_hint}}</p>
        </div>
      </header>

      <div class="adm-field adm-field--narrow">
        <label class="adm-label" for="date_sortition">{{t:admin.raffle_form.fields.date}}</label>
        <input class="adm-input" type="datetime-local" name="date_sortition" id="date_sortition" value="{{date_sortition}}" min="{{min_date}}"
               x-model="drawDate" {{inv_date_sortition}} aria-describedby="date-hint{{desc_date_sortition}}">
        <span class="adm-hint" id="date-hint" aria-live="polite" x-text="drawLabel || $t('form_date_empty')"></span>
        {{err_date_sortition}}
      </div>

      <div class="adm-field">
        <label class="adm-label" for="draw_rules">{{t:admin.raffle_form.fields.rules}}</label>
        <textarea class="adm-input" name="draw_rules" id="draw_rules" rows="5" {{inv_draw_rules}} aria-describedby="rules-hint{{desc_draw_rules}}">{{draw_rules}}</textarea>
        <span class="adm-hint" id="rules-hint">{{t:admin.raffle_form.fields.rules_hint}}</span>
        {{err_draw_rules}}
      </div>
    </section>

    <!-- 4. Modelo -->
    <section class="adm-card adm-fsection" aria-labelledby="sec-model">
      <header class="adm-fsection__head">
        <span class="adm-fsection__step" aria-hidden="true">4</span>
        <div>
          <h2 class="adm-fsection__title" id="sec-model">{{t:admin.raffle_form.sections.model}}</h2>
          <p class="adm-hint">{{t:admin.raffle_form.sections.model_hint}}</p>
        </div>
      </header>

      <div class="adm-field">
        <span class="adm-label" id="selection_mode-label">{{t:admin.raffle_form.model.label}}</span>
        <div class="adm-choices" role="radiogroup" aria-labelledby="selection_mode-label" aria-describedby="selection_mode-hint{{desc_selection_mode}}">
          <label class="adm-choice">
            <input class="adm-choice__input" type="radio" name="selection_mode" id="selection_mode_pick" value="pick" x-model="mode"
                   {{mode_pick_checked}} {{mode_locked}} {{inv_selection_mode}}>
            <span class="adm-choice__preview" aria-hidden="true">
              <span class="adm-minigrid">
                <span class="adm-minigrid__cell">01</span>
                <span class="adm-minigrid__cell is-picked">02</span>
                <span class="adm-minigrid__cell">03</span>
                <span class="adm-minigrid__cell is-paid">04</span>
                <span class="adm-minigrid__cell is-reserved">05</span>
                <span class="adm-minigrid__cell">06</span>
                <span class="adm-minigrid__cell">07</span>
                <span class="adm-minigrid__cell is-paid">08</span>
                <span class="adm-minigrid__cell is-picked">09</span>
                <span class="adm-minigrid__cell">10</span>
                <span class="adm-minigrid__cell is-reserved">11</span>
                <span class="adm-minigrid__cell">12</span>
              </span>
            </span>
            <span class="adm-choice__title">{{t:admin.raffle_form.model.pick}}</span>
            <span class="adm-choice__text">{{t:admin.raffle_form.model.pick_hint}}</span>
            <i class="bi bi-check-circle-fill adm-choice__check" aria-hidden="true"></i>
          </label>
          <label class="adm-choice">
            <input class="adm-choice__input" type="radio" name="selection_mode" id="selection_mode_random" value="random" x-model="mode"
                   {{mode_random_checked}} {{mode_locked}} {{inv_selection_mode}}>
            <span class="adm-choice__preview" aria-hidden="true">
              <span class="adm-choice__packs">
                <span class="adm-chip">+1</span>
                <span class="adm-chip is-active">+5</span>
                <span class="adm-chip">+10</span>
                <span class="adm-chip">+20</span>
              </span>
            </span>
            <span class="adm-choice__title">{{t:admin.raffle_form.model.random}}</span>
            <span class="adm-choice__text">{{t:admin.raffle_form.model.random_hint}}</span>
            <i class="bi bi-check-circle-fill adm-choice__check" aria-hidden="true"></i>
          </label>
        </div>
        <p class="adm-hint" id="selection_mode-hint">
          <span x-show="!modeLocked">{{t:admin.raffle_form.model.hint}}</span>
          <span class="adm-lock" x-show="modeLocked" x-cloak><i class="bi bi-lock-fill" aria-hidden="true"></i>{{t:admin.raffle_form.model.locked}}</span>
        </p>
        {{err_selection_mode}}
      </div>

      <div class="adm-field" x-show="mode === 'pick'">
        <input type="hidden" name="allow_random" value="0">
        <div class="adm-switch-row">
          <span class="adm-switch-row__text">
            <label class="adm-label" for="allow_random">{{t:admin.raffle_form.model.allow_random}}</label>
            <span class="adm-hint" id="allow_random-hint">{{t:admin.raffle_form.model.allow_random_hint}}</span>
          </span>
          <input class="adm-switch adm-switch--input" type="checkbox" role="switch" name="allow_random" id="allow_random" value="1"
                 x-model="allowRandom" {{allow_random_checked}} {{inv_allow_random}} aria-describedby="allow_random-hint{{desc_allow_random}}">
        </div>
        {{err_allow_random}}
      </div>

      <button type="button" class="adm-btn adm-btn--ghost adm-advanced-toggle" @click="advancedOpen = !advancedOpen"
              :aria-expanded="advancedOpen.toString()" aria-expanded="false" aria-controls="adm-advanced">
        <i class="bi bi-sliders" aria-hidden="true"></i>
        <span x-text="advancedOpen ? $t('form_advanced_hide') : $t('form_advanced_show')">{{t:admin.raffle_form.advanced.show}}</span>
        <i class="bi bi-chevron-down adm-advanced-toggle__chevron" :class="advancedOpen && 'is-open'" aria-hidden="true"></i>
      </button>
    </section>

    <!-- Configurações avançadas -->
    <div class="adm-advanced" id="adm-advanced" x-ref="advanced" x-show="advancedOpen" x-collapse x-cloak>
      <section class="adm-card adm-fsection" aria-labelledby="sec-limits">
        <header class="adm-fsection__head">
          <span class="adm-fsection__icon" aria-hidden="true"><i class="bi bi-stopwatch"></i></span>
          <div>
            <h2 class="adm-fsection__title" id="sec-limits">{{t:admin.raffle_form.advanced.limits}}</h2>
            <p class="adm-hint">{{t:admin.raffle_form.advanced.limits_hint}}</p>
          </div>
        </header>

        <div class="adm-fgrid">
          <div class="adm-field">
            <label class="adm-label" for="min_per_order">{{t:admin.raffle_form.advanced.min}}</label>
            <input class="adm-input is-num" type="number" name="min_per_order" id="min_per_order" value="{{min_per_order}}" min="1" step="1"
                   inputmode="numeric" x-model.number="min" @change="clampLimits()" :max="totalInt || null"
                   {{inv_min_per_order}} aria-describedby="min_per_order-hint{{desc_min_per_order}}">
            <span class="adm-hint" id="min_per_order-hint">{{t:admin.raffle_form.advanced.min_hint}}</span>
            {{err_min_per_order}}
          </div>

          <div class="adm-field">
            <label class="adm-label" for="max_per_order">{{t:admin.raffle_form.advanced.max}}</label>
            <input class="adm-input is-num" type="number" name="max_per_order" id="max_per_order" value="{{max_per_order}}" min="1" step="1"
                   inputmode="numeric" placeholder="{{t:admin.raffle_form.advanced.max_placeholder}}" x-model="max" @change="clampLimits()"
                   :min="minInt" :max="totalInt || null" {{inv_max_per_order}} aria-describedby="max_per_order-hint{{desc_max_per_order}}">
            <span class="adm-hint" id="max_per_order-hint" aria-live="polite"
                  x-text="totalInt ? $t('form_advanced_max_hint', { total: int(totalInt) }) : $t('form_advanced_max_hint_empty')">{{t:admin.raffle_form.advanced.max_hint}}</span>
            {{err_max_per_order}}
          </div>
        </div>

        <div class="adm-field adm-field--narrow">
          <label class="adm-label" for="reservation_minutes">{{t:admin.raffle_form.advanced.expiration}}</label>
          <select class="adm-input" name="reservation_minutes" id="reservation_minutes" {{inv_reservation_minutes}}
                  aria-describedby="reservation_minutes-hint{{desc_reservation_minutes}}">{{expiration_options}}</select>
          <span class="adm-hint" id="reservation_minutes-hint">{{t:admin.raffle_form.advanced.expiration_hint}}</span>
          {{err_reservation_minutes}}
        </div>
      </section>

      <section class="adm-card adm-fsection" aria-labelledby="sec-required">
        <header class="adm-fsection__head">
          <span class="adm-fsection__icon" aria-hidden="true"><i class="bi bi-person-badge"></i></span>
          <div>
            <h2 class="adm-fsection__title" id="sec-required">{{t:admin.raffle_form.advanced.required}}</h2>
            <p class="adm-hint">{{t:admin.raffle_form.advanced.required_hint}}</p>
          </div>
        </header>

        <p class="adm-notice adm-notice--pending" x-show="mercadoPago" x-cloak>
          <i class="bi bi-exclamation-triangle-fill" aria-hidden="true"></i>
          <span>{{t:admin.raffle_form.advanced.email_mercadopago}}</span>
        </p>

        <div class="adm-field">
          <input type="hidden" name="require_email" value="0">
          <div class="adm-switch-row">
            <span class="adm-switch-row__text">
              <label class="adm-label" for="require_email">{{t:admin.raffle_form.advanced.email}}</label>
              <span class="adm-hint" id="require_email-hint">{{t:admin.raffle_form.advanced.email_hint}}</span>
            </span>
            <input class="adm-switch adm-switch--input" type="checkbox" role="switch" name="require_email" id="require_email" value="1"
                   {{require_email_checked}} {{require_email_locked}} {{inv_require_email}} aria-describedby="require_email-hint{{desc_require_email}}">
          </div>
          {{err_require_email}}
        </div>
      </section>

      <section class="adm-card adm-fsection" aria-labelledby="sec-display">
        <header class="adm-fsection__head">
          <span class="adm-fsection__icon" aria-hidden="true"><i class="bi bi-eye"></i></span>
          <div>
            <h2 class="adm-fsection__title" id="sec-display">{{t:admin.raffle_form.advanced.display}}</h2>
            <p class="adm-hint">{{t:admin.raffle_form.advanced.display_hint}}</p>
          </div>
        </header>

        <div class="adm-toggle-list">
          <div class="adm-toggle-field">
            <input type="hidden" name="show_progress" value="0">
            <div class="adm-switch-row">
              <span class="adm-switch-row__text">
                <label class="adm-label" for="show_progress">{{t:admin.raffle_form.advanced.progress}}</label>
                <span class="adm-hint" id="show_progress-hint">{{t:admin.raffle_form.advanced.progress_hint}}</span>
              </span>
              <input class="adm-switch adm-switch--input" type="checkbox" role="switch" name="show_progress" id="show_progress" value="1"
                     {{show_progress_checked}} {{inv_show_progress}} aria-describedby="show_progress-hint{{desc_show_progress}}">
            </div>
            {{err_show_progress}}
          </div>
          <div class="adm-toggle-field">
            <input type="hidden" name="show_participants" value="0">
            <div class="adm-switch-row">
              <span class="adm-switch-row__text">
                <label class="adm-label" for="show_participants">{{t:admin.raffle_form.advanced.participants}}</label>
                <span class="adm-hint" id="show_participants-hint">{{t:admin.raffle_form.advanced.participants_hint}}</span>
              </span>
              <input class="adm-switch adm-switch--input" type="checkbox" role="switch" name="show_participants" id="show_participants" value="1"
                     {{show_participants_checked}} {{inv_show_participants}} aria-describedby="show_participants-hint{{desc_show_participants}}">
            </div>
            {{err_show_participants}}
          </div>
          <div class="adm-toggle-field">
            <input type="hidden" name="show_ranking" value="0">
            <div class="adm-switch-row">
              <span class="adm-switch-row__text">
                <label class="adm-label" for="show_ranking">{{t:admin.raffle_form.advanced.ranking}}</label>
                <span class="adm-hint" id="show_ranking-hint">{{t:admin.raffle_form.advanced.ranking_hint}}</span>
              </span>
              <input class="adm-switch adm-switch--input" type="checkbox" role="switch" name="show_ranking" id="show_ranking" value="1"
                     {{show_ranking_checked}} {{inv_show_ranking}} aria-describedby="show_ranking-hint{{desc_show_ranking}}">
            </div>
            {{err_show_ranking}}
          </div>
          <div class="adm-toggle-field">
            <input type="hidden" name="show_purchase_alerts" value="0">
            <div class="adm-switch-row">
              <span class="adm-switch-row__text">
                <label class="adm-label" for="show_purchase_alerts">{{t:admin.raffle_form.advanced.purchase_alerts}}</label>
                <span class="adm-hint" id="show_purchase_alerts-hint">{{t:admin.raffle_form.advanced.purchase_alerts_hint}}</span>
              </span>
              <input class="adm-switch adm-switch--input" type="checkbox" role="switch" name="show_purchase_alerts" id="show_purchase_alerts" value="1"
                     {{show_purchase_alerts_checked}} {{inv_show_purchase_alerts}} aria-describedby="show_purchase_alerts-hint{{desc_show_purchase_alerts}}">
            </div>
            {{err_show_purchase_alerts}}
          </div>
          <div class="adm-toggle-field">
            <input type="hidden" name="show_raised" value="0">
            <div class="adm-switch-row">
              <span class="adm-switch-row__text">
                <label class="adm-label" for="show_raised">{{t:admin.raffle_form.advanced.raised}}</label>
                <span class="adm-hint" id="show_raised-hint">{{t:admin.raffle_form.advanced.raised_hint}}</span>
              </span>
              <input class="adm-switch adm-switch--input" type="checkbox" role="switch" name="show_raised" id="show_raised" value="1"
                     {{show_raised_checked}} {{inv_show_raised}} aria-describedby="show_raised-hint{{desc_show_raised}}">
            </div>
            {{err_show_raised}}
          </div>
        </div>
      </section>
    </div>
  </div>

  <!-- Resumo ao vivo: lateral no desktop, colapsável no mobile -->
  <aside class="adm-rform__aside" aria-labelledby="adm-summary-title">
    <div class="adm-card adm-summary">
      <button type="button" class="adm-summary__toggle" @click="summaryOpen = !summaryOpen" :aria-expanded="summaryOpen" aria-controls="adm-summary-body">
        <span class="adm-summary__title" id="adm-summary-title">{{t:admin.raffle_form.summary.title}}</span>
        <span class="adm-summary__peek is-num" x-text="money(potential)"></span>
        <i class="bi bi-chevron-down" aria-hidden="true"></i>
      </button>
      <div class="adm-summary__body" id="adm-summary-body" :class="summaryOpen && 'is-open'">
        <div class="adm-summary__raffle">
          <div class="adm-summary__cover">
            <img x-show="coverUrl" :src="coverUrl" alt="" x-cloak>
            <i class="bi bi-gift" aria-hidden="true" x-show="!coverUrl"></i>
          </div>
          <div class="adm-summary__raffle-text">
            <p class="adm-summary__raffle-title" x-show="title.trim()" x-text="title" x-cloak></p>
            <p class="adm-summary__raffle-title is-empty" x-show="!title.trim()">{{t:admin.raffle_form.summary.untitled}}</p>
            <p class="adm-summary__formula is-num" x-text="$t('form_summary_formula', { count: int(totalInt), price: money(priceValue) })"></p>
          </div>
        </div>

        <div class="adm-summary__hero">
          <span class="adm-summary__hero-label">{{t:admin.raffle_form.summary.potential}}</span>
          <strong class="adm-summary__hero-value is-num" x-text="money(potential)"></strong>
        </div>

        <dl class="adm-summary__receipt" x-show="showFee">
          <div>
            <dt>{{t:admin.raffle_form.summary.fee}}</dt>
            <dd class="is-num" x-text="'− ' + money(releaseCost)"></dd>
          </div>
          <div class="adm-summary__net">
            <dt>{{t:admin.raffle_form.summary.net}}</dt>
            <dd class="is-num" x-text="money(potential - releaseCost)"></dd>
          </div>
        </dl>

        <dl class="adm-summary__list">
          <div>
            <dt><i class="bi bi-calendar-event" aria-hidden="true"></i>{{t:admin.raffle_form.summary.draw}}</dt>
            <dd>
              <span x-text="drawDateText || $t('form_date_empty')" :class="!drawDateText && 'is-muted'"></span>
              <span class="adm-summary__when" x-show="drawWhen" x-text="drawWhen" :class="drawPast && 'is-past'" x-cloak></span>
            </dd>
          </div>
          <div>
            <dt><i class="bi bi-shuffle" aria-hidden="true" x-show="mode === 'random'"></i><i class="bi bi-grid-3x3-gap" aria-hidden="true" x-show="mode !== 'random'" x-cloak></i>{{t:admin.raffle_form.summary.model}}</dt>
            <dd x-text="mode === 'random' ? $t('form_summary_model_random') : $t('form_summary_model_pick')"></dd>
          </div>
          <div x-show="limitLabel" x-cloak>
            <dt><i class="bi bi-sliders" aria-hidden="true"></i>{{t:admin.raffle_form.summary.limit}}</dt>
            <dd class="is-num" x-text="limitLabel"></dd>
          </div>
        </dl>

        <div class="adm-summary__note" x-show="showFee">
          <i class="bi bi-info-circle" aria-hidden="true"></i>
          <p>
            <span x-text="$t('form_summary_fee_hint', { fee: feeMoney(fee) })"></span>
            <span x-show="feeRulesHint" x-text="feeRulesHint"></span>
          </p>
        </div>
      </div>
    </div>
  </aside>

  <div class="adm-formbar">
    <a class="adm-btn adm-btn--ghost" href="{{cancel_url}}">{{t:admin.raffle_form.cancel}}</a>
    <button type="submit" class="adm-btn adm-btn--primary" :class="submitting && 'is-loading'" :disabled="submitting">
      <i class="bi bi-check2" aria-hidden="true"></i><span>{{submit_label}}</span>
    </button>
  </div>
</form>

<script type="application/json" id="adm-raffle-form-data">{{data}}</script>

<script src="/vendor/tinymce/tinymce/tinymce.min.js" referrerpolicy="origin"></script>
<script>
  (function () {
    if (!window.tinymce) return;
    var dark = document.documentElement.getAttribute('data-theme') === 'dark';
    var options = {
      height: 260,
      menubar: false,
      promotion: false,
      branding: false,
      skin: dark ? 'oxide-dark' : 'oxide',
      content_css: dark ? 'dark' : 'default',
      plugins: ['link', 'lists', 'autoresize'],
      toolbar: 'undo redo | bold italic | bullist numlist | link',
    };
    tinymce.init(Object.assign({ selector: 'textarea#description' }, options));
    tinymce.init(Object.assign({ selector: 'textarea#draw_rules' }, options));
  })();
</script>
