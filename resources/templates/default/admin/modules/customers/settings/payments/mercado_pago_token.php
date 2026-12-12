<form class="adm-gw-key" action="/admin/customer/mercadopago/token" method="post" x-data="{ show: false }">
  <ol class="adm-mp-steps">
    <li>{{t:admin.settings.mp.steps.open}} <a href="https://www.mercadopago.com.br/developers/panel/app" target="_blank" rel="noopener noreferrer">{{t:admin.settings.mp.steps.open_link}} <i class="bi bi-box-arrow-up-right" aria-hidden="true"></i></a></li>
    <li>{{t:admin.settings.mp.steps.copy}}</li>
    <li>{{t:admin.settings.mp.steps.paste}}</li>
  </ol>
  <div class="adm-field">
    <label class="adm-label" for="mp_access_token">{{t:admin.settings.mp.access_token}}</label>
    <div class="adm-input-group">
      <input class="adm-input is-mono" :type="show ? 'text' : 'password'" type="password" name="access_token" id="mp_access_token" value=""
             required maxlength="500" autocomplete="off" spellcheck="false" placeholder="APP_USR-…" aria-describedby="mp_token_hint">
      <button type="button" class="adm-input-group__btn" @click="show = !show" :aria-pressed="show" :aria-label="show ? $t('password_hide') : $t('password_show')" :title="show ? $t('password_hide') : $t('password_show')">
        <i class="bi" :class="show ? 'bi-eye-slash' : 'bi-eye'" aria-hidden="true"></i>
      </button>
    </div>
    <span class="adm-hint" id="mp_token_hint">{{t:admin.settings.mp.token_hint}}</span>
  </div>
  <div class="adm-formbar adm-gw-key__bar">
    <button type="submit" class="adm-btn adm-btn--primary"><i class="bi bi-key" aria-hidden="true"></i><span>{{submit}}</span></button>
  </div>
</form>
