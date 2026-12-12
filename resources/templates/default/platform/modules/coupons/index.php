{{header}}
<div class="adm-dash">
  <div class="adm-dash__main">
    <section class="adm-card adm-dash__section" aria-labelledby="adm-coupons-title">
      <header class="adm-section-head">
        <h2 class="adm-section-head__title" id="adm-coupons-title"><i class="bi bi-tag" aria-hidden="true"></i>{{t:platform.coupons.list}}</h2>
        {{count}}
      </header>
      <p class="adm-hint">{{t:platform.coupons.rule_hint}}</p>
      <table class="adm-table adm-table--stack">
        <caption class="visually-hidden">{{t:platform.coupons.list}}</caption>
        <thead>
          <tr>
            <th scope="col">{{t:platform.coupons.table.code}}</th>
            <th scope="col">{{t:platform.coupons.table.discount}}</th>
            <th scope="col">{{t:platform.coupons.table.uses}}</th>
            <th scope="col">{{t:platform.coupons.table.expires}}</th>
            <th scope="col">{{t:platform.coupons.table.status}}</th>
            <th scope="col">{{t:platform.coupons.table.actions}}</th>
          </tr>
        </thead>
        <tbody>
          {{rows}}
        </tbody>
      </table>
    </section>
  </div>
  <aside class="adm-dash__aside" aria-label="{{t:platform.coupons.create.title}}">
    {{create}}
  </aside>
</div>
