<?php

declare(strict_types=1);

return [
    'name' => 'Article series',
    'description' => 'Combines posts into a cycle: a “part 3 of 7” block with navigation, the [series] shortcode and the /series/{slug} page. Series fields are in the post form.',
    'settings_heading_label' => 'Block heading',
    'settings_part_label' => 'Part label',
    'settings_part_help' => '{order} — part number, {total} — total parts.',
    'settings_prev_label' => 'Previous link',
    'settings_next_label' => 'Next link',
    'fields_title' => 'Article series',
    'fields_existing' => 'Choose an existing series',
    'fields_existing_placeholder' => '— New series or pick from the list —',
    'fields_existing_hint' => 'Choosing a series fills in the title and URL automatically.',
    'fields_existing_count' => 'posts in series: {count}',
    'fields_series_title' => 'Series title',
    'fields_series_title_placeholder' => 'For example: HLEB2 from scratch',
    'fields_series_title_hint' => 'An empty field removes the post from the series.',
    'fields_series_slug' => 'Series URL',
    'fields_series_slug_placeholder' => 'hleb2-from-scratch',
    'fields_series_slug_hint' => 'The same URL combines posts into one cycle. Empty — generated from the title.',
    'fields_series_order' => 'Part number',
    'page_intro' => 'All parts of the cycle in publishing order.',
    'not_found' => 'Series not found',
    'seo_description' => 'Series “{title}”: {count} posts in order.',
    'defaults_heading' => 'Series',
    'defaults_part' => 'Part {order} of {total}',
    'defaults_prev' => 'Previous part',
    'defaults_next' => 'Next part',
];
