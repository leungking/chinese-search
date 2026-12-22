<?php

namespace Hooey\ChineseSearch;

use Flarum\Post\Filter\FulltextFilter as CoreFilter;
use Flarum\Search\SearchState;

/**
 * Multi-term AND substring search over post content.
 */
class PostFulltextFilter extends CoreFilter
{
    use Terms;

    public function search(SearchState $state, string $value): void
    {
        $terms = $this->terms($value);

        if ($terms === []) {
            parent::search($state, $value);

            return;
        }

        foreach ($terms as $term) {
            $state->getQuery()->whereLike('content', "%$term%");
        }
    }
}
