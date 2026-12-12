# Modelo da rifa + configurações avançadas — Plano por etapas

> Executado pelo agente `executor-modelo`, **uma etapa por sessão**.
> Contexto entre sessões: apenas `.claude/modelo/ESTADO.md` (≤ 8 linhas) + "Contexto fixo" + "Decisões" + a seção da etapa.
> Nenhuma dependência nova está aprovada (Alpine, `@alpinejs/collapse` e `@alpinejs/mask` já existem).

## Objetivo

Novo card **4 · Modelo** no formulário de rifa (`/admin/sortition/create` e `/{id}/edit`) + botão
**"Mostrar / Esconder configurações avançadas"** com três cards (Limites e expiração · Dados obrigatórios · Opções de exibição),
inspirado no app.rifa.digital — e as opções passam a valer de verdade na página pública `/share/{shareCode}` e na API de reserva.
Vocabulário da UI: "rifa", "números", "colaborador" (não "campanha/cotas").

## Contexto fixo (não reexplorar)

- **Form admin:** `resources/templates/default/admin/modules/sortition/form.php` — `<form id="adm-raffle-form" class="adm-rform" x-data="raffleForm">`,
  seções `adm-card adm-fsection` com `header.adm-fsection__head > span.adm-fsection__step + h2.adm-fsection__title + p.adm-hint`
  (1 Prêmio · 2 Números e preço · 3 Sorteio), aside `adm-summary`, barra `adm-formbar`. Dados para o Alpine em
  `<script type="application/json" id="adm-raffle-form-data">{{data}}</script>`. Erros por campo: `{{err_x}}`, `{{inv_x}}`, `{{desc_x}}`.
  Classes prontas: `adm-field`, `adm-fgrid`, `adm-label`, `adm-input`, `adm-hint`, `adm-chip`, `adm-presets`, `adm-lock`, `adm-btn`.
- **Alpine do form:** `resources/js/admin/raffle-form.js` (componente `raffleForm`; doc do JSON na linha 5; `locked` = rifa com vendas).
  CSS em `resources/css/admin.css` (tokens em `:root`, dark mode já tratado — use só tokens).
- **Controller:** `app/Http/Controllers/Admin/RaffleController.php` — `store()` (~262), `formPage()` (~336, monta `$vars` + `$json`,
  loop de erros na linha ~371 com a lista de campos), `update()` (~463), `validateForm()` (~1313, `$request->validate([...])`),
  `duplicate()` (~288, copia campos da origem). `NUMBERS_MAX` é constante do controller.
- **Model:** `app/Models/Raffle.php` — `$fillable`, `casts()`, constantes `RESERVATION_MINUTES = 30` (hoje só informativo),
  `AVAILABLE 'D' / RESERVED 'R' / UNAVAILABLE 'I'`. Números ocupados em `raffle_numbers` (`RaffleNumber`: raffle_id, number, situation,
  customer_id, reserved_at). Factory `database/factories/RaffleFactory.php` (tem `withNumbers([...], situação, customerId)`).
  Migrations recentes no padrão `2026_11_29_*_add_..._to_raffles_table.php`.
- **Reserva (API pública):** `POST /api/v1/reserveNumbers/{shareCode}` → `V1Controller::reserveNumbers` (~108) com
  `App\Http\Requests\ReserveNumbersRequest` (`MAX_NUMBERS = 500`, guard `website`, 401 com `needs_register`) →
  `App\Services\RaffleNumbers::reserve($raffle, $customerId, $numbers, $keepOwn)` (insertOrIgnore, devolve `reserved/skipped`).
  Resposta traz `expires_at = now()->addMinutes(Raffle::RESERVATION_MINUTES)` (linha ~131).
- **Cadastro rápido:** `Website\CustomerController::fastRegister` (telefone + `username`; 422 com `needs_name` quando falta nome).
  `Customer` tem coluna `email` (fillable). Teste: `tests/Feature/FastRegisterTest.php`.
- **Liberação hoje:** só `NumberPayment` vencido é liberado (`SyncPendingNumberPayments`, agendado a cada 5 min em `routes/console.php`).
  **Reserva manual (sem pagamento automático) nunca expira** — o dono confirma/cancela no manage.
  Pix tem validade mínima de 30 min (`Website\CheckoutController::PIX_MIN_MINUTES`).
- **Gateway do dono:** `app(App\Services\Gateways\PaymentGateways::class)->forRaffle($raffle)` (ver `SharedController` ~151).
  `App\Services\MercadoPago` hoje usa e-mail de fallback quando o colaborador não tem e-mail (linhas ~100 e ~173).
- **Página pública:** `resources/templates/default/website/shared/{shared,shared_mobile,picker,checkout}.php`, JS `resources/js/raffle.js`.
  `picker.php` já tem **duas abas**: `pick` (grade) e `lucky` ("Surpresinha", sorteio no cliente via `addRandom()`; `PACKS = [1,5,10,20]`,
  `POPULAR_PACK = 5`, stepper `setQty`). Barra de progresso `rf-progress` em `shared.php` (~39) e `shared_mobile.php` (~52) — sempre visível.
  Dados vão para o JS por `SharedController` (passa `reservationMinutes`). Checkout = `raffleCheckout()` em `raffle.js` (~638).
- **i18n:** `{{t:grupo.chave}}` em templates; `lang/{pt_BR,en}/{admin,admin_js,raffle,raffle_js}.php` (ver CONVENÇÕES em `.claude/i18n/ESTADO.md`).
- **Testes existentes a reaproveitar:** `tests/Feature/Admin/RaffleFormTest.php`, `RaffleDuplicateTest.php`, `tests/Feature/ReserveNumbersTest.php`,
  `SharedRafflePageTest.php`, `AutomaticReservationReleaseTest.php`, `FastRegisterTest.php`.

## Decisões de arquitetura (valem para todas as etapas)

1. **Colunas individuais em `raffles`** (não JSON), todas com default que **mantém o comportamento atual** das rifas existentes:
   | coluna | tipo | default | significado |
   |---|---|---|---|
   | `selection_mode` | string(10) | `'pick'` | `pick` = mostrar os números · `random` = só quantidade, números sorteados pelo servidor |
   | `allow_random` | boolean | `true` | no modo `pick`, mostrar também a aba Surpresinha (hoje sempre aparece) |
   | `min_per_order` | unsignedInteger | `1` | mínimo de números por reserva |
   | `max_per_order` | unsignedInteger nullable | `null` | máximo por reserva (`null` = sem limite além do total e de `MAX_NUMBERS`) |
   | `reservation_minutes` | unsignedInteger nullable | `null` | expiração da reserva manual (`null` = sem expiração automática) |
   | `require_email` | boolean | `false` | exige e-mail do colaborador antes de reservar |
   | `show_progress` | boolean | `true` | barra de progresso + porcentagem |
   | `show_participants` | boolean | `false` | nº de participantes + compras na última hora |
   | `show_ranking` | boolean | `false` | top 3 compradores |
   Constantes no model: `MODE_PICK`, `MODE_RANDOM`, `EXPIRATION_OPTIONS = [null, 30, 60, 180, 360, 720, 1440]` (mínimo 30 por causa do Pix).
2. **"Esconder cotas premiadas" e "Acesso por país" ficam fora** — o projeto não tem prêmios instantâneos nem restrição geográfica.
3. **Modo travado com vendas:** se a rifa tem números vendidos/reservados (`locked` do form), `selection_mode` não muda (mesmo padrão de quantidade/preço,
   com `adm-lock` explicando). Limites, expiração e exibição continuam editáveis.
4. **Regras valem no servidor**, o cliente só espelha: min/max e modo validados em `ReserveNumbersRequest`/`V1Controller`; no modo `random`
   o cliente **não envia números**, envia `quantity` para um endpoint novo e o servidor escolhe livres ao acaso.
5. **E-mail com Mercado Pago:** se o gateway da rifa é Mercado Pago, o form mostra o aviso
   "Ao usar o Mercado Pago, o e-mail do colaborador é obrigatório" e o toggle fica **ligado e travado**; o controller grava `require_email = true`.
   Rifas antigas não mudam até serem salvas de novo.
6. **Expiração:** só libera reservas **sem `NumberPayment` vivo** (pendente/em análise) — pagamento automático continua com as regras atuais.
   Mostrar ao colaborador o prazo real (`expires_at`) quando houver; quando `null`, manter o texto atual.
7. Leitura dos campos num só lugar: métodos no model (`isRandomMode()`, `allowsRandomPick()`, `maxPerOrder(): int` = menor entre
   `max_per_order`, `total_numbers` e `ReserveNumbersRequest::MAX_NUMBERS`, `reservationExpiresAt(): ?Carbon`).
8. i18n pt_BR **e** en em todo texto novo; tokens de cor, nunca hex solto; acessível (radio cards = `role="radiogroup"`/inputs reais, toggles = `role="switch"`).

## Etapa 1 — Banco, model e persistência no form (backend)

- Migration `add_model_settings_to_raffles_table` com as colunas da Decisão 1 (+ `down()`).
- `Raffle`: fillable, casts (booleans/integers), constantes e métodos da Decisão 7. `RaffleFactory`: estados `randomMode()`,
  `withLimits(min, max)`, `withExpiration(minutes)`.
- `RaffleController::validateForm`: `selection_mode` in:pick,random · `allow_random`/`require_email`/`show_*` boolean (checkbox ausente = false;
  normalize antes de validar) · `min_per_order` integer ≥1 · `max_per_order` nullable integer ≥ `min_per_order` e ≤ total · `reservation_minutes`
  nullable in:`EXPIRATION_OPTIONS`. Mensagens em pt_BR/en.
- `store/update`: gravar; na edição com `locked`, ignorar `selection_mode` enviado. Forçar `require_email` quando gateway é Mercado Pago (Decisão 5).
  `duplicate()` copia as novas colunas. `formPage()`: valores (old → rifa → default) em `$vars` e no `$json` (+ `mercadoPago: bool`);
  incluir os campos novos na lista do loop de erros.
- Testes em `RaffleFormTest`/`RaffleDuplicateTest`: cria com defaults, cria com tudo preenchido, max < min falha, max > total falha,
  modo não muda com vendas, MP força e-mail, duplicar copia.
**Pronto quando:** `php artisan test --compact tests/Feature/Admin` verde, pint ok.

## Etapa 2 — Card "Modelo" e configurações avançadas no painel (front)

- `form.php`: nova seção **4 · Modelo** (`aria-labelledby="sec-model"`) depois de "Sorteio":
  - dois **radio cards** (`input type=radio name=selection_mode` visualmente escondido + `label` card):
    "Mostrar os números" com mini-grade de exemplo (≈ 4×3 células: livre/escolhido/reservado/pago com as cores de status) e
    "Aleatório" com chips `+1 +5 +10 +20` de exemplo; texto curto em cada um. Bloqueado com `adm-lock` quando `locked`.
  - toggle **"Permitir escolha aleatória"** (`allow_random`), só visível no modo `pick`, hint "O colaborador escolhe a quantidade e o sistema sorteia
    os números, respeitando o mínimo e o máximo por reserva".
  - botão `adm-btn` ghost **"Mostrar / Esconder configurações avançadas"** (`aria-expanded`, ícone chevron), fechado por padrão;
    abre sozinho se houver erro em campo avançado. Conteúdo com `x-collapse`:
    - card **Limites e expiração**: mínimo, máximo (hint dinâmico "Até N, o total da rifa"), select de expiração
      ("Sem expiração automática", 30 min, 1 h, 3 h, 6 h, 12 h, 24 h) com hint explicando que pagamento em andamento não é liberado.
    - card **Dados obrigatórios para reserva**: toggle E-mail; aviso âmbar (`--st-pending`) do Mercado Pago quando `mercadoPago`, toggle travado.
    - card **Opções de exibição**: toggles barra de progresso, participantes (hint "quantos participam e compras na última hora"), top 3 ranking.
  - Toggles: `<input type=checkbox role=switch>` reais com `value=1` (ou hidden `0` antes) para o POST.
- `raffle-form.js`: estado `mode`, `allowRandom`, `advancedOpen`, `min`, `max` (clamp ao total; max ≥ min), atualizar doc do JSON.
- Card **Resumo** (aside): linha "Modelo: Mostrar os números / Aleatório" + "Limite por reserva: 1–20" quando houver.
- `admin.css`: `.adm-choice` (radio card com estado `:checked`/foco visível), `.adm-minigrid`, `.adm-switch` (reaproveitar se já existir), mobile sem rolagem horizontal.
- i18n `admin.raffle_form.model.*` / `admin.raffle_form.advanced.*` em pt_BR e en.
- Teste: página de criação/edição contém a seção e os nomes dos campos; `AdminIconsTest` continua verde.
**Pronto quando:** testes de admin verdes, `npm run build` ok, form salva e reabre com os valores (conferir manualmente o colapso).

## Etapa 3 — Regras na reserva (API)

- `ReserveNumbersRequest`/`V1Controller::reserveNumbers`: recusar quando a rifa está em modo `random` (422, mensagem traduzida);
  validar `count(numbers)` entre `min_per_order` e `maxPerOrder()` **somando o que o colaborador já tem reservado nessa rifa** para o máximo.
- Endpoint novo `POST /api/v1/reserveRandom/{shareCode}` (`quantity` integer, mesmas regras de auth/limite): escolhe livres ao acaso no servidor
  (amostra de números livres não presentes em `raffle_numbers`; tentar de novo os que derem conflito no `insertOrIgnore`, até 3 rodadas),
  resposta no **mesmo formato** de `reserveNumbers` (reaproveitar o trecho que monta a resposta). Vale para modo `random` e para `allow_random`.
- `require_email`: se o colaborador logado não tem e-mail, 422 com `needs_email: true`. `fastRegister` aceita `email` opcional (validado, único se
  a coluna for unique — conferir) e grava/atualiza o do colaborador logado.
- `expires_at` da resposta = `$raffle->reservationExpiresAt()` (null quando sem expiração).
- Testes em `ReserveNumbersTest` (min, max com reservas anteriores, modo random bloqueia escolha manual, `reserveRandom` sem repetir número
  e respeitando limites, needs_email) e `FastRegisterTest` (email).
**Pronto quando:** `ReserveNumbersTest`, `FastRegisterTest` e testes de pagamento existentes verdes.

## Etapa 4 — Expiração automática das reservas

- Comando `raffles:release-expired-reservations`: para rifas ativas com `reservation_minutes` não nulo, apaga de `raffle_numbers` as linhas
  `situation = R` com `reserved_at < now() - reservation_minutes` **e sem `NumberPayment` pendente/em análise** que contenha o número
  (reaproveitar `RaffleNumbers::release`). Em lotes (`chunkById`), log/info com o total liberado.
- Agendar em `routes/console.php` a cada 5 min `withoutOverlapping()`.
- `SharedController`/`RaffleController::manage`: trocar `Raffle::RESERVATION_MINUTES` pelo valor da rifa (manter o texto "sem expiração" quando null).
- Testes: libera vencida, mantém dentro do prazo, mantém com pagamento vivo, ignora rifa sem expiração e rifa encerrada.
**Pronto quando:** teste novo + `AutomaticReservationReleaseTest` verdes.

## Etapa 5 — Página pública respeita o modelo e as opções

- `SharedController` passa ao JS: `mode`, `allowRandom`, `minPerOrder`, `maxPerOrder`, `requireEmail`, `showProgress`.
- `picker.php`/`raffle.js`:
  - modo `random`: sem abas e sem grade — só o painel Surpresinha (pacotes filtrados por min/max, stepper com limites) chamando `reserveRandom`
    no checkout (o carrinho guarda a **quantidade**, não números; ajustar barra fixa/resumo para "N números").
  - modo `pick` + `allow_random = false`: esconder a aba Surpresinha.
  - limites no carrinho: não deixa passar do máximo (toast explicando), botão de reservar desabilitado abaixo do mínimo com dica.
- Checkout: passo de **e-mail** no drawer quando `requireEmail` e a API devolver `needs_email` (ou o colaborador não tem e-mail).
- `show_progress = false`: não renderizar `rf-progress-wrap` em `shared.php` e `shared_mobile.php`.
- i18n `raffle.*`/`raffle_js.*` pt_BR e en.
- Testes em `SharedRafflePageTest`: modo random sem grade, aba escondida, barra escondida, dados no JSON.
**Pronto quando:** testes verdes, `npm run build` ok.

## Etapa 6 — Participantes e top 3 ranking (recursos novos)

- `show_participants`: "X participantes" (colaboradores distintos com números pagos) + "Y compras na última hora" (pagamentos aprovados/confirmados na
  última hora — usar `NumberPayment.paid_at` e confirmações manuais; conferir a fonte mais confiável). Bloco discreto abaixo da barra.
- `show_ranking`: top 3 colaboradores por quantidade de números pagos, com **primeiro nome** (`shortName()`) e quantidade — nunca telefone/e-mail.
  Empate: quem comprou primeiro. Esconder o bloco se não houver vendas.
- Consultas agregadas numa classe de serviço (ex.: `App\Services\RafflePublicStats`), uma query cada, cache curto (60 s) por rifa.
- Testes: contagem, última hora, ranking ordenado sem dados sensíveis, blocos ausentes quando desligados.
**Pronto quando:** testes verdes, build ok.

## Etapa 7 — QA final

- Rodar `php artisan test --compact` inteiro, `npm run build`, pint.
- Conferir textos pt_BR/en, dark mode e mobile (360px) do card Modelo e das avançadas; foco/teclado nos radio cards e toggles.
- Conferir rifas antigas (defaults) idênticas ao comportamento anterior.
**Pronto quando:** suíte verde e checklist sem pendências.
