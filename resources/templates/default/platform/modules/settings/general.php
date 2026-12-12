<form method="post" action="{{action}}" class="adm-pform">
  <div class="adm-field">
    <label class="adm-label" for="support_url">{{t:platform.settings.fields.support_url}}</label>
    <input class="adm-input" type="url" name="support_url" id="support_url" value="{{support_url}}" maxlength="500" placeholder="https://" aria-describedby="support_url-hint">
    <span class="adm-hint" id="support_url-hint">{{t:platform.settings.general.support_hint}} <span class="adm-num">{{support_default}}</span></span>
  </div>
  <div class="adm-field">
    <label class="adm-label" for="pix_reservation_minutes">{{t:platform.settings.fields.pix_reservation_minutes}}</label>
    <input class="adm-input adm-num" type="number" name="pix_reservation_minutes" id="pix_reservation_minutes" value="{{pix_reservation_minutes}}"
           min="{{pix_min}}" max="{{pix_max}}" step="1" inputmode="numeric" required aria-describedby="pix_reservation_minutes-hint">
    <span class="adm-hint" id="pix_reservation_minutes-hint">{{t:platform.settings.general.pix_hint}}</span>
  </div>
  <button type="submit" class="adm-btn adm-btn--primary"><i class="bi bi-check2" aria-hidden="true"></i>{{t:platform.settings.general.submit}}</button>
</form>
