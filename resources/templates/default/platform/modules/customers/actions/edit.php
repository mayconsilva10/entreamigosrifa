<details class="adm-action">
  <summary class="adm-action__summary"><i class="bi bi-pencil-square" aria-hidden="true"></i>{{t:platform.customers.edit.title}}</summary>
  <form class="adm-action__form" method="post" action="{{action}}">
    <div class="adm-field">
      <label class="adm-label" for="customer-name">{{t:platform.customers.edit.name}}</label>
      <input type="text" name="name" id="customer-name" class="adm-input" value="{{name}}" maxlength="255" required>
    </div>
    <div class="adm-field">
      <label class="adm-label" for="customer-email">{{t:platform.customers.edit.email}}</label>
      <input type="email" name="email" id="customer-email" class="adm-input" value="{{email}}" maxlength="255" autocomplete="off">
    </div>
    <div class="adm-field">
      <label class="adm-label" for="customer-phone">{{t:platform.customers.edit.phone}}</label>
      <input type="tel" name="phone" id="customer-phone" class="adm-input" value="{{phone}}" maxlength="20" inputmode="tel" autocomplete="off">
    </div>
    <button type="submit" class="adm-btn adm-btn--primary adm-btn--sm"><i class="bi bi-check-lg" aria-hidden="true"></i>{{t:platform.customers.edit.submit}}</button>
  </form>
</details>
