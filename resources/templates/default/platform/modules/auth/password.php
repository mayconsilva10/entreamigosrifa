<div class="adm-auth">
  <aside class="adm-auth__brand" aria-labelledby="adm-auth-brand">
    <span class="adm-auth__logo" id="adm-auth-brand">
      <span class="adm-logo adm-auth__mark" aria-hidden="true"><img class="adm-logo__img" src="/storage/images/system/logo-mark.png" alt="" width="128" height="128"></span>
      <span>{{t:admin.brand}} <small>{{t:platform.brand}}</small></span>
    </span>
    <div class="adm-auth__pitch">
      <h2 class="adm-auth__headline">{{t:platform.auth.headline}}</h2>
      <ul class="adm-auth__points">
        <li><i class="bi bi-shield-lock" aria-hidden="true"></i>{{t:platform.auth.point1}}</li>
        <li><i class="bi bi-shield-check" aria-hidden="true"></i>{{t:platform.auth.point2}}</li>
      </ul>
    </div>
    <p class="adm-auth__foot">{{t:admin.shell.footer}}</p>
  </aside>

  <main class="adm-auth__main" id="adm-main">
    <div class="adm-auth__top">{{LOCALE_SWITCHER}}</div>
    <div class="adm-auth__panel">
      <span class="adm-auth__icon" aria-hidden="true"><i class="bi bi-key"></i></span>
      <h1 class="adm-auth__title">{{t:platform.password_setup.title}}</h1>
      <p class="adm-hint adm-auth__subtitle">{{t:platform.password_setup.subtitle}}</p>

      {{status}}

      <form class="adm-auth__form" method="post" action="{{action}}" x-data="{ show: false }">
        <input type="hidden" name="token" value="{{token}}">
        <div class="adm-field">
          <label class="adm-label" for="platform-setup-email">{{t:platform.auth.email}}</label>
          <input type="email" name="email" id="platform-setup-email" class="adm-input" value="{{email}}" autocomplete="username" readonly>
        </div>
        <div class="adm-field">
          <label class="adm-label" for="platform-setup-password">{{t:platform.password_setup.password}}</label>
          <div class="adm-input-group">
            <input :type="show ? 'text' : 'password'" type="password" name="password" id="platform-setup-password" class="adm-input" autocomplete="new-password" minlength="10" required autofocus aria-describedby="platform-setup-hint">
            <button type="button" class="adm-btn adm-btn--secondary" @click="show = !show" :aria-pressed="show.toString()" aria-label="{{t:admin.auth.fields.show_password}}">
              <i class="bi" :class="show ? 'bi-eye-slash' : 'bi-eye'" aria-hidden="true"></i>
            </button>
          </div>
          <span class="adm-hint" id="platform-setup-hint">{{t:platform.password_rule}}</span>
        </div>
        <div class="adm-field">
          <label class="adm-label" for="platform-setup-confirmation">{{t:platform.password_setup.confirmation}}</label>
          <input :type="show ? 'text' : 'password'" type="password" name="password_confirmation" id="platform-setup-confirmation" class="adm-input" autocomplete="new-password" minlength="10" required>
        </div>
        <button type="submit" class="adm-btn adm-btn--primary adm-auth__submit"><span>{{t:platform.password_setup.submit}}</span><i class="bi bi-arrow-right" aria-hidden="true"></i></button>
      </form>
    </div>
  </main>
</div>
