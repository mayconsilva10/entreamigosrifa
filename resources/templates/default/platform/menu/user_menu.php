<li>
          <a class="dropdown-item" href="{{account_url}}">
            <i class="bi bi-person-circle" aria-hidden="true"></i>{{account_label}}
          </a>
        </li>
        <li>
          <form method="post" action="{{logout_url}}"
                @submit.prevent="if (await $store.confirm.ask({ title: $t('logout_title'), message: $t('logout_text'), confirmLabel: $t('logout_ok') })) $el.submit()">
            <button type="submit" class="dropdown-item adm-menu__danger">
              <i class="bi bi-box-arrow-right" aria-hidden="true"></i>{{t:platform.shell.logout}}
            </button>
          </form>
        </li>
