# Vários gateways de pagamento (dono escolhe onde recebe) — Plano por etapas

> Executado pelo agente `executor-gateways`, **uma etapa por sessão**.
> Contexto entre sessões: apenas `.claude/gateways/ESTADO.md` (≤ 8 linhas) + "Contexto fixo" + "Decisões" + a seção da etapa.
> Objetivo: o dono conecta o gateway que quiser (Mercado Pago, Asaas, PagBank…), escolhe um ativo, e o comprador continua vendo
> o mesmo Pix com baixa automática. Toda a blindagem de `.claude/pagamento/` continua valendo para qualquer gateway.
> Não há dependências novas aprovadas. Nada de commit/push.

## Contexto fixo (não reexplorar)

- Hoje tudo é Mercado Pago: `App\Services\MercadoPago` (API REST, `forToken`, `ownerToken`, `pixForNumbers`, `checkoutProForNumbers`,
  `getPayment`, `findPaymentByReference`, `cancelPayment`, `expirePreference`, `attemptRank`, `acceptsNumberPayments`),
  `App\Services\MercadoPagoOAuth`, `App\Services\NumberPaymentSync` (baixa: `handleNotification`, `sync`, `apply`, `approve`, `refund`),
  `MercadoPagoController::ownerWebhook` (`POST /webhooks/mercadopago/owner/{owner}`), `Website\CheckoutController` (pix, pixStatus, mercadoPago, finish),
  `Admin\MercadoPagoConnectController`, `Admin\CustomerController::payment` (template `customers/settings/payments/mercado_pago.php`).
- Colunas acopladas: `customers.mp_user_id/mp_access_token/mp_refresh_token/mp_public_key/mp_token_expires_at/mp_token_error_at`;
  `number_payments.mp_payment_id(unique)/mp_status/mp_status_detail/mp_preference_id/mp_collector_id`.
- **O plano `.claude/pagamento/` ainda tem etapas abertas (9 e 10)** e mexe nos mesmos arquivos.
- Testes de pagamento: `tests/Feature/{OwnerMercadoPagoPaymentsTest,NumberPaymentSyncTest,NoDoubleChargeTest,LockedNumbersTest,CheckoutProInReviewTest,
  AutomaticReservationReleaseTest,OwnerWebhookAndTokensTest,CollaboratorPaymentExperienceTest}.php` e `tests/Feature/Admin/MercadoPagoConnectTest.php`.
  Falhas alheias conhecidas: `SharedRafflePageTest` og:image e `HomePageTest`.

## Decisões (valem para todas as etapas)

1. **Contrato único** `App\Services\Gateways\PaymentGateway`; cada gateway é uma classe em `app/Services/Gateways/` registrada em
   `config('rifa.payment_gateways')` (chave → classe). Nada fora de `app/Services/Gateways/` fala com a API de um gateway depois da etapa 3.
2. **Status normalizado** `App\Services\Gateways\GatewayPaymentStatus` (enum: Pending, InReview, Approved, Rejected, Cancelled, Refunded,
   ChargedBack). A baixa (`NumberPaymentSync`) só olha o status normalizado; o status cru do gateway é guardado só para exibir.
3. **Um gateway ativo por dono.** Vários podem estar conectados; o ativo cobra os novos pagamentos. Pagamentos antigos continuam sendo
   consultados no gateway em que foram criados (`number_payments.gateway`).
4. **As Decisões do plano de pagamento valem para todos os gateways**: a API é a única fonte da verdade, erro de API ≠ resposta,
   referência `np:{id}`, recebedor = dono, BRL e valor ≥ cobrado, idempotência, um pagamento vivo por comprador e rifa.
5. **Nada quebra no caminho**: rotas, colunas e JSON atuais continuam funcionando até a etapa que os substitui; colunas `mp_*` só são
   removidas na etapa 6, depois da cópia dos dados e dos testes verdes.
6. **Etapas 2+ só depois de `.claude/pagamento/ESTADO.md` = CONCLUÍDO** (evita conflito com a blindagem em andamento).
7. Seguir AGENTS.md: testes PHPUnit em Feature, `vendor/bin/pint --dirty --format agent`, migrations novas via
   `php artisan make:migration --no-interaction`, PHPDoc em vez de comentário inline, i18n em pt_BR **e** en.

## Etapa 1 — Contrato e adaptador do Mercado Pago (só acréscimo)

- Criar `PaymentGateway` (interface), `GatewayPaymentStatus` (enum), `GatewayPayment` e `PixCharge` (DTOs readonly),
  `MercadoPagoGateway` (delega para `App\Services\MercadoPago`, sem duplicar HTTP) e `PaymentGateways` (registro: `all()`, `get(key)`,
  `forOwner(Customer)` = gateway ativo do dono ou null).
- Registrar `payment_gateways` em `config/rifa.php`.
- **Não** alterar `MercadoPago`, `NumberPaymentSync`, controllers, rotas nem banco.
- Pronto quando: teste novo `PaymentGatewaysTest` (Http::fake) cobre Pix, consulta, falha de API, busca por referência, cancelamento e
  registro; testes de pagamento existentes continuam verdes.

## Etapa 2 — Banco genérico

- Tabela `gateway_accounts` (customer_id, gateway, external_account_id, credentials `encrypted:array`, public_key, token_expires_at,
  token_error_at, is_active, timestamps; único customer_id+gateway). Model + factory.
- `number_payments`: `gateway` (default `mercadopago`), `gateway_payment_id`, `gateway_status`, `gateway_status_detail`,
  `gateway_reference_id` (preferência/link), `gateway_account_id`. Migration copia os dados de `mp_*` e das colunas `mp_*` de customers.
- Model mantém os atributos antigos funcionando (accessors ou escrita dupla) até a etapa 6.

## Etapa 3 — Baixa e checkout pelo contrato

- `NumberPaymentSync`, `Website\CheckoutController`, comando `payments:sync-pending` e `acceptsNumberPayments` usam `PaymentGateways`.
- Webhook genérico `POST /webhooks/{gateway}/owner/{owner}` (`parseWebhook` no contrato, validação de assinatura por gateway);
  a rota antiga do MP continua respondendo.
- Todos os testes de pagamento existentes verdes sem mudar asserções de comportamento.

## Etapa 4 — Tela Pagamentos com vários gateways

- Um card por gateway do registro (conectar por OAuth ou por chave, estado, desconectar) + seletor do gateway ativo.
- Pix manual intacto. i18n pt_BR/en. `npm run build`.

## Etapa 5 — Asaas (Pix com chave de API)

Escolhido pelo usuário. Chave sandbox para teste manual em `.env` `ASAAS_SANDBOX_API_KEY` (**nunca** copiar a chave para código,
testes, logs, ESTADO ou PLANO; testes só com Http::fake). Conta sandbox já validada: tem chave Pix EVP ativa e um wallet.

- **Conexão**: o dono cola a chave no card do Asaas (etapa 4). O ambiente vem do prefixo: `$aact_hmlg_` → `https://api-sandbox.asaas.com/v3`,
  `$aact_prod_` → `https://api.asaas.com/v3`; outro prefixo é recusado. Ao salvar, valida com `GET /wallets` (falha = não salva) e grava
  `external_account_id` = id do wallet; chave em `credentials` (encrypted). Header de autenticação: `access_token: <chave>`.
- **Webhook automático**: ao conectar, `POST /webhooks` na conta do dono apontando para `/webhooks/asaas/owner/{owner}` (só https; local
  fica sem webhook e vale o polling/comando), com `authToken` aleatório guardado em `credentials`; o receptor exige o header
  `asaas-access-token` igual (comparação em tempo constante). Eventos: PAYMENT_RECEIVED, PAYMENT_CONFIRMED, PAYMENT_OVERDUE,
  PAYMENT_DELETED, PAYMENT_REFUNDED, PAYMENT_CHARGEBACK_REQUESTED. Status sempre reconsultado na API (`GET /payments/{id}`).
- **Pix**: `POST /payments` {customer, billingType: PIX, value, dueDate, externalReference: `np:{id}`, description} e
  `GET /payments/{id}/pixQrCode` (encodedImage, payload, expirationDate) → `PixCharge`. Idempotência: antes de criar, `findByReference`
  (`GET /payments?externalReference=np:{id}`) e reaproveita um PENDING existente.
- **CPF do comprador**: o Asaas exige `cpfCnpj` no cliente (`POST /customers`). Contrato ganha `requiresBuyerDocument(): bool`
  (MP = false). Com Asaas ativo, o checkout Pix pede CPF (validação de dígitos, i18n pt_BR/en), que não vai para log. Guardar o id do
  cliente Asaas por conta+comprador (tabela pequena ou coluna json na conta) para não recriar; o CPF em si não precisa ser guardado.
- **Status** → comum: PENDING/AWAITING_RISK_ANALYSIS → Pending; RECEIVED/CONFIRMED/RECEIVED_IN_CASH → Approved; OVERDUE → Rejected
  (vencido sem pagar); DELETED → Cancelled; REFUNDED/REFUND_REQUESTED → Refunded; CHARGEBACK_* / AWAITING_CHARGEBACK_REVERSAL → ChargedBack;
  desconhecido → Pending. Recebedor = conta da chave usada na consulta (não há collector_id; `collectorId` = wallet do dono).
- **Cancelar**: `DELETE /payments/{id}`. Sem Checkout Pro no Asaas: só Pix (o botão de cartão some quando o ativo é o Asaas).
- Conferir na documentação oficial do Asaas os pontos não confirmados aqui (valor mínimo de cobrança Pix, formato de `dueDate`,
  validade do QR) e registrar em DECISÕES o que mudar.
- Pronto quando: `AsaasGatewayTest` (Http::fake) cobre conexão (prefixo, validação, webhook criado), Pix com e sem cliente existente,
  aprovação via webhook com token certo/errado, estorno, vencido, falha de API, chave inválida; todos os testes de pagamento verdes;
  teste manual no sandbox gerando um Pix real (relatar só o id e o status, nunca a chave).

## Etapa 6 — Limpeza e revisão final

- Remover colunas/atributos `mp_*` e métodos de compatibilidade; atualizar `.claude/pagamento/PLANO.md` "Contexto fixo".
- Checklist: nenhum controller chama API de gateway direto; status só da API; sem token/QR/e-mail em log; todos os testes de pagamento verdes.

## Etapa 7 — Stripe do dono (Pix + cartão com chave de API)

Pedido pelo usuário em 2026-12-12. Reaproveitar `App\Services\Gateways\StripeApi` (HTTP form-encoded, assinatura `Stripe-Signature`)
e o que já foi validado em `Platform/StripePlatformGateway` — sem duplicar HTTP nem mapeamento de status (extrair o que for comum).
Não mexer no comportamento do Stripe da plataforma além dessa extração; seus testes (`StripePlatformGatewayTest`) continuam verdes.

- `StripeGateway` implementa `PaymentGateway`, registrado em `config('rifa.payment_gateways')` com a chave `stripe`.
- **Conexão**: o dono cola a chave secreta (`sk_`/`rk_`) no card do Stripe na tela Pagamentos; conferida em `GET /v1/account`
  (`external_account_id` = `acct_`). Com https, criar/atualizar o endpoint por `POST /v1/webhook_endpoints` apontando para
  `/webhooks/stripe/owner/{owner}` com os eventos do Stripe da plataforma e guardar o `secret` devolvido (e o id) nas credenciais
  criptografadas da `gateway_accounts`; desconectar remove o endpoint. Sem https, o card mostra a URL e um campo para o segredo `whsec_`.
- **Pix**: PaymentIntent `payment_method_types[]=pix` confirmado no servidor, `metadata.reference = np:{id}`, `Idempotency-Key`,
  validade alinhada à reserva (`payment_method_options[pix][expires_after_seconds]`, 60 s–14 dias), QR de `next_action.pix_display_qr_code`.
  Reaproveitar o PaymentIntent pendente do mesmo pagamento e cancelar os vencidos pela API. Mínimo R$ 0,50.
- **Cartão**: Checkout Session (`supportsCheckout` = true) com `payment_intent_data.metadata.reference = np:{id}`; `expireCheckout`
  usa `POST /v1/checkout/sessions/{id}/expire`.
- **Consulta/baixa**: `fetchPayment` (pi_ e cs_), `findByReference`/`searchByReference` via `/v1/payment_intents/search`,
  `cancelPayment`, `parseWebhook` com o segredo da conta do dono (status sempre da API). Estorno e disputa viram Refunded/ChargedBack.
- **CPF**: `requiresBuyerDocument` = false por padrão; se a API recusar Pix sem `billing_details.tax_id`, mapear esse erro e pedir
  o documento pelo fluxo já existente (`document_required`), sem guardar o CPF.
- i18n pt_BR/en do card; `npm run build` se mexer em JS/CSS.
- Pronto quando: `StripeGatewayTest` (Http::fake) cobre conexão, webhook endpoint, Pix, reaproveitamento, cartão, consulta, busca,
  cancelamento, webhook válido/inválido, estorno/disputa e falha de API; testes de pagamento do dono e da plataforma verdes.
