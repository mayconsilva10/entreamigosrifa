<details class="adm-checkout__coupon-box">
  <summary class="adm-checkout__coupon-toggle"><i class="bi bi-tag" aria-hidden="true"></i>{{t:admin.checkout.coupon.label}}<i class="bi bi-chevron-down adm-checkout__coupon-chevron" aria-hidden="true"></i></summary>
  <form class="adm-checkout__coupon" method="post" action="{{action}}" x-data="{ busy: false }" @submit="busy = true">
    <label class="adm-sr-only" for="checkout-coupon">{{t:admin.checkout.coupon.label}}</label>
    <div class="adm-input-group">
      <input class="adm-input" type="text" name="code" id="checkout-coupon" maxlength="40" autocomplete="off" autocapitalize="characters" spellcheck="false" required>
      <button type="submit" class="adm-btn adm-btn--secondary" :disabled="busy" :aria-busy="busy"><i class="bi bi-tag" aria-hidden="true"></i>{{t:admin.checkout.coupon.apply}}</button>
    </div>
  </form>
</details>
