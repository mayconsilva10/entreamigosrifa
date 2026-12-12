  <footer class="st-footer">
    <div class="st-container st-footer__grid">
      <div>
        <a class="st-logo st-logo--light" href="{{URL}}/">
          <img src="/storage/images/system/logo-mark.png" alt="" width="36" height="36">
          <span>{{t:site.brand}} <small>{{t:site.brand_suffix}}</small></span>
        </a>
        <p class="st-footer__about">{{t:site.footer.about}}</p>
      </div>
      <nav aria-label="{{t:site.footer.product}}">
        <h3>{{t:site.footer.product}}</h3>
        <a href="{{home}}#builder">{{t:site.nav.create}}</a>
        <a href="{{home}}#how">{{t:site.nav.how}}</a>
        <a href="{{login_url}}">{{login_label}}</a>
      </nav>
      <nav aria-label="{{t:site.footer.legal}}">
        <h3>{{t:site.footer.legal}}</h3>
        <a href="{{URL}}/terms-of-service">{{t:site.footer.terms}}</a>
        <a href="{{URL}}/privacy-policy">{{t:site.footer.privacy}}</a>
      </nav>
      <nav aria-label="{{t:site.footer.help}}">
        <h3>{{t:site.footer.help}}</h3>
        <a href="{{URL}}/sortitionListAll">{{t:site.footer.find}}</a>
        <a href="{{home}}#faq">{{t:site.nav.faq}}</a>
        <a href="{{support_url}}" target="_blank" rel="noopener"><i class="bi bi-whatsapp" aria-hidden="true"></i> {{t:site.footer.support}}</a>
      </nav>
    </div>
    <p class="st-container st-footer__bottom">&copy; {{year}} Entre Amigos Rifa. {{t:site.footer.rights}}</p>
  </footer>
