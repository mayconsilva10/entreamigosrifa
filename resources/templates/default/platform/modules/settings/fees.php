<script type="application/json" id="adm-platform-fees-data">{{rule_json}}</script>
<form method="post" action="{{action}}" x-data="platformFees" class="adm-pform" novalidate>
  <p class="adm-hint">{{t:platform.settings.fees.hint}}</p>
  <div class="adm-settings__grid">
    <div class="adm-field">
      <label class="adm-label" for="price_per_number">{{t:platform.settings.fields.price_per_number}} ({{fee_currency}})</label>
      <input class="adm-input adm-num" type="number" name="price_per_number" id="price_per_number" value="{{price_per_number}}" x-model="fee"
             min="0" max="{{price_max}}" step="0.0001" inputmode="decimal" required aria-describedby="price_per_number-hint">
      <span class="adm-hint" id="price_per_number-hint">{{t:platform.settings.fees.price_hint}}</span>
    </div>
    <div class="adm-field">
      <label class="adm-label" for="release_fee_minimum">{{t:platform.settings.fields.release_fee_minimum}} ({{fee_currency}})</label>
      <input class="adm-input adm-num" type="number" name="release_fee_minimum" id="release_fee_minimum" value="{{release_fee_minimum}}" x-model="feeMinimum"
             min="0" max="{{minimum_max}}" step="0.01" inputmode="decimal" required aria-describedby="release_fee_minimum-hint">
      <span class="adm-hint" id="release_fee_minimum-hint">{{t:platform.settings.fees.minimum_hint}}</span>
    </div>
    <div class="adm-field">
      <label class="adm-label" for="release_fee_cap_percent">{{t:platform.settings.fields.release_fee_cap_percent}} (%)</label>
      <input class="adm-input adm-num" type="number" name="release_fee_cap_percent" id="release_fee_cap_percent" value="{{release_fee_cap_percent}}" x-model="feeCapPercent"
             min="0" max="100" step="0.01" inputmode="decimal" required aria-describedby="release_fee_cap_percent-hint">
      <span class="adm-hint" id="release_fee_cap_percent-hint">{{t:platform.settings.fees.cap_hint}}</span>
    </div>
  </div>

  <section class="adm-pform__section" aria-labelledby="adm-settings-simulator-title" aria-describedby="adm-settings-simulator-hint">
    <div class="adm-pform__head">
      <h3 class="adm-pform__title" id="adm-settings-simulator-title"><i class="bi bi-sliders" aria-hidden="true"></i> {{t:platform.settings.simulator.title}}</h3>
      <p class="adm-hint" id="adm-settings-simulator-hint">{{t:platform.settings.simulator.hint}}</p>
    </div>
    <div class="adm-settings__grid">
      <div class="adm-field">
        <label class="adm-label" for="sim-numbers">{{t:platform.settings.simulator.numbers}}</label>
        <input class="adm-input adm-num" type="number" id="sim-numbers" value="{{sim_numbers}}" x-model="numbers" min="1" max="100000" step="1" inputmode="numeric">
      </div>
      <div class="adm-field">
        <label class="adm-label" for="sim-price">{{t:platform.settings.simulator.price}}</label>
        <input class="adm-input adm-num" type="number" id="sim-price" value="{{sim_price}}" x-model="numberPrice" min="0" step="0.01" inputmode="decimal">
      </div>
      <div class="adm-field">
        <label class="adm-label" for="sim-currency">{{t:platform.settings.simulator.currency}}</label>
        <select class="adm-input form-select" id="sim-currency" x-model="currency">{{currencies}}</select>
      </div>
    </div>
    <div class="adm-settings__result" aria-live="polite">
      <span>{{t:platform.settings.simulator.result}}</span>
      <strong class="adm-settings__amount adm-num" x-text="resultLabel">{{sim_result}}</strong>
      <span class="adm-hint" x-show="applied === 'minimum'" x-cloak>{{t:platform.settings.simulator.applied_minimum}}</span>
      <span class="adm-hint" x-show="applied === 'cap'" x-cloak>{{t:platform.settings.simulator.applied_cap}}</span>
      <span class="adm-hint" x-show="applied === 'base'">{{t:platform.settings.simulator.applied_base}}</span>
      <span class="adm-hint" x-show="currency !== '{{fee_currency}}' && rule.feeCapPercent > 0" x-cloak>{{t:platform.settings.simulator.no_cap_currency}}</span>
    </div>
  </section>

  <div class="adm-pform__section adm-pform__footer">
    <div class="adm-notice adm-notice--pending" role="note">
      <i class="bi bi-info-circle-fill" aria-hidden="true"></i>
      <div class="adm-notice__message">{{t:platform.settings.fees.effect}}</div>
    </div>
    <button type="submit" class="adm-btn adm-btn--primary"><i class="bi bi-check2" aria-hidden="true"></i>{{t:platform.settings.fees.submit}}</button>
  </div>
</form>
