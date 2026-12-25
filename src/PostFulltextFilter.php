<?php

namespace Hooey\ChineseSearch;

use Flarum\Foundation\Paths;
use Flarum\Post\Filter\FulltextFilter as CoreFilter;
use Flarum\Search\SearchState;
use Flarum\Settings\SettingsRepositoryInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * Multi-term AND substring search over post content. Each term is a
 * group of alternatives (as typed / Simplified / Chinese
 * translation, see Terms).
 */
class PostFulltextFilter extends CoreFilter
{
    use Terms;

    public function __construct(
        SettingsRepositoryInterface $settings,
        protected ?Paths $paths = null
    ) {
        parent::__construct($settings);
    }

    public function search(SearchState $state, string $value): void
    {
        $groups = $this->termGroups($value);

        if ($groups === []) {
            parent::search($state, $value);

            return;
        }

        foreach ($groups as $group) {
            $state->getQuery()->where(function (Builder $query) use ($group) {
                foreach ($group as $alt) {
                    $query->orWhereLike('content', "%$alt%");
                }
            });
        }
    }
}
