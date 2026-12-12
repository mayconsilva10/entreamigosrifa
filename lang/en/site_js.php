<?php

/*
| Landing simulator texts (resources/js/site.js). Laravel-style placeholders (:param).
*/
return [
    'ideas' => [
        ['title' => 'iPhone 15 128 GB', 'goal' => 1200, 'icon' => 'bi-phone'],
        ['title' => 'Holiday gift basket', 'goal' => 150, 'icon' => 'bi-basket'],
        ['title' => '$200 cash prize', 'goal' => 400, 'icon' => 'bi-cash-coin'],
        ['title' => 'Mountain bike', 'goal' => 800, 'icon' => 'bi-bicycle'],
        ['title' => 'PlayStation 5', 'goal' => 1000, 'icon' => 'bi-controller'],
        ['title' => 'Graduation fund', 'goal' => 1500, 'icon' => 'bi-mortarboard'],
    ],
    'goal_presets' => [200, 500, 1000, 2000],
    'strategy_fast' => 'Sells fast',
    'strategy_fast_text' => 'Few numbers: sells out in a group of friends.',
    'strategy_balanced' => 'Balanced',
    'strategy_balanced_text' => 'The sweet spot between price and quantity.',
    'strategy_cheap' => 'Budget ticket',
    'strategy_cheap_text' => 'Low price: more people join in.',
    'recommended' => 'Recommended',
    'strategy_line' => ':count numbers × :price',
    'goal_line' => 'sell :count numbers (:percent)',
    'fee_minimum_applied' => 'Minimum per raffle: :minimum.',
    'fee_cap_applied' => 'Fee lowered by the :percent cap on the total value of the numbers.',
    'below_goal' => 'With these values, even if you sell out, the raffle raises less than your goal.',
    'preview_title' => 'Your prize here',
    'more_numbers' => '+:count',
    'demo_title' => 'Air fryer 5 qt',
    'demo_buyers' => ['Ana', 'Ben', 'Carla', 'Dan', 'Ellie', 'Frank', 'Grace', 'Hugo', 'Ivy', 'Jack'],
    'bought' => ':name bought number :number',
    'sold_out' => 'Sold out! Time to draw.',
    'title_required' => 'Tell us what you are raffling to continue.',
    'goal_required' => 'Enter how much you want to raise to see suggestions.',
    'numbers_invalid' => 'Use 1 to :max numbers.',
    'price_invalid' => 'Enter the price per number.',
    'menu_open' => 'Open menu',
    'menu_close' => 'Close menu',
    'step_of' => 'Step :step of 3',
];
