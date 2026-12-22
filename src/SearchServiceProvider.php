<?php

namespace Hooey\ChineseSearch;

use Flarum\Discussion\Search\DiscussionSearcher;
use Flarum\Foundation\AbstractServiceProvider;
use Flarum\Post\Filter\PostSearcher;

class SearchServiceProvider extends AbstractServiceProvider
{
    public function register(): void
    {
        // Replace core fulltext filters for discussions/posts with the
        // Chinese-friendly multi-term substring versions. User search
        // keeps the core filter. Disabling this extension restores core.
        $this->container->extend('flarum.search.fulltext', function (array $map) {
            $map[DiscussionSearcher::class] = DiscussionFulltextFilter::class;
            $map[PostSearcher::class] = PostFulltextFilter::class;

            return $map;
        });
    }
}
