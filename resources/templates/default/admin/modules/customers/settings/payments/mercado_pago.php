<section class="adm-card adm-fsection" aria-labelledby="sec-mp">
  <header class="adm-fsection__head">
    <span class="adm-fsection__icon" aria-hidden="true"><i class="bi bi-credit-card"></i></span>
    <div>
      <h2 class="adm-fsection__title" id="sec-mp">{{t:admin.settings.mp.title}}</h2>
      <p class="adm-hint">{{t:admin.settings.mp.subtitle}}</p>
    </div>
    <div class="adm-fsection__aside">{{token_state}}</div>
  </header>
  {{connect}}
  {{token_form}}
</section>
