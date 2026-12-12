<form class="adm-team__role" method="post" action="{{action}}">
  <label class="visually-hidden" for="{{id}}">{{label}}</label>
  <select class="adm-input adm-select" name="role" id="{{id}}">{{roles}}</select>
  <button type="submit" class="adm-btn adm-btn--secondary adm-btn--sm"><i class="bi bi-check2" aria-hidden="true"></i>{{t:platform.team.actions.save_role}}</button>
</form>
