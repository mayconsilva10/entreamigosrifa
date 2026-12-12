{{header}}
{{flash}}

<div class="adm-winners" x-data="winners">
  <script type="application/json" id="adm-winners-data">{{data}}</script>

  <section class="adm-card adm-fsection adm-winners__draw" aria-labelledby="adm-draw-title">
    <header class="adm-fsection__head">
      <span class="adm-fsection__icon" aria-hidden="true"><i class="bi bi-trophy"></i></span>
      <div>
        <h2 class="adm-fsection__title" id="adm-draw-title">{{t:admin.winners.draw.title}} <span class="adm-winners__next">{{next_position}}</span></h2>
        <p class="adm-hint">{{t:admin.winners.draw.subtitle}}</p>
      </div>
    </header>

    <form class="adm-winners__form" method="post" action="{{add_url}}" x-ref="form" @submit="submit($event)">
      <div class="adm-winners__fields">
        <div class="adm-field">
          <label class="adm-label" for="adm-winner-number">{{t:admin.winners.number.title}}</label>
          <input type="number" class="adm-input adm-num adm-winners__number" id="adm-winner-number" name="number" min="1" max="{{total}}" inputmode="numeric" required
                 placeholder="{{t:admin.winners.number.placeholder}}" aria-describedby="adm-winner-number-hint" x-model.number="number" x-ref="number" @input="lookup()">
          <p class="adm-hint" id="adm-winner-number-hint">{{number_hint}}</p>
        </div>
        <div class="adm-field">
          <label class="adm-label" for="adm-winner-prize">{{t:admin.winners.prize.label}}</label>
          <input type="text" class="adm-input" id="adm-winner-prize" name="prize" maxlength="120" autocomplete="off"
                 placeholder="{{t:admin.winners.prize.placeholder}}" aria-describedby="adm-winner-prize-hint">
          <p class="adm-hint" id="adm-winner-prize-hint">{{t:admin.winners.prize.hint}}</p>
        </div>
      </div>

      <div class="adm-winners__result" aria-live="polite">
        <p class="adm-hint adm-winners__waiting" x-show="!preview && !error && !loading">{{t:admin.winners.preview.waiting}}</p>
        <p class="adm-hint adm-winners__waiting" x-show="loading" x-cloak><i class="bi bi-hourglass-split" aria-hidden="true"></i> {{t:admin.winners.preview.loading}}</p>

        <template x-if="preview && preview.state === 'buyer'">
          <div class="adm-winner adm-winner--preview">
            <span class="adm-winner__num adm-num" x-text="preview.label"></span>
            <div class="adm-winner__body">
              <span class="adm-badge" :class="'adm-badge--' + preview.status"><i class="bi" :class="preview.status === 'paid' ? 'bi-check-circle-fill' : 'bi-hourglass-split'" aria-hidden="true"></i><span x-text="preview.status_label"></span></span>
              <strong class="adm-winner__name" x-text="preview.name"></strong>
              <p class="adm-winner__meta" x-show="preview.phone"><span><i class="bi bi-telephone" aria-hidden="true"></i><span x-text="preview.phone"></span></span></p>
            </div>
          </div>
        </template>
        <template x-if="preview && preview.state === 'none'">
          <div class="adm-winner adm-winner--preview adm-winner--empty">
            <span class="adm-winner__num adm-num" x-text="preview.label"></span>
            <div class="adm-winner__body">
              <span class="adm-badge adm-badge--available"><i class="bi bi-circle" aria-hidden="true"></i>{{t:admin.winners.no_buyer}}</span>
            </div>
          </div>
        </template>
        <p class="adm-hint adm-winners__note" x-show="preview && preview.message" x-text="preview && preview.message"></p>
        <p class="adm-field__error" role="alert" x-show="error" x-cloak><i class="bi bi-exclamation-circle" aria-hidden="true"></i><span x-text="error"></span></p>
      </div>

      <div class="adm-winners__confirm">
        <button type="submit" class="adm-btn adm-btn--primary" :class="submitting && 'is-loading'" :disabled="!!error">
          <i class="bi bi-trophy" aria-hidden="true"></i>{{t:admin.winners.confirm.button}}
        </button>
      </div>
    </form>

    <details class="adm-winners__lottery">
      <summary>
        <i class="bi bi-chevron-right adm-winners__chevron" aria-hidden="true"></i>
        <span>{{t:admin.winners.lottery.title}}</span>
        <span class="adm-hint">{{t:admin.winners.lottery.contest}} <span class="adm-num">{{lottery_contest}}</span> · <span class="adm-num">{{lottery_date}}</span></span>
      </summary>
      <p class="adm-hint">{{t:admin.winners.lottery.help}}</p>
      {{prizes}}
      <p class="adm-lottery__source">
        <a href="https://loterias.caixa.gov.br/Paginas/Federal.aspx" target="_blank" rel="noopener">{{t:admin.dashboard.lottery.source}}<i class="bi bi-box-arrow-up-right" aria-hidden="true"></i></a>
      </p>
    </details>
  </section>

  <section class="adm-card adm-winners__registered" aria-labelledby="adm-winners-title">
    <header class="adm-section-head">
      <h2 class="adm-section-head__title" id="adm-winners-title"><i class="bi bi-trophy" aria-hidden="true"></i>{{t:admin.winners.list.title}}</h2>
      <span class="adm-chip__count">{{count}}</span>
    </header>
    {{winner_list}}
    {{finish}}
  </section>
</div>
