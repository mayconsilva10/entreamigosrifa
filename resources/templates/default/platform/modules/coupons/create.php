<section class="adm-card adm-dash__section" aria-labelledby="adm-coupons-create-title">
  <header class="adm-section-head">
    <h2 class="adm-section-head__title" id="adm-coupons-create-title"><i class="bi bi-plus-circle" aria-hidden="true"></i>{{t:platform.coupons.create.title}}</h2>
  </header>
  <form method="post" action="{{action}}" class="adm-pform" x-data="{ busy: false, type: '{{type}}' }" @submit="busy = true">
    <p class="adm-hint">{{t:platform.coupons.create.hint}}</p>
    <div class="adm-field">
      <label class="adm-label" for="coupon-code">{{t:platform.coupons.create.code}}</label>
      <input class="adm-input adm-num" type="text" name="code" id="coupon-code" value="{{code}}" minlength="3" maxlength="40" pattern="[A-Za-z0-9_\-]{3,40}" autocomplete="off" autocapitalize="characters" spellcheck="false" required aria-describedby="coupon-code-hint">
      <span class="adm-hint" id="coupon-code-hint">{{t:platform.coupons.create.code_hint}}</span>
    </div>
    <div class="adm-field">
      <label class="adm-label" for="coupon-type">{{t:platform.coupons.create.type}}</label>
      <select class="adm-input adm-select" name="discount_type" id="coupon-type" x-model="type" required>
        <option value="percent">{{t:platform.coupons.types.percent}}</option>
        <option value="fixed">{{t:platform.coupons.types.fixed}}</option>
      </select>
    </div>
    <div class="adm-field">
      <label class="adm-label" for="coupon-value">{{t:platform.coupons.create.value}}</label>
      <div class="adm-input-group">
        <span class="adm-input-group__addon" x-text="type === 'percent' ? '%' : 'R$'" aria-hidden="true">%</span>
        <input class="adm-input adm-num" type="number" name="discount_value" id="coupon-value" value="{{discount_value}}" min="0.01" step="0.01" :max="type === 'percent' ? 100 : {{fixed_max}}" inputmode="decimal" required aria-describedby="coupon-value-hint">
      </div>
      <span class="adm-hint" id="coupon-value-hint" x-text="type === 'percent' ? $el.dataset.percent : $el.dataset.fixed" data-percent="{{t:platform.coupons.create.value_percent_hint}}" data-fixed="{{t:platform.coupons.create.value_fixed_hint}}">{{t:platform.coupons.create.value_percent_hint}}</span>
    </div>
    <div class="adm-field">
      <label class="adm-label" for="coupon-max-uses">{{t:platform.coupons.create.max_uses}}</label>
      <input class="adm-input adm-num" type="number" name="max_uses" id="coupon-max-uses" value="{{max_uses}}" min="1" max="{{max_uses_max}}" step="1" inputmode="numeric" aria-describedby="coupon-max-uses-hint">
      <span class="adm-hint" id="coupon-max-uses-hint">{{t:platform.coupons.create.max_uses_hint}}</span>
    </div>
    <div class="adm-field">
      <label class="adm-label" for="coupon-expires">{{t:platform.coupons.create.expires_at}}</label>
      <input class="adm-input adm-num" type="date" name="expires_at" id="coupon-expires" value="{{expires_at}}" min="{{min_date}}" aria-describedby="coupon-expires-hint">
      <span class="adm-hint" id="coupon-expires-hint">{{t:platform.coupons.create.expires_hint}}</span>
    </div>
    <div class="adm-field">
      <label class="adm-label" for="coupon-note">{{t:platform.coupons.create.note}}</label>
      <input class="adm-input" type="text" name="note" id="coupon-note" value="{{note}}" maxlength="{{note_max}}" autocomplete="off">
    </div>
    <button type="submit" class="adm-btn adm-btn--primary" :disabled="busy" :aria-busy="busy"><i class="bi bi-tag" aria-hidden="true"></i>{{t:platform.coupons.create.submit}}</button>
  </form>
</section>
