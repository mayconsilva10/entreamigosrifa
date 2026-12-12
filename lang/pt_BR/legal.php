<?php

/*
| Páginas legais (/terms-of-service e /privacy-policy), renderizadas pelo HomeController.
| Cada seção: id (âncora), title, paragraphs[] e items[] opcionais. Texto puro (o controller escapa).
| :fee é a tarifa por número já formatada (ex.: R$ 0,10); :limits é a frase com o mínimo e o teto ativos (site.pricing.limits_*), ou vazio.
*/
return [
    'on_this_page' => 'Nesta página',
    'summary_title' => 'Resumo em linguagem simples',
    'summary_note' => 'O resumo ajuda a entender, mas vale o texto completo abaixo.',
    'back_top' => 'Voltar ao topo',
    'contact_title' => 'Ficou alguma dúvida?',
    'contact_text' => 'Fale com a gente pelo suporte. Respondemos por ordem de chegada.',
    'contact_cta' => 'Falar com o suporte',
    'see_also' => 'Veja também',

    'terms' => [
        'meta_title' => 'Termos de serviço | Entre Amigos Rifa',
        'meta_description' => 'Regras para criar e participar de rifas entre amigos no Entre Amigos Rifa: cadastro, tarifa, pagamentos, sorteio, cancelamento e reembolso.',
        'eyebrow' => 'Legal',
        'title' => 'Termos de serviço',
        'intro' => 'Ao criar uma conta de organizador ou participar de uma ação entre amigos no Entre Amigos Rifa, você declara ter lido e aceitado estes termos.',
        'summary' => [
            ['icon' => 'bi-person-check', 'text' => 'Só maiores de 18 anos podem criar ou participar de rifas.'],
            ['icon' => 'bi-cash-coin', 'text' => 'Não há mensalidade: o organizador paga :fee por número, uma única vez, para liberar a rifa.'],
            ['icon' => 'bi-wallet2', 'text' => 'Não recebemos, não guardamos e não repassamos o dinheiro dos números: o pagamento cai direto na conta do organizador no Mercado Pago ou no Asaas.'],
            ['icon' => 'bi-people', 'text' => 'Participe só de rifas de quem você conhece e confia. Quem define as regras do sorteio é o organizador.'],
        ],
        'sections' => [
            [
                'id' => 'cadastro',
                'title' => 'Do cadastro',
                'paragraphs' => [
                    'Após se cadastrar, o usuário pode criar e/ou participar de ações entre amigos, popularmente conhecidas como rifas, para arrecadar fundos para causas sociais ou pessoais.',
                    'Para usar o Entre Amigos Rifa é preciso ter 18 anos completos. O usuário se compromete a seguir estes termos, sob pena de ter a conta suspensa temporária ou definitivamente, ficando impedido de participar de ações.',
                ],
            ],
            [
                'id' => 'taxas',
                'title' => 'Das taxas e tarifas',
                'paragraphs' => [
                    'É cobrada uma tarifa de :fee por número gerado no sistema, paga uma única vez pelo organizador para liberar a rifa. :limits Não há mensalidade, e nenhum valor é descontado do que o organizador recebe pela venda dos números.',
                    'A tarifa da plataforma é o único valor que o Entre Amigos Rifa recebe. Ela é paga pelo organizador, à parte, e nunca sai do dinheiro dos participantes.',
                    'Os pagamentos dos números são processados pelo intermediador de pagamento escolhido pelo organizador (Mercado Pago ou Asaas). As tarifas desses intermediadores seguem as condições da conta de cada organizador.',
                ],
            ],
            [
                'id' => 'recebimento',
                'title' => 'Do recebimento de pagamentos: a plataforma não retém dinheiro',
                'paragraphs' => [
                    'O Entre Amigos Rifa é apenas uma ferramenta de organização de rifas. Não é banco, instituição de pagamento nem intermediador financeiro, e não recebe, não guarda, não retém, não custodia nem repassa nenhum valor pago pelos números.',
                    'Quando o participante paga, por Pix ou por outro meio, o pagamento é feito direto na conta do organizador no Mercado Pago ou no Asaas, que o próprio organizador conectou à plataforma. O dinheiro nunca passa por uma conta do Entre Amigos Rifa, e por isso a plataforma não tem como bloquear, segurar, sacar ou liberar esses valores.',
                    'A plataforma só consulta o intermediador para saber se o pagamento foi aprovado e, assim, confirmar automaticamente os números do participante.',
                    'Prazos de liberação do saldo, bloqueios cautelares, análises de segurança, estornos e contestações (chargebacks) são decididos pelo intermediador de pagamento, conforme o contrato dele com o organizador. Dúvidas sobre esses pontos devem ser tratadas com o organizador ou com o intermediador.',
                ],
            ],
            [
                'id' => 'criacao',
                'title' => 'Da criação das ações entre amigos',
                'paragraphs' => [
                    'Qualquer usuário com conta ativa pode criar ações entre amigos, desde que respeite estes termos.',
                    'As informações e imagens usadas na ação são de inteira responsabilidade de quem a criou, isentando o Entre Amigos Rifa de problemas decorrentes da participação nela. Cabe ao organizador cumprir a legislação aplicável à sua ação, inclusive obter autorizações quando forem exigidas.',
                    'O Entre Amigos Rifa recomenda que todos participem apenas de ações cujos responsáveis sejam pessoas conhecidas, com quem tenham relação de confiança.',
                ],
            ],
            [
                'id' => 'participacao',
                'title' => 'Da participação nas rifas',
                'paragraphs' => [
                    'Qualquer pessoa maior de 18 anos pode participar das ações disponíveis.',
                    'O Entre Amigos Rifa não faz mediação de disputas entre o criador da ação e os participantes: tudo deve ser tratado diretamente entre as partes. Cabe ao Entre Amigos Rifa apenas suspender, temporária ou definitivamente, uma conta ou ação que viole estes termos.',
                ],
            ],
            [
                'id' => 'ganhador',
                'title' => 'Da definição do ganhador',
                'paragraphs' => [
                    'Os ganhadores são definidos pelos critérios do organizador, informados na página da rifa. Por isso reforçamos: antes de comprar números, conheça o organizador do sorteio.',
                    'O Entre Amigos Rifa apenas fornece a plataforma e o serviço de gerenciamento da rifa.',
                ],
            ],
            [
                'id' => 'cancelamento',
                'title' => 'Do cancelamento da rifa',
                'paragraphs' => [
                    'O Entre Amigos Rifa pode, sem aviso prévio, cancelar qualquer ação que viole um ou mais destes termos.',
                    'O organizador pode cancelar a própria ação pela tela de edição. Somente ações ativas podem ser canceladas; ações finalizadas, não.',
                ],
            ],
            [
                'id' => 'reembolso',
                'title' => 'Do reembolso',
                'paragraphs' => [
                    'O reembolso de números ocorre exclusivamente em caso de cancelamento da ação. Se a ação não foi cancelada, nem o organizador nem o Entre Amigos Rifa são obrigados a reembolsar participantes, seja a compra presencial ou on-line.',
                    'Como o dinheiro vai direto para a conta do organizador, é dele a responsabilidade de devolver os valores recebidos, presencialmente ou pelo intermediador de pagamento (Mercado Pago ou Asaas). O Entre Amigos Rifa não tem posse desses valores e, por isso, não faz reembolsos de números. O reembolso não inclui taxas e tarifas cobradas no ato da compra.',
                ],
            ],
            [
                'id' => 'proibicoes',
                'title' => 'Das proibições',
                'paragraphs' => [],
                'items' => [
                    'Usar perfis falsos para criar ações sem a genuína intenção de realizá-las.',
                    'Simular vendas para alcançar a meta de forma artificial.',
                    'Reduzir a meta do sorteio depois de ter vendido números.',
                    'Oferecer como prêmio, ou parte dele: conteúdo sexualmente explícito, armas de fogo ou simulacros, produtos perecíveis, medicamentos, serviços, produtos químicos perigosos, explosivos ou qualquer item que o Entre Amigos Rifa julgue inapropriado ou contrário a estes termos ou às leis vigentes.',
                    'Publicar descrição com conteúdo preconceituoso, ofensivo ou violento.',
                ],
                'after' => 'Ações que desrespeitem qualquer item acima serão canceladas.',
            ],
            [
                'id' => 'alteracoes',
                'title' => 'Das alterações destes termos',
                'paragraphs' => [
                    'O Entre Amigos Rifa pode alterar estes termos a qualquer momento para melhorar o serviço. Avisaremos os usuários sempre que houver mudança, e será preciso aceitá-la para continuar usando a plataforma.',
                ],
            ],
        ],
    ],

    'privacy' => [
        'meta_title' => 'Política de privacidade | Entre Amigos Rifa',
        'meta_description' => 'Quais dados pessoais o Entre Amigos Rifa coleta, para que usa, com quem compartilha e como você exerce seus direitos pela LGPD.',
        'eyebrow' => 'Legal',
        'title' => 'Política de privacidade',
        'intro' => 'A privacidade e a proteção dos seus dados pessoais são um compromisso permanente do Entre Amigos Rifa. Coletamos apenas o necessário e tratamos esses dados conforme a Lei Geral de Proteção de Dados (Lei nº 13.709/2018, LGPD).',
        'summary' => [
            ['icon' => 'bi-clipboard-check', 'text' => 'Pedimos só o necessário para a rifa funcionar: nome, contato e os números escolhidos.'],
            ['icon' => 'bi-credit-card-2-front', 'text' => 'Pagamentos são feitos direto na conta do organizador no Mercado Pago ou no Asaas. Não recebemos nem retemos dinheiro, e não guardamos dados de cartão.'],
            ['icon' => 'bi-eye', 'text' => 'O organizador vê o nome e o contato de quem reservou números na rifa dele, para confirmar pagamentos e avisar o ganhador.'],
            ['icon' => 'bi-shield-check', 'text' => 'Você pode pedir acesso, correção ou exclusão dos seus dados a qualquer momento.'],
        ],
        'sections' => [
            [
                'id' => 'dados',
                'title' => 'Quais dados coletamos',
                'paragraphs' => ['Coletamos apenas os dados necessários para oferecer o serviço:'],
                'items' => [
                    'Organizadores: nome, e-mail, telefone, senha (guardada de forma criptografada), foto de perfil opcional e idioma preferido.',
                    'Conta de pagamento conectada (Mercado Pago ou Asaas): identificador da conta e chaves de acesso concedidas pelo próprio intermediador. Nunca recebemos a senha dessas contas.',
                    'Participantes: nome e telefone ou e-mail informados ao reservar números, e os números escolhidos.',
                    'Pagamentos: identificador e situação de cada pagamento (por exemplo, pendente ou aprovado), para confirmar os números. Não guardamos dados de cartão nem dados bancários.',
                    'CPF: quando o organizador recebe pelo Asaas, o CPF do participante é pedido no primeiro Pix e enviado direto ao Asaas, que exige esse dado para gerar a cobrança. Não guardamos o CPF.',
                    'Conteúdo das rifas: título, descrição, regras do sorteio e fotos enviadas pelo organizador.',
                    'Dados técnicos: endereço IP, informações do navegador e cookies, para manter a sessão e gerar estatísticas de uso.',
                ],
            ],
            [
                'id' => 'finalidades',
                'title' => 'Para que usamos seus dados',
                'paragraphs' => [],
                'items' => [
                    'Criar e manter sua conta e as rifas que você organiza ou de que participa.',
                    'Reservar números, confirmar pagamentos e informar o resultado do sorteio.',
                    'Prestar suporte e enviar avisos importantes sobre o serviço.',
                    'Prevenir fraudes e cumprir obrigações legais.',
                    'Produzir estatísticas de uso para melhorar a plataforma.',
                ],
            ],
            [
                'id' => 'compartilhamento',
                'title' => 'Com quem compartilhamos',
                'paragraphs' => [
                    'Não vendemos dados pessoais. Compartilhamos apenas o necessário com:',
                ],
                'items' => [
                    'O organizador da rifa, que vê nome e contato de quem reservou números na rifa dele.',
                    'Mercado Pago ou Asaas, conforme a conta conectada pelo organizador, que processam os pagamentos. O Mercado Pago recebe nome, e-mail e telefone do participante; o Asaas recebe nome e CPF. Esses dados servem para gerar a cobrança e para a análise de segurança do pagamento. O dinheiro fica com esses intermediadores e com o organizador, nunca com o Entre Amigos Rifa.',
                    'Google Analytics, que gera estatísticas de uso do site.',
                    'Provedores de hospedagem e infraestrutura que mantêm o serviço no ar.',
                    'Autoridades públicas, quando houver obrigação legal ou ordem judicial.',
                ],
                'after' => 'Quando compartilhamos dados, exigimos desses parceiros garantias adequadas de segurança e de cumprimento da LGPD.',
            ],
            [
                'id' => 'retencao',
                'title' => 'Por quanto tempo guardamos',
                'paragraphs' => [
                    'Guardamos os dados pelo tempo necessário para a finalidade para a qual foram coletados, ou pelo prazo exigido por lei. Depois disso, eles são excluídos ou anonimizados.',
                ],
            ],
            [
                'id' => 'direitos',
                'title' => 'Seus direitos',
                'paragraphs' => ['Pela LGPD, você pode pedir a qualquer momento:'],
                'items' => [
                    'Confirmação de que tratamos seus dados e acesso a eles.',
                    'Correção de dados incompletos, inexatos ou desatualizados.',
                    'Anonimização, bloqueio ou eliminação de dados desnecessários.',
                    'Portabilidade dos dados para outro fornecedor.',
                    'Informação sobre com quem compartilhamos seus dados.',
                    'Revogação do consentimento, quando ele for a base do tratamento.',
                ],
                'after' => 'Faça o pedido pelo nosso canal de suporte. Responderemos no menor prazo possível, dentro do que a lei determina.',
            ],
            [
                'id' => 'seguranca',
                'title' => 'Segurança',
                'paragraphs' => [
                    'Adotamos medidas técnicas e organizacionais para proteger seus dados contra acesso não autorizado, perda ou alteração. Apenas pessoas que precisam desses dados para trabalhar têm acesso a eles, com dever de sigilo.',
                ],
            ],
            [
                'id' => 'cookies',
                'title' => 'Cookies',
                'paragraphs' => [
                    'Usamos cookies próprios para manter você conectado e lembrar suas preferências, e cookies do Google Analytics para entender como o site é usado. Você pode bloquear ou apagar cookies nas configurações do navegador, mas algumas funções, como o login, podem deixar de funcionar.',
                ],
            ],
            [
                'id' => 'menores',
                'title' => 'Menores de idade',
                'paragraphs' => [
                    'O serviço é destinado a maiores de 18 anos. Não coletamos intencionalmente dados de menores.',
                ],
            ],
            [
                'id' => 'alteracoes',
                'title' => 'Alterações desta política',
                'paragraphs' => [
                    'Podemos atualizar esta política conforme a legislação ou o serviço mudarem. Qualquer alteração será divulgada no site e, quando a lei exigir, pediremos seu consentimento.',
                ],
            ],
        ],
    ],
];
