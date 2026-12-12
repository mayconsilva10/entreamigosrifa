{{header}}
<div class="adm-dash">
  <div class="adm-dash__main">
    <section class="adm-card adm-dash__section" aria-labelledby="adm-team-title">
      <header class="adm-section-head">
        <h2 class="adm-section-head__title" id="adm-team-title"><i class="bi bi-person-badge" aria-hidden="true"></i>{{t:platform.team.members}}</h2>
        {{count}}
      </header>
      <p class="adm-hint">{{t:platform.team.rule_hint}}</p>
      <table class="adm-table adm-table--stack">
        <caption class="visually-hidden">{{t:platform.team.members}}</caption>
        <thead>
          <tr>
            <th scope="col">{{t:platform.team.table.member}}</th>
            <th scope="col">{{t:platform.team.table.role}}</th>
            <th scope="col">{{t:platform.team.table.status}}</th>
            <th scope="col">{{t:platform.team.table.last_login}}</th>
            <th scope="col">{{t:platform.team.table.actions}}</th>
          </tr>
        </thead>
        <tbody>
          {{rows}}
        </tbody>
      </table>
    </section>
  </div>
  <aside class="adm-dash__aside" aria-label="{{t:platform.team.invite.title}}">
    {{invite}}
  </aside>
</div>
