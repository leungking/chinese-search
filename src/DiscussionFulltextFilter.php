<?php

namespace Hooey\ChineseSearch;

use Flarum\Discussion\Search\FulltextFilter as CoreFilter;
use Flarum\Foundation\Paths;
use Flarum\Post\Post;
use Flarum\Search\SearchState;
use Flarum\Settings\SettingsRepositoryInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Multi-term AND substring search over discussion title + visible
 * comment content. Mirrors core search_cjk_mode (LIKE) semantics and
 * its visibility scoping, but splits the query on whitespace so a
 * two-term query matches discussions containing both terms anywhere,
 * and ranks title matches first. Each term is a group of
 * alternatives (as typed / Simplified / Chinese translation, see
 * Terms): any alternative in the group counts as that term hitting.
 */
class DiscussionFulltextFilter extends CoreFilter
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

        $query = $state->getQuery();
        $grammar = $query->getGrammar();
        $actor = $state->getActor();

        // A visible comment matching one term group (any alternative).
        $matchingComments = function (QueryBuilder $query, array $group) use ($actor): QueryBuilder {
            $query
                ->from('posts')
                ->whereColumn('posts.discussion_id', 'discussions.id')
                ->where('posts.type', 'comment')
                ->whereIn('posts.id', Post::whereVisibleTo($actor)->select('posts.id')->toBase())
                ->where(function (QueryBuilder $query) use ($group) {
                    foreach ($group as $alt) {
                        $query->orWhereLike('posts.content', "%$alt%");
                    }
                });

            return $query;
        };

        // Earliest post matching any alternative of any group, else
        // first post (title-only hit), keeping the mostRelevantPost
        // include working like core.
        $anyAlt = function (QueryBuilder $query) use ($actor, $groups): QueryBuilder {
            $query
                ->from('posts')
                ->whereColumn('posts.discussion_id', 'discussions.id')
                ->where('posts.type', 'comment')
                ->whereIn('posts.id', Post::whereVisibleTo($actor)->select('posts.id')->toBase())
                ->where(function (QueryBuilder $query) use ($groups) {
                    foreach ($groups as $group) {
                        foreach ($group as $alt) {
                            $query->orWhereLike('posts.content', "%$alt%");
                        }
                    }
                });

            return $query;
        };

        $coalesce = 'coalesce(min('.$grammar->wrap('posts.id').'), '.$grammar->wrap('discussions.first_post_id').')';

        $query->selectSub(function (QueryBuilder $query) use ($anyAlt, $coalesce) {
            $anyAlt($query)->selectRaw($coalesce);
        }, 'most_relevant_post_id');

        // Every term group must hit the title or a visible comment.
        foreach ($groups as $group) {
            $query->where(function (Builder $query) use ($group, $matchingComments) {
                $query->where(function (Builder $query) use ($group) {
                    foreach ($group as $alt) {
                        $query->orWhereLike('discussions.title', "%$alt%");
                    }
                })->orWhereExists(function (QueryBuilder $query) use ($group, $matchingComments) {
                    $matchingComments($query, $group)->selectRaw('1');
                });
            });
        }

        // Title matches first (more term groups hitting the title =
        // higher), then most recently active.
        $cases = [];
        $bindings = [];
        foreach ($groups as $group) {
            $likes = implode(' or ', array_fill(0, count($group), $grammar->wrap('discussions.title').' like ?'));
            $cases[] = "(case when ($likes) then 1 else 0 end)";
            foreach ($group as $alt) {
                $bindings[] = "%$alt%";
            }
        }
        $score = implode(' + ', $cases);

        $state->setDefaultSort(function (Builder $query) use ($score, $bindings) {
            $query->orderByRaw("($score) desc", $bindings);
            $query->orderByDesc('discussions.last_posted_at');
        });
    }
}
