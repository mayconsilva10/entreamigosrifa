<form class="adm-checkout__document" method="post" action="{{action}}" x-data="{ busy: false }" @submit="busy = true">
  <p class="adm-hint">{{intro}}</p>
  <label class="adm-label" for="checkout-payer-document">{{t:admin.checkout.document.label}}</label>
  <div class="adm-input-group">
    <input class="adm-input is-mono" type="text" name="document" id="checkout-payer-document" inputmode="numeric" maxlength="18" autocomplete="off" spellcheck="false" required>
    <button type="submit" class="adm-btn adm-btn--primary" :disabled="busy" :aria-busy="busy"><i class="bi bi-qr-code" aria-hidden="true"></i>{{t:admin.checkout.document.submit}}</button>
  </div>
</form>
