<form class="adm-attention__cta" method="post" action="{{action}}" x-data="{ busy: false }" @submit="busy = true">
  <button type="submit" class="adm-btn adm-btn--secondary adm-btn--sm" :disabled="busy" :aria-busy="busy">
    <i class="bi bi-play-fill" aria-hidden="true"></i>{{t:platform.operations.run.submit}}
  </button>
</form>
