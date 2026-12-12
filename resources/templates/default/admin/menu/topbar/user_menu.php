<li><a class="dropdown-item" href="{{URL}}/admin/customer/profile"><i class="bi bi-person" aria-hidden="true"></i>{{t:admin.shell.profile}}</a></li>
        <li><hr class="dropdown-divider"></li>
        <li>
          <a class="dropdown-item adm-menu__danger" href="{{URL}}/admin/logout"
             @click.prevent="if (await $store.confirm.ask({ title: $t('logout_title'), message: $t('logout_text'), confirmLabel: $t('logout_ok') })) window.location.href = $el.href">
            <i class="bi bi-box-arrow-right" aria-hidden="true"></i>{{t:admin.shell.logout}}
          </a>
        </li>
