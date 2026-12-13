<form class="adm-gw-key" action="/admin/customer/gateways/{{key}}/webhook-secret" method="post" x-data="{ show: false }">
  <p class="adm-hint">{{intro}}</p>
  <div class="adm-field">
    <label class="adm-label" for="webhook_url_{{key}}">{{t:admin.settings.gateways.webhook_url}}</label>
    <input class="adm-input is-mono" type="text" id="webhook_url_{{key}}" value="{{url}}" readonly spellcheck="false">
    <span class="adm-hint">{{t:admin.settings.gateways.webhook_events}} {{events}}</span>
  </div>
  <div class="adm-field">
    <label class="adm-label" for="webhook_secret_{{key}}">{{t:admin.settings.gateways.webhook_secret}} {{state}}</label>
    <div class="adm-input-group">
      <input class="adm-input is-mono" :type="show ? 'text' : 'password'" type="password" name="webhook_secret" id="webhook_secret_{{key}}" value=""
             required maxlength="255" autocomplete="off" spellcheck="false" placeholder="whsec_…" aria-describedby="webhook_secret_hint_{{key}}">
      <button type="button" class="adm-input-group__btn" @click="show = !show" :aria-pressed="show" :aria-label="show ? $t('password_hide') : $t('password_show')" :title="show ? $t('password_hide') : $t('password_show')">
        <i class="bi" :class="show ? 'bi-eye-slash' : 'bi-eye'" aria-hidden="true"></i>
      </button>
    </div>
    <span class="adm-hint" id="webhook_secret_hint_{{key}}">{{t:admin.settings.gateways.webhook_secret_hint}}</span>
  </div>
  <div class="adm-formbar adm-gw-key__bar">
    <button type="submit" class="adm-btn adm-btn--primary"><i class="bi bi-key" aria-hidden="true"></i><span>{{t:admin.settings.gateways.webhook_secret_save}}</span></button>
  </div>
</form>
