<?php

use App\Services\Gateways\AsaasGateway;
use App\Services\Gateways\MercadoPagoGateway;
use App\Services\Gateways\Platform\AsaasPlatformGateway;
use App\Services\Gateways\Platform\MercadoPagoPlatformGateway;
use App\Services\Gateways\Platform\StripePlatformGateway;
use App\Services\Gateways\StripeGateway;

return [

    // Pasta do tema em resources/templates
    'theme' => env('RIFA_THEME', 'default'),

    // Valor padrão cobrado por número gerado para liberar a rifa (tabela platform_settings, id = 1, tem prioridade)
    'price_per_number' => (float) env('RIFA_PRICE_PER_NUMBER', 0.10),

    // Valor mínimo da tarifa de liberação por rifa (0 = sem mínimo)
    'release_fee_minimum' => (float) env('RIFA_RELEASE_FEE_MINIMUM', 5.00),

    // Teto da tarifa de liberação, em % do valor total da rifa (0 = sem teto). Só vale para rifas na moeda da tarifa (BRL).
    'release_fee_cap_percent' => (float) env('RIFA_RELEASE_FEE_CAP_PERCENT', 5),

    // Link de suporte exibido no menu do painel
    'support_url' => env('RIFA_SUPPORT_URL', 'https://wa.me/5518997134115?text=Olá+estou+com+dúvidas+sobre+o+sistema'),

    /*
    | Gestão da plataforma (painel do dono da plataforma, guard "platform")
    |
    | platform_path: prefixo secreto das rotas (ex.: g-7f3k9q2m). Vazio fora do ambiente local = rotas não registradas.
    |   No ambiente local o padrão é "gestao". Nunca cite este caminho em robots.txt, sitemap, links, e-mails ou JS.
    | platform_allowed_ips: IPs/CIDRs separados por vírgula; preenchido = IP fora da lista recebe 404.
    | platform_idle_minutes: minutos sem uso até a sessão da gestão expirar (o /admin segue SESSION_LIFETIME).
    */
    'platform_path' => env('PLATFORM_PATH'),

    'platform_allowed_ips' => env('PLATFORM_ALLOWED_IPS'),

    'platform_idle_minutes' => (int) env('PLATFORM_IDLE_MINUTES', 30),

    // Cidade usada no payload PIX
    'pix_city' => env('RIFA_PIX_CITY', 'Tupa'),

    // Segundos que um clique repetido em "pagar" espera a cobrança anterior do mesmo comprador ser criada
    'checkout_lock_wait_seconds' => (int) env('RIFA_CHECKOUT_LOCK_WAIT_SECONDS', 10),

    // Validade do Pix automático (Mercado Pago) em minutos; mínimo 30 (exigência do Mercado Pago).
    // Se o Pix vencer sem pagamento, a reserva dos números é liberada automaticamente.
    'pix_reservation_minutes' => max(30, (int) env('RIFA_PIX_RESERVATION_MINUTES', 30)),

    // Minutos depois do vencimento do Pix antes de liberar a reserva. Se o Mercado Pago ainda disser "pending",
    // o Pix é cancelado lá primeiro e a reserva só é liberada com o cancelamento confirmado (pago no último segundo dá baixa).
    'pix_release_grace_minutes' => max(0, (int) env('RIFA_PIX_RELEASE_GRACE_MINUTES', 10)),

    /*
    | Internacionalização
    |
    | locales: idiomas disponíveis (código Laravel => nome exibido no seletor).
    |   Para adicionar um idioma: criar lang/{codigo}/*.php e incluir aqui.
    | currencies: moedas aceitas na criação da rifa (ISO 4217).
    | default_currency: moeda das rifas existentes / sem moeda definida.
    */
    'locales' => [
        'pt_BR' => 'Português (Brasil)',
        'en' => 'English',
    ],

    'currencies' => ['BRL', 'USD', 'EUR', 'GBP'],

    'default_currency' => env('RIFA_DEFAULT_CURRENCY', 'BRL'),

    /*
    | Gateways que cobram os números na conta do dono (chave => classe que implementa PaymentGateway).
    | A ordem define o gateway usado quando o dono tem mais de um conectado e ainda não escolheu.
    */
    'payment_gateways' => [
        MercadoPagoGateway::KEY => MercadoPagoGateway::class,
        AsaasGateway::KEY => AsaasGateway::class,
        StripeGateway::KEY => StripeGateway::class,
    ],

    /*
    | Gateways em que a plataforma recebe a taxa de liberação (chave => classe que implementa PlatformGateway).
    | Enquanto não houver escolha salva, vale o primeiro configurado nesta ordem.
    */
    'platform_gateways' => [
        MercadoPagoPlatformGateway::KEY => MercadoPagoPlatformGateway::class,
        AsaasPlatformGateway::KEY => AsaasPlatformGateway::class,
        StripePlatformGateway::KEY => StripePlatformGateway::class,
    ],

];
