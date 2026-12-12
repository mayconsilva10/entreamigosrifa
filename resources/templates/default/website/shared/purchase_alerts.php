<!-- Avisos "Maria comprou o nº 036" (compras pagas reais; o dono liga em show_purchase_alerts) -->
<div class="rf-alerts" x-data="rafflePurchaseAlerts" aria-hidden="true">
    <template x-for="alert in alerts" :key="alert.id">
        <div class="rf-alert" x-transition:enter="rf-alert--enter" x-transition:enter-start="rf-alert--from" x-transition:leave="rf-alert--leave" x-transition:leave-end="rf-alert--from">
            <i class="bi bi-check-circle-fill"></i>
            <span class="rf-alert__text" x-text="alert.text"></span>
            <small class="rf-alert__ago" x-text="alert.ago"></small>
        </div>
    </template>
</div>
