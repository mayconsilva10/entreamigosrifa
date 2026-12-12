<section class="adm-card adm-dash__section" aria-labelledby="adm-team-invite-title">
  <header class="adm-section-head">
    <h2 class="adm-section-head__title" id="adm-team-invite-title"><i class="bi bi-person-plus" aria-hidden="true"></i>{{t:platform.team.invite.title}}</h2>
  </header>
  <form method="post" action="{{action}}" class="adm-pform" x-data="{ busy: false }" @submit="busy = true">
    <p class="adm-hint">{{t:platform.team.invite.hint}}</p>
    <div class="adm-field">
      <label class="adm-label" for="team-name">{{t:platform.team.invite.name}}</label>
      <input class="adm-input" type="text" name="name" id="team-name" value="{{name}}" minlength="2" maxlength="120" autocomplete="off" required>
    </div>
    <div class="adm-field">
      <label class="adm-label" for="team-email">{{t:platform.team.invite.email}}</label>
      <input class="adm-input" type="email" name="email" id="team-email" value="{{email}}" maxlength="190" autocomplete="off" required>
    </div>
    <div class="adm-field">
      <label class="adm-label" for="team-role">{{t:platform.team.invite.role}}</label>
      <select class="adm-input adm-select" name="role" id="team-role" required aria-describedby="team-role-hint">{{roles}}</select>
      <span class="adm-hint" id="team-role-hint">{{t:platform.team.invite.role_hint}}</span>
    </div>
    <button type="submit" class="adm-btn adm-btn--primary" :disabled="busy" :aria-busy="busy"><i class="bi bi-send" aria-hidden="true"></i>{{t:platform.team.invite.submit}}</button>
  </form>
</section>
