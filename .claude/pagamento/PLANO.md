# Blindagem do pagamento de números (colaborador → conta Mercado Pago do dono) — Plano por etapas

> Executado pelo agente `executor-pagamento`, **uma etapa por sessão**.
> Contexto entre sessões: apenas `.claude/pagamento/ESTADO.md` (≤ 8 linhas) + "Contexto fixo" + "Decisões" + a seção da etapa.
> Objetivo: nenhum dinheiro recebido sem baixa, nenhuma baixa sem dinheiro, nenhum pagamento em dobro, e o dono sempre vê o que aconteceu.
> Não há dependências novas aprovadas. Nada de commit/push.

## Contexto fixo (não reexplorar)

- Modelo `App\Models\NumberPayment` (tabela `number_payments`): raffle_id, customer_id (comprador), method `pix|checkout_pro`,
  status `pending|approved|rejected|expired|superseded|refunded`, amount, numbers (json), gateway (`mercadopago`|`asaas`…),
  gateway_account_id, gateway_payment_id (único por gateway), gateway_status (cru, só exibição; `gatewayStatus()` dá o status comum),
  gateway_status_detail, gateway_reference_id (preferência/link), gateway_collector_id, gateway_duplicate_payment_ids, qr_code,
  qr_code_base64, expires_at, paid_at, checked_at. `externalReference()` = `np:{id}`, `idFromReference()`, `isReusableFor()`.
  As colunas mp_* foram removidas (etapa 6 de `.claude/gateways/`).
- Contas dos donos nos gateways: `App\Models\GatewayAccount` (gateway_accounts: credentials `encrypted:array`, external_account_id,
  public_key, token_expires_at, token_error_at, is_active). Mercado Pago: `GatewayAccount::saveMercadoPago(owner, credentials, attributes)`
  (access_token/refresh_token do OAuth, manual_access_token colado); `Customer::mercadoPagoAccount()`, `hasMercadoPagoConnected()`,
  `mercadoPagoToken()` (OAuth ou manual), `mercadoPagoManualToken()`, `mercadoPagoAccountId()`, `hasMercadoPagoTokenError()`,
  `disconnectMercadoPago()`. Factory: `Customer::factory()->withMercadoPago([...credenciais], [...atributos])`.
- Gateways: contrato `App\Services\Gateways\PaymentGateway` (MercadoPagoGateway, AsaasGateway), registro `PaymentGateways`.
- `App\Services\MercadoPago`: `forToken()`, `ownerToken()`, `pixForNumbers()`, `checkoutProForNumbers()`, `getPayment()`,
  `findPaymentByReference()`, `ownerNotificationUrl()` (só https), `post()` (X-Idempotency-Key aleatório) / `get()` (engolem erro, retornam array).
- `App\Services\NumberPaymentSync`: `handleNotification(owner, mpId)`, `sync(payment, ?hint)`, `syncIfStale()` (15 s), `apply()`
  (transação + lockForUpdate, sai cedo se já aprovado), `approve()` (recusa valor menor, `RaffleNumbers::confirmNumbers`, perdidos só em Log).
- `App\Services\RaffleNumbers`: reserve/release/confirm/confirmNumbers/cancel/releaseOrphans/reset sobre `raffle_numbers`
  (único raffle_id+number; situação `Raffle::RESERVED` 'R' / `Raffle::UNAVAILABLE` 'I'). Reservas **não** vencem sozinhas
  (`Raffle::RESERVATION_MINUTES`=30 é só informativo).
- Controllers: `Website\CheckoutController` (pix, pixStatus, mercadoPago, finish), `MercadoPagoController::ownerWebhook` (+ HMAC só p/ dono OAuth),
  `Admin\MercadoPagoConnectController` (connect/callback/disconnect), `Admin\CustomerController::payment`,
  `Api\V1Controller::toggleNumber` (colaborador solta número) e `AdminRaffleManage` (dono confirma/cancela reservas por comprador),
  `Admin\RaffleController` (reset/releaseOrphans, tela de gerenciar a rifa).
- Comandos: `payments:sync-pending {--grace=60}` (a cada 5 min) e `mercadopago:refresh-tokens` (diário) em `routes/console.php`.
- Rotas (web.php): `POST /checkout/{shareCode}/pix` (throttle 10,1), `GET /checkout/{shareCode}/pix/{paymentId}`, `GET /getMercadoPagoCheckOut/{shareCode}`,
  `/checkoutFinish/{shareCode}`, `POST /webhooks/mercadopago/owner/{owner}` (sem CSRF), `admin/customer/mercadopago/*`.
- Front: `resources/js/raffle.js` (`raffleCheckout`: loadPix/checkPix a cada 5 s/onPixPaid), `website/shared/shared.php`, `raffle.css`.
  `SharedController::raffleData()` expõe `endpoints.pix`/`endpoints.mercadoPago` só quando o dono tem token.
- Testes: `tests/Feature/OwnerMercadoPagoPaymentsTest.php` (13) e `tests/Feature/Admin/MercadoPagoConnectTest.php` (5), com `Http::fake`.
  Falhas conhecidas e alheias: `SharedRafflePageTest` og:image e `HomePageTest` (trabalho paralelo) — não corrigir, não contar como regressão.
- i18n: chaves em `lang/pt_BR` **e** `lang/en` (`raffle`, `raffle_js`, `admin`, `admin_js`); templates usam `{{t:grupo.chave}}`.

## Decisões (valem para todas as etapas)

1. **A API é a única fonte da verdade.** Nenhum status vem do corpo do webhook nem da query string; só se aplica um pagamento cujo
   `external_reference` é `np:{id}` do próprio registro **e** cujo recebedor é o dono (`collector_id` = `mp_user_id`, quando conhecido)
   **e** com moeda `BRL` e `transaction_amount` ≥ valor cobrado.
2. **Erro de API ≠ resposta.** `get()/post()` passam a distinguir falha (HTTP ≠ 2xx, timeout) de dado; em falha o registro fica como está
   (nunca expira nem rejeita por causa de erro de rede) e o comando agendado tenta de novo.
3. **Um pagamento vivo por comprador e rifa.** Ao criar um novo (Pix ou Checkout Pro), os pendentes anteriores são **cancelados no Mercado Pago**
   (`PUT /v1/payments/{id}` `{"status":"cancelled"}` para Pix; preferência expirada para Checkout Pro) e marcados `superseded` localmente.
   Se mesmo assim um antigo for pago, ele é aplicado (dinheiro recebido nunca é ignorado) e o caso vira **ocorrência** para o dono.
4. **Ocorrência persistida, não só log.** Novas colunas: `mp_status`, `mp_status_detail`, `issue` (string null: `numbers_taken`, `raffle_closed`,
   `duplicate`, `refunded_after_approval`, `chargeback`, `amount_mismatch`), `issue_numbers` (json), `refunded_at`. Status novos:
   `superseded`, `refunded`. Tudo aparece para o dono no painel.
5. **Estorno/chargeback depois de aprovado**: status `refunded`; os números desse pagamento que continuam pagos por aquele comprador voltam a ficar
   livres **só se a rifa ainda estiver ativa**; se já foi sorteada, não mexe nos números e registra a ocorrência.
6. **Rifa fora de `STATUS_ACTIVE` quando o pagamento aprova** (encerrada/sorteada): não confirma números, aprova o pagamento com
   `issue=raffle_closed` (o dono decide/estorna). Novos Pix/Checkout só com rifa ativa e moeda BRL.
7. **Números travados**: enquanto houver pagamento `pending` com o número, o colaborador não consegue soltá-lo e o dono, ao cancelar a reserva desse
   comprador, recebe aviso/bloqueio (mensagem clara). Confirmação manual pelo dono continua permitida.
8. **Idempotência**: `X-Idempotency-Key` determinístico por registro (`np:{id}`) na criação; webhook/polling/comando podem rodar juntos sem efeito
   duplicado (lock da linha + checagem de estado dentro da transação); `pix()` usa `Cache::lock` por comprador+rifa.
9. **Webhook**: throttle na rota; com segredo configurado e dono OAuth, falta de `x-signature` = 401; `ts` fora de ±10 min = 401.
   Retorna 200 rápido para notificações que não são nossas (não gera reenvio infinito).
10. Seguir AGENTS.md: testes PHPUnit em Feature (`php artisan make:test --phpunit --no-interaction`), `vendor/bin/pint --dirty --format agent`,
    migrations novas via `php artisan make:migration --no-interaction` (não editar as já existentes), PHPDoc em vez de comentário inline.

---

## Etapa 1 — Dados e núcleo da baixa

- Migration nova em `number_payments`: `mp_status` string(30) null, `mp_status_detail` string(60) null, `issue` string(40) null + índice,
  `issue_numbers` json null, `refunded_at` timestamp null. Atualizar `NumberPayment` (fillable, casts, constantes `STATUS_SUPERSEDED`,
  `STATUS_REFUNDED`, `ISSUE_*`, `hasIssue()`, scope `withIssue()`), factory (estados `pending`, `refunded`, `withIssue`).
- `MercadoPago::get()/post()`: retornar `null` (ou lançar exceção própria capturável) em falha; ajustar chamadores sem quebrar o fluxo da liberação da rifa.
- `NumberPaymentSync::apply()` (Decisões 1, 2, 5, 6): checar collector/moeda/valor; salvar `mp_status`/`mp_status_detail` sempre;
  aprovado com rifa não ativa → `raffle_closed`; números perdidos → `issue=numbers_taken` + `issue_numbers`;
  pagamento já `approved` que volta `refunded|charged_back` → `refunded` + liberar números (rifa ativa) + `refunded_at`;
  `superseded`/`expired`/`rejected` que volta `approved` → aplicar e, se havia outro aprovado para os mesmos números, `issue=duplicate`.
- Testes Feature novos (arquivo próprio `NumberPaymentSyncTest`): collector errado, moeda errada, valor menor, erro 500 não expira,
  estorno libera números, estorno após sorteio só registra, rifa encerrada, número perdido persistido, pago depois de superseded.
- **Pronto quando**: novos testes + `OwnerMercadoPagoPaymentsTest` verdes; pint ok; migration roda (`php artisan migrate --no-interaction`).

## Etapa 2 — Nunca cobrar em dobro

- `CheckoutController::pix()`: `Cache::lock("np:{raffle}:{buyer}", 10)`; recusa se rifa não ativa ou moeda ≠ BRL; ao substituir, cancela no MP
  (`MercadoPago::cancelPayment()` novo) e marca `superseded`; se o cancelamento falhar porque já foi pago, sincroniza antes de criar outro.
- `mercadoPago()` (Checkout Pro): reutiliza preferência pendente com os mesmos números/valor (guardar `mp_preference_id` + `checkout_url`
  — incluir na migration desta etapa); define `expires=true` + `expiration_date_to` (= expires_at) na preferência; ao substituir, marca `superseded`.
- Quando um pagamento aprova, os outros pendentes do mesmo comprador/rifa são cancelados no MP e marcados `superseded`.
- `X-Idempotency-Key` = `np:{id}` (Decisão 8) em `pixForNumbers`.
- `payments:sync-pending` passa a também consultar `superseded`/`expired` até `expires_at + grace` (pagos tarde não se perdem).
- Testes: duplo clique concorrente gera 1 Pix, troca de números cancela o anterior no MP, Checkout Pro reaproveitado, preferência com expiração,
  pago após substituição é aplicado e vira ocorrência quando duplicado, comando pega `superseded` pago.
- **Pronto quando**: testes verdes; pint ok.

## Etapa 3 — Números travados e regras de entrada

- `RaffleNumbers`: helper `lockedNumbers(Raffle, ?customerId)` = números em pagamentos `pending` não vencidos.
- `Api\V1Controller::toggleNumber`: colaborador não solta número travado (resposta com mensagem i18n `raffle.number_locked_payment`).
- `AdminRaffleManage` (cancelar reservas do comprador): bloqueia números travados e informa o dono (`admin.*` i18n); confirmar manualmente segue livre
  e, se depois o Pix aprovar, não gera erro (já confirmado = ok, sem duplicar).
- `Admin\RaffleController` reset/releaseOrphans e exclusão da rifa: não apagar números com pagamento `approved` sem aviso; reset bloqueado se houver
  pagamento pendente/aprovado.
- `SharedController::raffleData()` / `mine()`: só expõe `endpoints.pix`/`mercadoPago` com rifa ativa e moeda BRL; senão cai no Pix manual.
- Testes para cada regra.
- **Pronto quando**: testes verdes; pint ok.

## Etapa 4 — Webhook, tokens e conta do dono

- Webhook (Decisão 9): throttle (ex. `throttle:120,1`), assinatura obrigatória quando segredo + OAuth, janela de `ts`, testes de cada caso.
- `MercadoPagoOAuth::refresh()`: em `invalid_grant`/401 marca o dono como desconectado-com-erro (coluna `mp_token_error_at` ou flag em migration
  nova) e mostra aviso em Configurações > Pagamentos; o comando registra falhas sem parar os demais.
- `disconnect`: antes de apagar o token, roda `sync` dos pendentes desse dono; se ainda houver pendente não vencido, pede confirmação (aviso no painel)
  em vez de desconectar direto.
- Reconexão com outra conta (`mp_user_id` diferente): aviso de que pagamentos pendentes da conta antiga não serão conferidos; manter `collector_id`
  coerente com a Decisão 1.
- Se o token do dono falhar com 401 na criação do Pix, resposta 502 amigável + aviso ao dono (não expor detalhes ao colaborador).
- **Pronto quando**: testes verdes; pint ok.

## Etapa 5 — Painel do dono: pagamentos e ocorrências

- Na tela de gerenciar a rifa (`Admin\RaffleController`/`AdminRaffleManage` + templates `admin/modules/sortition/*`): bloco "Pagamentos Mercado Pago"
  com lista (comprador, números, valor, método, status com badge — `AdminUi`, tokens de status existentes — data) e filtro "Com ocorrência".
- Ocorrências com texto claro e ação sugerida (ex.: "Número 12 pago por Ana já era de João — troque o número ou estorne no Mercado Pago").
- Botão "Conferir agora" por pagamento pendente (POST, dono da rifa apenas, usa `NumberPaymentSync::sync`) com throttle.
- Contador de ocorrências no card da rifa / dashboard.
- Mobile: tabela vira card (padrão do painel). i18n pt_BR + en.
- Testes Feature: lista só da rifa do dono, outro dono recebe 403/404, conferir agora sincroniza, ocorrência aparece.
- **Pronto quando**: testes verdes; `npm run build` ok; pint ok.

## Etapa 6 — Experiência do colaborador

- `raffle.js`: tratar no polling `rejected`, `superseded`, `refunded`, `expired` (gerar novo Pix), e aprovado com `issue` (mensagem: "Pagamento recebido;
  o dono vai resolver o número X"). Parar o polling ao sair do passo de pagamento; retomar ao voltar à aba (visibilitychange) com checagem imediata.
- `pixStatus`: incluir `issue`/`issue_numbers` e `expires_at` no JSON; contador regressivo do Pix na tela.
- `finish()`: textos para i18n (`raffle.*`), estado "pagamento em análise" para Checkout Pro `pending/in_process`, e mostrar números confirmados.
- Drawer "Meus números": mostrar pagamento pendente com botão "voltar ao Pix".
- Testes Feature do JSON + `npm run build`.
- **Pronto quando**: testes verdes; build ok; pint ok.

## Etapa 7 — Liberação automática da reserva e ocorrência resolvida

Aprovado pelo usuário. Regras:
- **Liberação automática**: quando o último pagamento automático (Pix ou Checkout Pro) de um comprador numa rifa termina **sem pagamento**
  (`expired`, `rejected` ou `cancelled` no MP — confirmado pela API, nunca por erro de rede), os números desse pagamento que continuam
  `RESERVED` por esse comprador voltam a ficar livres. Não libera se: houver outro pagamento vivo (`pending` não vencido) ou aprovado que cubra
  o número; a rifa não estiver ativa; ou a API não pôde ser consultada (Decisão 2). Reservas sem pagamento automático (Pix manual) **não mudam**.
- Só libera depois de consultar o MP (o comando `payments:sync-pending` já consulta antes de expirar): Pix vencido no MP não pode mais ser pago,
  então não há corrida. Para Checkout Pro com `in_process`/`authorized`, **não** liberar (ainda pode aprovar).
- Tempo de reserva com Pix automático configurável: `config('rifa.pix_reservation_minutes')` (padrão 30, mínimo 30 — exigência do MP),
  usado em `CheckoutController::pix()` no lugar de `max(31, RESERVATION_MINUTES+1)`. A tela do colaborador deve mostrar que, se o Pix vencer,
  os números são liberados (i18n `raffle.*`, pt_BR + en).
- Registrar a liberação no pagamento (ex.: coluna `released_at` via migration nova) para o painel mostrar "Reserva liberada automaticamente".
- **Ocorrência resolvida**: migration com `issue_resolved_at` (timestamp null) e `issue_resolved_by` (customer_id null). Botão "Marcar como resolvida"
  em cada ocorrência na aba Pagamentos (POST, só o dono da rifa, confirmação via `$store.confirm`). Contadores (lista de rifas, dashboard,
  filtro "Com ocorrência"/`scopeNeedsAttention`) passam a ignorar resolvidas; a ocorrência continua visível no histórico com "Resolvida em dd/mm".
  Se o mesmo pagamento ganhar uma ocorrência **nova** depois (ex.: estorno), `issue_resolved_at` volta a null.
- Testes Feature: libera após Pix vencido confirmado; não libera com erro de API, com outro pagamento vivo, com rifa encerrada, com Checkout Pro
  `in_process`; reserva de Pix manual intocada; marcar como resolvida (dono ok, outro dono 404), contador zera, ocorrência nova reabre.
- **Pronto quando**: testes verdes; `npm run build` ok; pint ok.

## Etapa 8 — Revisão final de furos

- Rodar suíte completa (`php artisan test --compact`), pint, build.
- Revisar contra o checklist: (a) todo caminho que muda `raffle_numbers` respeita pagamentos; (b) todo status do MP
  (`pending, in_process, authorized, approved, rejected, cancelled, refunded, charged_back, in_mediation`) tem tratamento; (c) nenhum dado de
  status lido da requisição; (d) nenhuma chamada à API dentro de laço sem limite (comando com `chunkById` e teto por execução);
  (e) nenhum token/QR em log; (f) rotas com auth/ownership corretos (`php artisan route:list --path=checkout`, `webhooks`, `admin/customer/mercadopago`).
- Corrigir o que achar (pequeno); o que for grande vai para PENDÊNCIAS. Marcar `PRÓXIMA ETAPA: CONCLUÍDO`.
- **Pronto quando**: suíte verde exceto as falhas alheias conhecidas; ESTADO final com checklist resumido.

## Etapa 9 — Pagamento em dobro no mesmo link, teto do comando e trava no webhook

Aprovado pelo usuário (eliminar os riscos que sobraram da etapa 8).
- **Link de cartão pago uma vez só**: quando um pagamento de Checkout Pro é aprovado, expirar a preferência no MP (`MercadoPago::expirePreference`)
  para o link não aceitar outro pagamento. Falha ao expirar não desfaz a baixa (só loga sem dados sensíveis; o comando tenta de novo depois —
  marque com coluna/flag, ex.: `preference_expired_at` null = pendente de expirar).
- **Segunda aprovação vira ocorrência**: se chegar (webhook ou consulta) um pagamento `approved` do MP com o mesmo `external_reference` e
  `id` diferente do `mp_payment_id` já baixado, não mexer nos números; gravar o id extra (migration nova, ex.: `duplicate_mp_payment_ids` json)
  e `flagIssue(ISSUE_DUPLICATE)` (reabre se estava resolvida). A busca por referência (`findPaymentByReference`/sync) deve detectar mais de um
  aprovado. Texto no painel (pt_BR + en): "Pagamento repetido no mesmo link: devolva o pagamento nº X no Mercado Pago". Idempotente
  (o mesmo id extra não duplica nem reabre de novo).
- **Teto em todas as consultas do comando** `payments:sync-pending`: as consultas 1 (pendentes válidos) e 2 (substituídos/recusados de
  Checkout Pro na tolerância) passam a respeitar `--limit`, com rodízio justo (coluna nova `mp_checked_at`, ordenar `null` primeiro e depois
  mais antigo; gravar após cada consulta bem-sucedida ou não) para nenhum pagamento ficar sem consulta.
- **Webhook pega a trava do comprador**: `NumberPaymentSync::handleNotification` (e o caminho de aprovação usado pelo comando e pelo polling)
  usa `Cache::lock(NumberPayment::buyerLockKey(...))` com espera curta (`config('rifa.checkout_lock_wait_seconds')`). Sem trava no webhook →
  `MercadoPagoUnavailableException` (503, o MP reenvia); sem trava no comando → pula e tenta na próxima execução. A transação com
  `lockForUpdate` continua.
- Testes Feature: segunda aprovação no mesmo link vira `duplicate` com o id extra e não altera números; repetir a notificação não duplica;
  preferência expirada após aprovação (e nova tentativa quando falha); comando respeita `--limit` nas 3 consultas e faz rodízio;
  webhook com trava ocupada responde 503 sem mudar estado.
- **Pronto quando**: testes da etapa + `NumberPaymentSyncTest`, `NoDoubleChargeTest`, `OwnerWebhookAndTokensTest`,
  `CheckoutProInReviewTest`, `AutomaticReservationReleaseTest` verdes; pint ok; `npm run build` se mexer em JS/CSS.

## Etapa 10 — Pix pago no último segundo, token manual da mesma conta e revisão final

- **Pix no último segundo**: a reserva só é liberada depois de `expires_at` + tolerância (`config('rifa.pix_release_grace_minutes')`, env
  `RIFA_PIX_RELEASE_GRACE_MINUTES`, padrão 10). Antes de liberar, se o MP ainda disser `pending`, chamar `MercadoPago::cancelPayment` e só liberar
  quando a API confirmar `cancelled`/`expired`; se o cancelamento falhar ou o MP responder `approved`, não liberar (aprovado → dá baixa normal).
  Assim um Pix nunca é aprovado depois da liberação. A tela do colaborador continua mostrando o vencimento real do Pix (`expires_at`).
- **Token manual da mesma conta**: ao salvar um token manual (Access Token colado nas configurações), consultar `GET /users/me` com ele e gravar
  `mp_user_id` do dono; se a consulta falhar, recusar o token com mensagem (pt_BR + en) em vez de salvar sem id. `isFromOtherAccount` passa a
  comparar com esse id, então pendentes da mesma conta não aparecem como "outra conta". Backfill não é necessário (o comando de renovação ou o
  próximo salvamento preenche); se der, preencher no `mercadopago:refresh-tokens` quando faltar `mp_user_id`.
- Testes Feature: Pix com MP `pending` após o vencimento é cancelado e só então liberado; cancelamento com falha ou resposta `approved` não libera;
  dentro da tolerância não libera; token manual grava `mp_user_id` e pendente da mesma conta não é "outra conta"; token manual inválido é recusado.
- **Sobras da etapa 9**: `MercadoPago::searchPaymentsByReference` deve paginar (`offset`/`limit` do `/v1/payments/search`, com teto, ex.: 5 páginas)
  para nunca perder uma tentativa aprovada; teste dedicado para "estorno da tentativa principal com outra aprovada no mesmo link" (baixa pela outra,
  números mantidos) e, nesse caso, a ocorrência deve deixar claro que houve estorno de uma e a outra segue valendo (não `refunded_after_approval`
  genérico — use texto próprio, pt_BR + en).
- Fechar com a suíte completa (`php artisan test --compact`), pint e build. Riscos que sobrarem vão para RISCOS. Marcar `PRÓXIMA ETAPA: CONCLUÍDO`.
- **Pronto quando**: suíte verde exceto as falhas alheias conhecidas.
