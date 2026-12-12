<form method="post" action="{{action}}" class="adm-pform">
  <p class="adm-hint">{{t:platform.settings.notice.hint}} {{status}}</p>
  <input type="hidden" name="notice_enabled" value="0">
  <label class="adm-settings__check" for="notice_enabled">
    <input class="adm-check" type="checkbox" name="notice_enabled" id="notice_enabled" value="1"{{checked}}>
    <span>{{t:platform.settings.fields.notice_enabled}}</span>
  </label>
  <div class="adm-field">
    <label class="adm-label" for="notice_type">{{t:platform.settings.fields.notice_type}}</label>
    <select class="adm-input form-select" name="notice_type" id="notice_type">{{types}}</select>
  </div>
  <div class="adm-field">
    <label class="adm-label" for="notice_text">{{t:platform.settings.fields.notice_text}}</label>
    <textarea class="adm-input" name="notice_text" id="notice_text" rows="3" maxlength="{{notice_max}}" placeholder="{{t:platform.settings.notice.placeholder}}" aria-describedby="notice_text-hint">{{notice_text}}</textarea>
    <span class="adm-hint" id="notice_text-hint">{{t:platform.settings.notice.text_hint}}</span>
  </div>
  <button type="submit" class="adm-btn adm-btn--primary"><i class="bi bi-check2" aria-hidden="true"></i>{{t:platform.settings.notice.submit}}</button>
</form>
