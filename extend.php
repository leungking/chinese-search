<?php

use Flarum\Extend;
use Hooey\ChineseSearch\SearchServiceProvider;

return [
    new Extend\Locales(__DIR__.'/locale'),
    (new Extend\Frontend('admin'))->js(__DIR__.'/js/admin.js'),
    (new Extend\Settings())
        ->default('leungking-chinese-search.traditional_enabled', '1')
        ->default('leungking-chinese-search.english_enabled', '1')
        ->default('leungking-chinese-search.max_terms', '8'),
    (new Extend\ServiceProvider())->register(SearchServiceProvider::class),
    // NOTE: core settings search_cjk_mode / search_min_length are
    // immutable defaults and cannot be overridden via Extend\Settings
    // (boot error). They must be set in the database / admin Advanced
    // page: search_cjk_mode=1, search_min_length=1. The latter is
    // essential: core default 3 makes the search modal preview skip
    // 2-character Chinese queries and show no results.
];
