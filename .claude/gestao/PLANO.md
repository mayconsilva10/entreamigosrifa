# Painel de Gestão da Plataforma (`/gestao`) — Plano por etapas

> Executado pelo agente `executor-gestao`, **uma etapa por sessão**.
> Contexto entre sessões: apenas `.claude/gestao/ESTADO.md` (≤ 8 linhas) + "Contexto fixo" + "Decisões" + a seção da etapa.
> Objetivo: dar ao **dono da plataforma** (não ao dono da rifa) uma tela para gerenciar todo o sistema:
> donos de rifa, rifas, dinheiro (tarifas de liberação + pagamentos de números), configurações, operação e equipe.
> Nenhuma dependência nova está aprovada. Precisou de pacote → registrar em PENDÊNCIAS e seguir sem ele.

## Contexto fixo (não reexplorar)

- `/admin` = painel do **dono da rifa** (guard `admin`, tabela `customers`). `/share/*` = colaborador (guard `website`, mesma tabela).
  Não existe hoje nenhum papel de administrador da plataforma.
- Base do painel: `app/Http/Controllers/Admin/PanelController.php` (`renderMaster`, `panel`, `modules`, `pagination`, `success/danger`,
  `statusMessage`), templates `LegacyView` em `resources/templates/default/admin/**` (`__master.php`, `panel.php`, `menu/{sidebar,topbar,bottom}`,
  `components/{kpi,badge,empty_state,page_header,table_toolbar,pagination,confirm_modal,toasts,flash,notice}.php`).
  Tema `resources/css/admin.css` (tokens, dark mode, tabela→card no mobile), JS `resources/js/admin.js` (Alpine, `SCREENS` com import dinâmico,
  `$store.toast`, `$store.confirm`, `x-copy`, countUp). Helper de status/formatos: `app/Support/AdminUi.php`. Dinheiro: `App\Support\Money`, `$raffle->formatMoney()`.
- Modelos: `Customer` (MP OAuth: `mp_*`, `hasMercadoPagoConnected`, `hasMercadoPagoTokenError`, `disconnectMercadoPago`, `settingsArray`),
  `Raffle` (`STATUS_AWAITING_PAYMENT=1/ACTIVE=2/FINISHED=3`, `withNumberCounts`, `numberCounts`, `currency`, `winners` JSON),
  `RaffleNumber` (situação D/R/I), `NumberPayment` (pix/checkout_pro; status pending/approved/rejected/expired/superseded/refunded;
  `issue` numbers_taken/raffle_closed/duplicate/refunded_after_approval/chargeback/amount_mismatch; `scopeWithIssue`, `scopeInReview`, `resolveIssue`),
  `Transaction` (tarifa de liberação paga à plataforma: `gateway`, `gateway_reference`, `status`, `payload`), `PlatformSetting` (id=1:
  `price_per_number`, `release_fee_minimum`, `release_fee_cap_percent`; `releaseFee()`, fallback `config/rifa.php`).
- Serviços: `MercadoPago` (token da plataforma em `config/services.php`; `getPayment`, `syncApprovedPayment`, `approveRaffle`, `releaseAmount`),
  `NumberPaymentSync` (`sync`, `syncPendingOf`), `AdminDashboard`, `AdminPaymentHistory`, `AdminRafflePayments`.
  Agendados (`routes/console.php`): `payments:sync-pending` (5 min), `mercadopago:refresh-tokens` (diário).
- Middleware/rotas: `bootstrap/app.php` (`redirectGuestsTo` só conhece `admin*` e `/`), `routes/web.php`.
- Testes: PHPUnit, `tests/Feature/Admin/*`, `tests/Unit/AdminUiTest.php`, `tests/Unit/AdminIconsTest.php` (todo `bi-*` usado tem que existir no Bootstrap Icons local).
- i18n: `{{t:grupo.chave}}` (convenções em `.claude/i18n/ESTADO.md`), sempre pt_BR **e** en.

## Decisões de arquitetura (valem para todas as etapas)

1. **Usuários separados dos donos de rifa.** Tabela nova `platform_admins` (name, email único, password, role, `two_factor_secret` cifrado,
   `two_factor_confirmed_at`, `last_login_at`, `last_login_ip`, `disabled_at`, remember_token, timestamps) + model `PlatformAdmin`
   + guard `platform` com provider próprio. Um login de dono **nunca** dá acesso à gestão, e vice-versa.
   Primeiro usuário criado só por comando: `php artisan platform:create-admin` (sem cadastro público).
2. **URL secreta e configurável.** Prefixo em `config/rifa.php` → `platform_path` = `env('PLATFORM_PATH')`. Fora do ambiente `local`, se não houver
   valor no `.env`, as rotas da gestão **não são registradas** (falha fechada). Em produção, use um caminho difícil de adivinhar (ex.: `g-7f3k9q2m`).
   O padrão `gestao` vale só no ambiente local. Rotas nomeadas `platform.*`, grupo `auth:platform` + middleware `EnsurePlatformAdminIsActive` + throttle no login.
   Visitante sem login em qualquer rota da gestão, exceto a de login, recebe **404** e não é redirecionado (o redirect mostraria que o painel existe).
   `redirectGuestsTo` **não** passa a conhecer o prefixo da gestão.
9. **Invisível para buscadores e para quem procura o painel** (vale para todas as rotas da gestão, inclusive login e erros):
   - Middleware `PreventIndexing` no grupo inteiro: cabeçalho `X-Robots-Tag: noindex, nofollow, noarchive, nosnippet`,
     `Cache-Control: no-store, private`, `Referrer-Policy: no-referrer` (o caminho secreto não vaza no Referer de links externos).
   - `<meta name="robots" content="noindex, nofollow, noarchive">` no `<head>` de todas as telas.
   - **Nunca** citar o caminho em `public/robots.txt`, no sitemap, em links do site/`/admin`, em e-mails para donos, em mensagens de erro ou em JS público.
     Os assets da gestão vêm do mesmo bundle do `/admin` (o build não pode conter o caminho).
   - Login: mensagem genérica ("e-mail ou senha inválidos"), throttle por IP+e-mail, sem "esqueci a senha" público (a redefinição é feita por outro Owner ou por comando).
   - Opcional por `.env`: `PLATFORM_ALLOWED_IPS` (lista). Se estiver preenchido, IP fora da lista recebe 404.
3. **Papéis com Gates** (`app/Providers/AppServiceProvider.php`), enum `App\Enums\PlatformRole`: `Owner` (tudo, inclusive equipe e configurações),
   `Finance` (financeiro + leitura), `Support` (donos/rifas: ler, bloquear, redefinir senha; sem dinheiro nem configurações).
   Toda rota de escrita passa por `can:` e todo botão some quando não pode.
4. **Reaproveitar o visual do `/admin`, sem duplicar.** Extrair da `PanelController` o que é genérico para um trait/base
   (`App\Http\Controllers\Concerns\RendersPanel` ou classe abstrata `BasePanelController`): `renderMaster`, `pagination`, alertas, menu.
   `Admin\PanelController` e o novo `Platform\PlatformController` herdam dela. Templates novos em
   `resources/templates/default/platform/modules/**`, reaproveitando `admin/components/*` e o shell `admin/panel.php`
   (com variável para a marca "Gestão" e cor de destaque diferente via `[data-area=platform]` no `<body>`, para ninguém confundir os painéis).
   CSS/JS: mesmos `admin.css`/`admin.js`; telas novas entram em `SCREENS`.
5. **Toda ação de escrita é auditada.** Tabela `platform_audit_logs` (platform_admin_id, action, subject_type, subject_id, `changes` JSON antes/depois,
   ip, user_agent, created_at) + serviço `App\Services\PlatformAudit::record()`. Ação sem registro de auditoria não passa na revisão.
6. **Consultas em serviços** `App\Services\Platform\*` (um por tela: `PlatformDashboard`, `PlatformCustomerList`, `PlatformRaffleList`, `PlatformFinance`…),
   paginação no servidor (`?q=&status=&page=`), sem N+1 (`withCount`/`withSum`/`withNumberCounts`), índices novos quando a lista filtrar por coluna sem índice.
7. **Dados pessoais (LGPD):** listas mostram e-mail/telefone mascarados (`ma***@gmail.com`, `(18) 9****-4115`); o dado completo aparece só no detalhe.
   Tokens do Mercado Pago **nunca** aparecem na gestão (só "conectado / erro / desde").
8. **Regras de negócio novas ficam no model**, testadas: `Customer::isBlocked()`, `Raffle::isSuspended()`. Bloqueio e suspensão usam colunas
   `blocked_at`/`blocked_reason` (customers) e `suspended_at`/`suspended_reason` (raffles), nunca apagam dados.

---

## Etapa 1 — Fundação: usuários da gestão, login e shell

- Migrations `platform_admins` e `platform_audit_logs`; model `PlatformAdmin` + factory (estados `finance()`, `support()`, `disabled()`); enum `PlatformRole`.
- Guard/provider `platform` em `config/auth.php` (+ broker de senha `platform_admins`). `config/rifa.php` → `platform_path`.
- Comando `platform:create-admin {email} {--name=} {--role=owner}` (pede a senha por prompt oculto ou gera e mostra uma vez).
- `Platform\LoginController` (mostrar, entrar, sair) com throttle 5/min por e-mail+IP, registro de `last_login_*` e auditoria `login`/`login_failed`.
- Base de renderização extraída (decisão 4), `Platform\PlatformController`, menu da gestão (Painel, Donos, Rifas, Financeiro, Pagamentos, Configurações, Operação, Equipe — itens sem Gate somem), topbar com nome/papel e "Sair".
- Página `/gestao` vazia com `page_header` ("Painel") só para provar o shell.
- `PlatformAudit` service + Gates dos papéis.
- Middleware `PreventIndexing`, 404 para visitante sem login, rotas não registradas sem `PLATFORM_PATH` fora de `local`, `PLATFORM_ALLOWED_IPS` (decisões 2 e 9).
- **Pronto quando:** testes de feature: login ok/errado/throttle/desativado; visitante e dono de rifa logado em `admin` recebem **404** na gestão; admin da gestão não entra no `/admin`;
  login e telas internas têm `X-Robots-Tag` e meta `noindex`; `robots.txt` e o build (`public/build`) não contêm o prefixo; IP fora da lista → 404;
  comando cria usuário; `php artisan test` e `npm run build` passam; `/admin` sem mudança visual.

## Etapa 2 — Painel (dashboard da plataforma)

- `PlatformDashboard` com período (7/30/90 dias, `?period=`) e KPIs com variação vs período anterior:
  receita de tarifas (`transactions` aprovadas), volume dos donos (soma de `number_payments` aprovados, por moeda), rifas criadas / liberadas / finalizadas,
  rifas aguardando pagamento há mais de 3 dias, novos donos, donos com MP conectado (%), **alertas**: pagamentos com `issue` aberto, donos com `mp_token_error_at`,
  pagamentos `in_review` antigos.
- Gráfico de barras diário (receita de tarifas) em SVG/CSS puro, sem biblioteca; listas curtas "Últimas rifas liberadas" e "Últimos donos".
- Cada alerta é um link para a lista já filtrada (Etapas 3–6).
- **Pronto quando:** teste do serviço com factories (somas por período, por moeda, contagens) + teste HTTP por papel; consultas ≤ 15 por página (assert com `DB::listen` no teste).

## Etapa 3 — Donos de rifa

- Migration `customers.blocked_at`, `blocked_reason`. `Customer::isBlocked()`; login do `/admin` e do Google recusam bloqueado (mensagem traduzida);
  sessão já aberta cai no próximo request (middleware no grupo `auth:admin`).
- Lista: busca (nome, e-mail, telefone, id), filtros em chips com contagem (todos, com rifa ativa, MP conectado, MP com erro, sem MP, bloqueados),
  colunas: nome, contato mascarado, rifas (total/ativas), volume aprovado, MP, cadastro, último acesso. Ordenação por cadastro/volume.
- Detalhe: dados completos, status MP (sem tokens), rifas do dono, últimos pagamentos de números, tarifas pagas, linha do tempo da auditoria sobre ele.
- Ações (com `$store.confirm` + motivo obrigatório quando destrutiva): bloquear/desbloquear, enviar link de redefinição de senha,
  desconectar Mercado Pago, editar nome/e-mail/telefone.
- **Entrar como dono** (só `Owner`): loga no guard `admin` como o dono, faixa fixa "Você está vendo como Fulano — Voltar para a gestão", auditado com início/fim;
  nessa sessão, ações de dinheiro e senha do dono ficam bloqueadas.
- **Pronto quando:** testes: filtros/busca, bloqueio impede login e desloga, Support não vê "entrar como", auditoria gravada com antes/depois, máscara nas listas.

## Etapa 4 — Rifas (todas da plataforma)

- Migration `raffles.suspended_at`, `suspended_reason`. `Raffle::isSuspended()`: página pública mostra aviso "Rifa indisponível", não aceita reserva nem pagamento
  (`MercadoPago::isPayableRaffle/acceptsNumberPayments` e reserva passam a checar); dono vê o motivo no `/admin`.
- Lista: busca (título, código, dono), chips por status (aguardando liberação, ativa, finalizada, suspensa) + "sorteio vencido e não finalizado",
  colunas: título, dono, preço/moeda, vendidos/reservados/total (barra), arrecadado, data do sorteio, status.
- Detalhe: dados, mapa resumido dos números, pagamentos da rifa, tarifas, ganhadores, link para a página pública e para "entrar como" o dono nessa rifa.
- Ações: **liberar manualmente** (cortesia ou pagamento por fora — cria `Transaction` `gateway=manual`, `status=approved`, motivo no payload), suspender/reativar,
  forçar finalização, excluir (só sem pagamentos aprovados; senão bloqueado com explicação).
- **Pronto quando:** testes: suspensão bloqueia reserva/Pix/Checkout Pro, liberação manual muda status e aparece no financeiro, exclusão protegida, auditoria.

## Etapa 5 — Financeiro (tarifas de liberação = receita da plataforma)

- Lista de `transactions`: período, status, gateway (mercadopago/manual), busca por rifa/dono/id do MP; totais no topo (aprovado, pendente, estornado).
- Detalhe: dados da rifa e do dono, `payload` resumido (status, método, data, valor) — nunca o JSON cru inteiro na tela.
- Ações (`Finance`/`Owner`): **conferir no Mercado Pago** (`getPayment` com token da plataforma; atualiza status e libera a rifa se aprovado, igual ao webhook),
  marcar como estornado manualmente.
- Exportar CSV do período (stream, `StreamedResponse`, colunas traduzidas, valores com ponto decimal).
- **Pronto quando:** testes com `Http::fake` para conferir (aprovado → rifa liberada; recusado → nada muda), CSV com cabeçalho e linhas certos, Support recebe 403.

## Etapa 6 — Pagamentos de números (todos os donos)

- Lista global de `number_payments`: chips (pendentes, aprovados, em análise, com problema, estornados, expirados), filtros por método, dono, rifa, período.
- Fila **"Precisa de atenção"**: `issue` aberto de todos os donos, ordenado pelo mais antigo, com explicação de cada `issue` (reaproveitar textos já existentes do `/admin`).
- Ações: sincronizar agora (`NumberPaymentSync::sync`, throttle), marcar problema como resolvido (`resolveIssue` + auditoria). Nada de reembolso pela gestão
  (o dinheiro está na conta do dono — só orientar).
- **Pronto quando:** testes com `Http::fake`: sincronizar aprova/expira, resolver grava auditoria, filtros corretos.

## Etapa 7 — Configurações da plataforma

- Tela de tarifa: `price_per_number`, `release_fee_minimum`, `release_fee_cap_percent`, com **simulador ao vivo** (mesma regra de `PlatformSetting::releaseFeeRule()`)
  e "esta mudança vale para rifas criadas a partir de agora" (confirmar que rifas aguardando pagamento usam o valor calculado na hora — documentar o comportamento real na tela).
- Migration para mover para `platform_settings` o que hoje só muda por `.env`: `support_url`, `pix_reservation_minutes` (mín. 30), aviso global opcional
  (texto + tipo + liga/desliga) exibido no `/admin` e no site. Leitura continua com fallback em `config/rifa.php`; cache de 1 min invalidado ao salvar.
- Só `Owner` edita; histórico das mudanças vem da auditoria (antes/depois).
- **Pronto quando:** testes: validação (negativos, teto > 100), simulador e `releaseFee()` concordam (teste com os mesmos casos), aviso aparece/some.

## Etapa 8 — Operação (saúde do sistema)

- Cartões de saúde: última execução de `payments:sync-pending` e `mercadopago:refresh-tokens` (gravar `cache()->put('platform.heartbeat.<cmd>', now())` no fim de cada comando;
  vermelho se atrasado > 2× o intervalo), `failed_jobs` (contagem + lista com reenviar/apagar), credenciais do MP da plataforma configuradas (sim/não), modo debug ligado em produção (alerta).
- Botões: rodar sincronização de pendentes agora, renovar tokens agora (fila/síncrono com throttle, resultado em toast).
- Últimos erros do `laravel.log` (só nível error+, últimas 50 linhas, sem dados sensíveis — mascarar tokens/e-mails com regex).
- **Pronto quando:** testes: heartbeat atrasado gera alerta, botões chamam os comandos (`Artisan::shouldReceive` ou fake), log mascarado.

## Etapa 9 — Equipe, segurança e auditoria

- Equipe (só `Owner`): listar, convidar (cria usuário + link para definir senha, de uso único e que expira em 24h; o e-mail não leva o caminho completo no assunto), mudar papel, desativar; não permite desativar/rebaixar o último `Owner`.
- Minha conta: trocar senha, **2FA TOTP** obrigatório para `Owner` (se precisar de pacote como `pragmarx/google2fa`, pedir aprovação — registrar em PENDÊNCIAS e implementar sem 2FA),
  sessões: sair de todos os dispositivos.
- Tela de auditoria: filtros por usuário, ação, tipo de objeto, período; detalhe com diff antes/depois.
- Tempo de inatividade da sessão da gestão menor (ex.: 30 min) e cookie separado se possível.
- **Pronto quando:** testes: regra do último Owner, convite, filtros da auditoria, sessão expira.

## Etapa 10 — Acabamento e QA

- Revisão de todas as telas: estados vazios, carregando, erro; mobile 360px (tabela→card, sem rolagem horizontal), dark mode, foco/teclado, i18n completo pt_BR/en.
- `AdminIconsTest` cobre também `resources/templates/default/platform/**`.
- Seeder de demonstração (`PlatformDemoSeeder`, não roda no `DatabaseSeeder` por padrão) com donos, rifas e pagamentos em todos os estados.
- Rodar `php artisan test`, `npm run build`, `vendor/bin/pint --dirty`; checklist de segurança: toda rota `platform.*` com `auth:platform` e `PreventIndexing` (teste que varre `Route::getRoutes()`), toda rota de escrita com `can:` e auditoria,
  `grep` do prefixo em `public/`, `resources/js`, `lang/` e templates do site/`/admin` sem resultado.
- **Pronto quando:** suíte inteira verde, build ok, checklist marcado em PENDÊNCIAS do ESTADO (o que ficar para QA manual).
