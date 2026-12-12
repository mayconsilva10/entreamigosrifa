  <!-- ===== Cabeçalho ===== -->
  <header class="st-header" :class="scrolled && 'is-scrolled'">
    <div class="st-container st-header__inner">
      <a class="st-logo" href="{{URL}}/">
        <img src="/storage/images/system/logo-mark.png" alt="" width="36" height="36">
        <span>{{t:site.brand}} <small>{{t:site.brand_suffix}}</small></span>
      </a>

      <nav class="st-nav" :class="menuOpen && 'is-open'" id="st-nav" aria-label="{{t:site.nav.label}}" @keydown.escape="menuOpen = false">
        <a href="{{home}}#how" @click="menuOpen = false">{{t:site.nav.how}}</a>
        <a href="{{home}}#builder" @click="menuOpen = false">{{t:site.nav.builder}}</a>
        <a href="{{home}}#tips" @click="menuOpen = false">{{t:site.nav.tips}}</a>
        <a href="{{home}}#pricing" @click="menuOpen = false">{{t:site.nav.pricing}}</a>
        <a href="{{home}}#faq" @click="menuOpen = false">{{t:site.nav.faq}}</a>
        <a class="st-nav__login" href="{{login_url}}">{{login_label}}</a>
      </nav>

      <div class="st-header__actions">
        {{LOCALE_SWITCHER}}
        <a class="st-btn st-btn--primary st-btn--sm st-header__cta" href="{{home}}#builder">{{t:site.nav.create}}</a>
        <button type="button" class="st-burger" @click="menuOpen = !menuOpen" :aria-expanded="menuOpen.toString()" aria-controls="st-nav"
                :aria-label="$t(menuOpen ? 'menu_close' : 'menu_open')">
          <i class="bi" :class="menuOpen ? 'bi-x-lg' : 'bi-list'" aria-hidden="true"></i>
        </button>
      </div>
    </div>
  </header>
