<div class="adm-op-job__actions">
  <form method="post" action="{{retry}}">
    <button type="submit" class="adm-btn adm-btn--secondary adm-btn--sm"><i class="bi bi-arrow-clockwise" aria-hidden="true"></i>{{t:platform.operations.failed_jobs.retry}}</button>
  </form>
  <form method="post" action="{{delete}}" x-data data-confirm-title="{{t:platform.operations.failed_jobs.delete_title}}" data-confirm-text="{{t:platform.operations.failed_jobs.delete_text}}" data-confirm-ok="{{t:platform.operations.failed_jobs.delete}}"
        @submit.prevent="if (await $store.confirm.ask({ title: $el.dataset.confirmTitle, message: $el.dataset.confirmText, confirmLabel: $el.dataset.confirmOk, danger: true })) $el.submit()">
    <button type="submit" class="adm-btn adm-btn--ghost adm-btn--sm"><i class="bi bi-trash" aria-hidden="true"></i>{{t:platform.operations.failed_jobs.delete}}</button>
  </form>
</div>
