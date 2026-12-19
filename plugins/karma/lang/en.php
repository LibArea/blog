<?php

declare(strict_types=1);

return [
    'name' => 'Karma',
    'description' => 'Awards points to authors for reader reactions: a badge in post cards, a block on the author page, a counter in the header and a “By karma” feed on the home page.',
    'settings_show_card_label' => 'Show karma in post cards',
    'settings_show_card_help' => 'A ★ badge with the author’s score next to the post card.',
    'settings_show_profile_label' => 'Show karma on the author page',
    'settings_show_profile_help' => 'A total karma block at the bottom of the author page.',
    'settings_show_header_label' => 'Show karma in the header',
    'settings_show_header_help' => 'Current user’s karma counter next to the profile menu.',
    'settings_weight_label' => 'Reaction weight',
    'settings_weight_help' => 'Points the author receives for one reaction. Removing a reaction subtracts the same amount.',
    'feed_label' => 'By karma',
    'badge_title' => 'Author karma: {score}',
    'profile_label' => 'Karma',
    'header_title' => 'Your karma: {score}',
];
