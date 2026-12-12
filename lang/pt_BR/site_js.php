<?php

/*
| Textos do simulador da landing (resources/js/site.js). Placeholders no estilo Laravel (:param).
*/
return [
    'ideas' => [
        ['title' => 'iPhone 15 128 GB', 'goal' => 6000, 'icon' => 'bi-phone'],
        ['title' => 'Cesta de Natal', 'goal' => 400, 'icon' => 'bi-basket'],
        ['title' => 'R$ 500 no Pix', 'goal' => 1000, 'icon' => 'bi-cash-coin'],
        ['title' => 'Bicicleta aro 29', 'goal' => 2000, 'icon' => 'bi-bicycle'],
        ['title' => 'PlayStation 5', 'goal' => 5000, 'icon' => 'bi-controller'],
        ['title' => 'Ajuda para a formatura', 'goal' => 3000, 'icon' => 'bi-mortarboard'],
    ],
    'goal_presets' => [500, 1000, 3000, 5000],
    'strategy_fast' => 'Vende rápido',
    'strategy_fast_text' => 'Poucos números: esgota num grupo de amigos.',
    'strategy_balanced' => 'Equilibrada',
    'strategy_balanced_text' => 'O ponto certo entre preço e quantidade.',
    'strategy_cheap' => 'Bilhete baratinho',
    'strategy_cheap_text' => 'Preço baixo: mais gente participa.',
    'recommended' => 'Recomendada',
    'strategy_line' => ':count números × :price',
    'goal_line' => 'vender :count números (:percent)',
    'fee_minimum_applied' => 'Valor mínimo por rifa: :minimum.',
    'fee_cap_applied' => 'Taxa reduzida pelo teto de :percent do valor total dos números.',
    'below_goal' => 'Com esses valores, mesmo vendendo tudo, a rifa arrecada menos que a meta.',
    'preview_title' => 'Seu prêmio aqui',
    'more_numbers' => '+:count',
    'demo_title' => 'Air Fryer 5 litros',
    'demo_buyers' => ['Ana', 'Bruno', 'Carla', 'Diego', 'Elisa', 'Fábio', 'Gabi', 'Hugo', 'Isa', 'João'],
    'bought' => ':name comprou o nº :number',
    'sold_out' => 'Esgotou! Hora do sorteio.',
    'title_required' => 'Diga o que você vai rifar para continuar.',
    'goal_required' => 'Informe quanto quer arrecadar para ver as sugestões.',
    'numbers_invalid' => 'Use de 1 a :max números.',
    'price_invalid' => 'Informe o preço por número.',
    'menu_open' => 'Abrir menu',
    'menu_close' => 'Fechar menu',
    'step_of' => 'Etapa :step de 3',
];
