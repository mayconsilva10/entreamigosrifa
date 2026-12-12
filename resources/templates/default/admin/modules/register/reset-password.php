<div class="adm-auth">
  {{brand}}

  <main class="adm-auth__main" id="adm-main">
    <div class="adm-auth__top">{{LOCALE_SWITCHER}}</div>
    <div class="adm-auth__panel">
      <span class="adm-auth__icon" aria-hidden="true"><i class="bi bi-key"></i></span>
      <h1 class="adm-auth__title">{{t:admin.password_reset.title}}</h1>
      <p class="adm-hint adm-auth__subtitle">{{t:admin.password_reset.subtitle}}</p>

      {{status}}

      <form class="adm-auth__form" method="post" action="{{action}}" data-adm-submit>
        <input type="hidden" name="token" value="{{token}}">
        <div class="adm-field">
          <label class="adm-label" for="reset-email">{{t:admin.auth.fields.email}}</label>
          <input type="email" name="email" id="reset-email" class="adm-input" value="{{email}}" autocomplete="email" required>
        </div>
        <div class="adm-field">
          <label class="adm-label" for="reset-password">{{t:admin.password_reset.password}}</label>
          <input type="password" name="password" id="reset-password" class="adm-input" autocomplete="new-password" minlength="{{min}}" required autofocus>
        </div>
        <div class="adm-field">
          <label class="adm-label" for="reset-password-confirmation">{{t:admin.auth.fields.confirm_password}}</label>
          <input type="password" name="password_confirmation" id="reset-password-confirmation" class="adm-input" autocomplete="new-password" minlength="{{min}}" required>
        </div>
        <button type="submit" class="adm-btn adm-btn--primary adm-auth__submit"><span>{{t:admin.password_reset.submit}}</span><i class="bi bi-arrow-right" aria-hidden="true"></i></button>
      </form>
      <p class="adm-auth__back"><a class="adm-auth__link" href="{{URL}}/admin/login"><i class="bi bi-arrow-left" aria-hidden="true"></i>{{t:admin.auth.recovery.back}}</a></p>
    </div>
  </main>
</div>
