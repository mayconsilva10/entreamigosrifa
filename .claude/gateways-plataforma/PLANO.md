# Gateways da plataforma (administrador escolhe onde recebe a taxa de liberação) — Plano por etapas

> Executado pelo agente `executor-gateways-plataforma`, **uma etapa por sessão**.
> Contexto entre sessões: apenas `.claude/gateways-plataforma/ESTADO.md` (≤ 8 linhas) + "Contexto fixo" + "Decisões" + a seção da etapa.
> Objetivo: a taxa que o dono paga para liberar a rifa deixa de depender do Mercado Pago. O administrador do sistema conecta
> Mercado Pago, Asaas e Stripe na gestão (/gestao), escolhe o ativo, e o dono continua vendo Pix (e cartão, se o
> gateway tiver) com liberação automática. Não há dependências novas aprovadas. Nada de commit/push.

## Contexto fixo (não reexplorar)

- Fluxo atual (só MP, credenciais do `.env` em `config('services.mercadopago.access_token|public_key|webhook_secret')`):
  `Admin\CheckoutController` (`index`, `status`, cupom) → `App\Services\MercadoPago::pixForRaffle`, `checkoutProForRaffle`,
  `syncApprovedPayment` (busca `approved` por `external_reference = raffle.id`), `approveRaffle` (cria `Transaction` gateway `'MP'`
  e muda a rifa para `STATUS_ACTIVE`), `notificationUrl`. Valores: `MercadoPago::releaseAmount/releaseFeeBeforeDiscount/releaseDiscount`
  (usados também em `ReleaseCoupons` e `Platform\FinanceController`). Moeda `PlatformSetting::FEE_CURRENCY` = BRL.
- Retorno/webhook: `MercadoPagoController::back` e `::webhook` em `GET|POST /admin/payments/notificationMp` (a mesma URL serve o
  retorno do Checkout Pro). Templates `admin/modules/checkout/index`, `admin/payments/mercado_pago/{pix,checkout_pro}`;
  JS `resources/js/admin/checkout.js` (polling de `/admin/{id}/checkout/status`, trata 423).
- Gestão: `Services/Platform/PlatformFinanceActions` (`check`, `refund` via `MercadoPago::getPayment`), `PlatformFinance::isMercadoPago`
  (`'MP'`, `'mercadopago'`), `Platform\FinanceController`, `PlatformSetting` (linha única com cache), `PlatformAudit`, rotas em
  `routes/platform.php` com `can:platform.*`.
- Gateways do dono (plano `.claude/gateways/`): `App\Services\Gateways\{PaymentGateway,MercadoPagoGateway,AsaasGateway,
  GatewayPayment,GatewayPaymentStatus,PixCharge,CheckoutLink}`, registro `config('rifa.payment_gateways')`. Esse contrato é
  ligado a um dono e a `NumberPayment`; **não** serve direto para a taxa da plataforma.
- Testes relacionados: `tests/Feature/` com Checkout/Release/Coupon/Platform*Finance* (descobrir com Grep na etapa), além de
  `PaymentGatewaysTest` e `AsaasGatewayTest`. Falhas alheias conhecidas: `SharedRafflePageTest` og:image e `HomePageTest`.

## Decisões (valem para todas as etapas)

1. **Contrato próprio** `App\Services\Gateways\Platform\PlatformGateway` para cobranças da plataforma (rifa, não `NumberPayment`),
   reaproveitando os DTOs `GatewayPayment`, `GatewayPaymentStatus`, `PixCharge`, `CheckoutLink` e o HTTP já existente das classes
   do dono (extrair um cliente compartilhado em vez de duplicar). Registro em `config('rifa.platform_gateways')`.
2. **Um gateway ativo para a plataforma**, escolhido na gestão. Cobranças antigas são consultadas no gateway em que foram criadas
   (`transactions.gateway`).
3. **Credenciais da plataforma no banco, criptografadas** (`encrypted:array`), editadas só na gestão; nunca exibidas de volta
   (mostrar só "conectado · final 1234"). O `.env` do MP continua como reserva enquanto não houver conta salva, para a produção
   não parar no deploy.
4. **Mesma blindagem do pagamento de números**: status só da API (webhook só avisa), erro de API ≠ resposta, valor ≥
   `releaseAmount` e moeda BRL antes de liberar, idempotência (uma `Transaction` por pagamento), referência nova `rl:{raffle_id}`
   (a referência antiga = id puro continua aceita no MP para cobranças já emitidas), assinatura do webhook validada por gateway.
5. **Nada quebra no caminho**: `/admin/payments/notificationMp`, gateway `'MP'` nas transações e a tela atual funcionam até a etapa
   que os substitui.
6. **Começar só depois de `.claude/gateways/ESTADO.md` = CONCLUÍDO** (a etapa 6 de lá mexe em `MercadoPago.php`).
7. Seguir AGENTS.md: testes PHPUnit em Feature com `Http::fake`, `vendor/bin/pint --dirty --format agent`, migrations via
   `php artisan make:migration --no-interaction`, PHPDoc em vez de comentário inline, i18n em pt_BR **e** en, toda ação da gestão
   registrada no `PlatformAudit`. Nunca logar chave, token, QR ou e-mail.

## Etapa 1 — Contrato e adaptadores (só acréscimo)

- `PlatformGateway` (key, label, isConfigured, supportsCheckout, createReleasePix(Raffle, amount), createReleaseCheckout(Raffle, amount,
  backUrl), fetchPayment, findApprovedByReference(raffle) — aceitando `rl:{id}` e, no MP, o id puro —, refund, parseWebhook,
  lastCallFailed), `PlatformGateways` (`all`, `get`, `active`), `MercadoPagoPlatformGateway` e `AsaasPlatformGateway`.
- Classe `App\Services\ReleaseFee` com `amount/beforeDiscount/discount` (os métodos estáticos de `MercadoPago` passam a delegar).
- Sem mudar controllers, rotas nem banco. Credenciais nesta etapa: MP do `.env`; Asaas recebe a chave pelo construtor.
- Pronto quando: `PlatformGatewaysTest` cobre Pix, consulta, falha de API, busca por referência (nova e legada), valor/moeda e registro
  para os dois gateways; testes de liberação existentes verdes.

## Etapa 2 — Banco e configuração

- Tabela `platform_gateway_accounts` (gateway único, credentials `encrypted:array`, public_key, external_account_id, is_active,
  connected_by → platform admin, timestamps). Model + factory. `PlatformGateways::active()` lê daqui, com reserva no `.env` do MP.
- `transactions`: normalizar novas gravações para a chave do registro (`mercadopago`, `asaas`), aceitar `'MP'` na leitura; coluna
  `gateway_status` (status normalizado) se ainda não houver equivalente.

## Etapa 3 — Liberação pelo contrato

- `RaffleRelease` (serviço): `sync(Raffle)` e `approve(Raffle, GatewayPayment)` com as checagens da Decisão 4; `Admin\CheckoutController`,
  `ReleaseCoupons` e o retorno do checkout usam ele.
- Webhook genérico `POST /webhooks/{gateway}/platform` (assinatura validada; só dispara `sync`); a rota `notificationMp` continua.
- Tela de liberação genérica: Pix sempre; botão de cartão só se `supportsCheckout` (link do gateway em vez do Brick exclusivo do MP);
  aviso quando a taxa fica abaixo do mínimo do gateway (Asaas R$ 5,00) ou quando nenhum gateway está configurado.
- Testes de liberação existentes verdes sem mudar asserções de comportamento + novos para Asaas.

## Etapa 4 — Tela na gestão

- Gestão > Configurações > "Recebimento da plataforma": um card por gateway (conectar com chave/token, testar, desconectar, estado,
  final da chave) e seletor do ativo; no Asaas, criar/atualizar o webhook com token. Permissão própria (`platform.settings`), auditoria,
  i18n pt_BR/en, `npm run build`.

## Etapa 5 — Financeiro da gestão por gateway

- `PlatformFinanceActions::check/refund` resolvem o gateway da transação; `PlatformFinance::isMercadoPago` vira `gatewayFor(Transaction)`;
  rótulos e filtros por gateway no `Platform\FinanceController`. Testes de conferência e estorno para MP e Asaas.

## Etapa 6 — Stripe (aprovado pelo usuário em 2026-12-12)

- `StripePlatformGateway` via HTTP (sem SDK): Pix e cartão por Checkout Session, consulta por `metadata.reference`, estorno, webhook
  com `Stripe-Signature` (HMAC-SHA256 + tolerância de tempo). Card na tela da etapa 4. Se aprovado, avaliar o `StripeGateway` do dono
  como etapa no plano `.claude/gateways/`.

## Etapa 7 — Limpeza e revisão final

- Remover de `MercadoPago` os métodos de liberação (`pixForRaffle`, `checkoutProForRaffle`, `syncApprovedPayment`, `approveRaffle`,
  `release*`) e os templates exclusivos do MP; tirar `MP_ACCESS_TOKEN`/`MP_PUBLIC_KEY` como requisito (só reserva documentada).
- Checklist: nenhum controller fala com API de gateway; liberação só com status da API, valor e moeda conferidos; nada sensível em log;
  todos os testes de liberação, gestão e pagamento verdes.
