<form class="adm-toolbar" action="{{action}}" method="get" role="search" x-data>
  <div class="adm-toolbar__row">
    <div class="adm-toolbar__sort">
      <label class="adm-toolbar__label" for="adm-audit-admin">{{t:platform.audit.toolbar.admin}}</label>
      <select id="adm-audit-admin" name="admin" class="adm-input adm-select" @change="$el.form.requestSubmit()">{{admins}}</select>
    </div>
    <div class="adm-toolbar__sort">
      <label class="adm-toolbar__label" for="adm-audit-action">{{t:platform.audit.toolbar.action}}</label>
      <select id="adm-audit-action" name="action" class="adm-input adm-select" @change="$el.form.requestSubmit()">{{actions}}</select>
    </div>
    <div class="adm-toolbar__sort">
      <label class="adm-toolbar__label" for="adm-audit-subject">{{t:platform.audit.toolbar.subject}}</label>
      <select id="adm-audit-subject" name="subject" class="adm-input adm-select" @change="$el.form.requestSubmit()">{{subjects}}</select>
    </div>
  </div>
  <div class="adm-toolbar__row">
    <div class="adm-toolbar__sort">
      <label class="adm-toolbar__label" for="adm-audit-from">{{t:platform.audit.toolbar.from}}</label>
      <input type="date" id="adm-audit-from" name="from" class="adm-input" value="{{from}}" @change="$el.form.requestSubmit()">
    </div>
    <div class="adm-toolbar__sort">
      <label class="adm-toolbar__label" for="adm-audit-to">{{t:platform.audit.toolbar.to}}</label>
      <input type="date" id="adm-audit-to" name="to" class="adm-input" value="{{to}}" @change="$el.form.requestSubmit()">
    </div>
    <button type="submit" class="adm-btn adm-btn--secondary"><i class="bi bi-funnel" aria-hidden="true"></i>{{t:platform.audit.toolbar.submit}}</button>
    {{clear}}
  </div>
</form>
