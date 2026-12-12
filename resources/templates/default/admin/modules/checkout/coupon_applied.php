<form class="adm-checkout__coupon adm-checkout__coupon--applied" method="post" action="{{action}}">
  <p class="adm-checkout__coupon-tag"><i class="bi bi-tag-fill" aria-hidden="true"></i><span class="adm-tag">{{code}}</span> {{discount}}</p>
  <button type="submit" class="adm-btn adm-btn--ghost adm-btn--sm"><i class="bi bi-x-lg" aria-hidden="true"></i>{{t:admin.checkout.coupon.remove}}</button>
  {{notice}}
</form>
