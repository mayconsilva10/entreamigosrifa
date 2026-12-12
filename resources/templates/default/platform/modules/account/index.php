{{header}}
<div class="adm-dash">
  <div class="adm-dash__main">
    <section class="adm-card adm-dash__section" aria-labelledby="adm-account-password-title">
      <header class="adm-section-head">
        <h2 class="adm-section-head__title" id="adm-account-password-title"><i class="bi bi-key" aria-hidden="true"></i>{{t:platform.account.password.title}}</h2>
      </header>
      <form method="post" action="{{password_action}}" class="adm-pform" x-data="{ show: false }">
        <input type="email" name="email" value="{{email}}" autocomplete="username" hidden>
        <div class="adm-field">
          <label class="adm-label" for="account-current">{{t:platform.account.password.current}}</label>
          <input :type="show ? 'text' : 'password'" type="password" class="adm-input" name="current_password" id="account-current" autocomplete="current-password" required>
        </div>
        <div class="adm-field">
          <label class="adm-label" for="account-new">{{t:platform.account.password.new}}</label>
          <input :type="show ? 'text' : 'password'" type="password" class="adm-input" name="password" id="account-new" autocomplete="new-password" minlength="10" required aria-describedby="account-new-hint">
          <span class="adm-hint" id="account-new-hint">{{t:platform.password_rule}}</span>
        </div>
        <div class="adm-field">
          <label class="adm-label" for="account-confirmation">{{t:platform.account.password.confirmation}}</label>
          <input :type="show ? 'text' : 'password'" type="password" class="adm-input" name="password_confirmation" id="account-confirmation" autocomplete="new-password" minlength="10" required>
        </div>
        <label class="adm-settings__check"><input type="checkbox" x-model="show"> {{t:platform.account.password.show}}</label>
        <p class="adm-hint">{{t:platform.account.password.hint}}</p>
        <button type="submit" class="adm-btn adm-btn--primary"><i class="bi bi-check2" aria-hidden="true"></i>{{t:platform.account.password.submit}}</button>
      </form>
    </section>

    <section class="adm-card adm-dash__section" aria-labelledby="adm-account-sessions-title">
      <header class="adm-section-head">
        <h2 class="adm-section-head__title" id="adm-account-sessions-title"><i class="bi bi-laptop" aria-hidden="true"></i>{{t:platform.account.sessions.title}}</h2>
      </header>
      <form method="post" action="{{sessions_action}}" class="adm-pform" x-data data-confirm-title="{{t:platform.account.sessions.confirm_title}}" data-confirm-text="{{t:platform.account.sessions.confirm_text}}" data-confirm-ok="{{t:platform.account.sessions.submit}}"
            @submit.prevent="if (await $store.confirm.ask({ title: $el.dataset.confirmTitle, message: $el.dataset.confirmText, confirmLabel: $el.dataset.confirmOk, danger: true })) $el.submit()">
        <p class="adm-hint">{{t:platform.account.sessions.hint}} {{idle}}</p>
        <div class="adm-field">
          <label class="adm-label" for="account-sessions-password">{{t:platform.account.password.current}}</label>
          <input type="password" class="adm-input" name="current_password" id="account-sessions-password" autocomplete="current-password" required>
        </div>
        <button type="submit" class="adm-btn adm-btn--danger"><i class="bi bi-box-arrow-right" aria-hidden="true"></i>{{t:platform.account.sessions.submit}}</button>
      </form>
    </section>
  </div>
  <aside class="adm-dash__aside" aria-label="{{t:platform.account.profile}}">
    <section class="adm-card adm-dash__section" aria-labelledby="adm-account-profile-title">
      <header class="adm-section-head">
        <h2 class="adm-section-head__title" id="adm-account-profile-title"><i class="bi bi-person-circle" aria-hidden="true"></i>{{t:platform.account.profile}}</h2>
      </header>
      <dl class="adm-dl">
        <div class="adm-dl__row"><dt>{{t:platform.account.fields.name}}</dt><dd>{{name}}</dd></div>
        <div class="adm-dl__row"><dt>{{t:platform.account.fields.email}}</dt><dd>{{email}}</dd></div>
        <div class="adm-dl__row"><dt>{{t:platform.account.fields.role}}</dt><dd>{{role}}</dd></div>
        <div class="adm-dl__row"><dt>{{t:platform.account.fields.last_login}}</dt><dd class="adm-num">{{last_login}} · {{last_ip}}</dd></div>
      </dl>
    </section>
  </aside>
</div>
