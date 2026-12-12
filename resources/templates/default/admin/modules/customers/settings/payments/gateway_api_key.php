<form class="adm-gw-key" action="/admin/customer/gateways/{{key}}/key" method="post" x-data="{ show: false }">
  <div class="adm-field">
    <label class="adm-label" for="api_key_{{key}}">{{t:admin.settings.gateways.api_key}}</label>
    <div class="adm-input-group">
      <input class="adm-input is-mono" :type="show ? 'text' : 'password'" type="password" name="api_key" id="api_key_{{key}}" value=""
             required maxlength="500" autocomplete="off" spellcheck="false" aria-describedby="api_key_hint_{{key}}">
      <button type="button" class="adm-input-group__btn" @click="show = !show" :aria-pressed="show" :aria-label="show ? $t('password_hide') : $t('password_show')" :title="show ? $t('password_hide') : $t('password_show')">
        <i class="bi" :class="show ? 'bi-eye-slash' : 'bi-eye'" aria-hidden="true"></i>
      </button>
    </div>
    <span class="adm-hint" id="api_key_hint_{{key}}">{{hint}}</span>
  </div>
  <div class="adm-formbar adm-gw-key__bar">
    <button type="submit" class="adm-btn adm-btn--primary"><i class="bi bi-key" aria-hidden="true"></i><span>{{submit}}</span></button>
  </div>
</form>
