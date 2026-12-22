<?php

namespace Hooey\ChineseSearch;

use Flarum\Discussion\Search\FulltextFilter as CoreFilter;
use Flarum\Post\Post;
use Flarum\Search\SearchState;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Multi-term AND substring search over discussion title + visible
 * comment content. Mirrors core search_cjk_mode (LIKE) semantics and
 * its visibility scoping, but splits the query on whitespace so
 * "验房 整改" matches discussions containing both terms anywhere,
 * and ranks title matches first.
 */
class DiscussionFulltextFilter extends CoreFilter
{
    use Terms;

    public function search(SearchState $state, string $value): void
    {
        $terms = $this->terms($value);

        if ($terms === []) {
            parent::search($state, $value);

            return;
        }

        $query = $state->getQuery();
        $grammar = $query->getGrammar();
        $actor = $state->getActor();

        $matchingComments = function (QueryBuilder $query, array $terms) use ($actor): QueryBuilder {
            $query
                ->from('posts')
                ->whereColumn('posts.discussion_id', 'discussions.id')
                ->where('posts.type', 'comment')
                ->whereIn('posts.id', Post::whereVisibleTo($actor)->select('posts.id')->toBase());

            foreach ($terms as $term) {
                $query->whereLike('posts.content', "%$term%");
            }

            return $query;
        };

        // Earliest post matching any term, else first post (title-only hit),
        // keeping the mostRelevantPost include working like core.
        $anyTerm = function (QueryBuilder $query) use ($actor, $terms): QueryBuilder {
            $query
                ->from('posts')
                ->whereColumn('posts.discussion_id', 'discussions.id')
                ->where('posts.type', 'comment')
                ->whereIn('posts.id', Post::whereVisibleTo($actor)->select('posts.id')->toBase())
                ->where(function (QueryBuilder $query) use ($terms) {
                    foreach ($terms as $term) {
                        $query->orWhereLike('posts.content', "%$term%");
                    }
                });

            return $query;
        };

        $coalesce = 'coalesce(min('.$grammar->wrap('posts.id').'), '.$grammar->wrap('discussions.first_post_id').')';

        $query->selectSub(function (QueryBuilder $query) use ($anyTerm, $coalesce) {
            $anyTerm($query)->selectRaw($coalesce);
        }, 'most_relevant_post_id');

        // Every term must hit the title or a visible comment. A term may
        // hit the title while another hits the body, so also accept the
        // case where all terms together are covered by title+body: check
        // per term (title OR body) which is the AND semantics users expect.
        foreach ($terms as $term) {
            $query->where(function (Builder $query) use ($term, $matchingComments) {
                $query->whereLike('discussions.title', "%$term%")
                    ->orWhereExists(function (QueryBuilder $query) use ($term, $matchingComments) {
                        $matchingComments($query, [$term])->selectRaw('1');
                    });
            });
        }

        // Title matches first (more matched terms in title = higher),
        // then most recently active.
        $score = implode(' + ', array_fill(0, count($terms), '(case when '.$grammar->wrap('discussions.title').' like ? then 1 else 0 end)'));
        $bindings = array_map(fn ($term) => "%$term%", $terms);

        $state->setDefaultSort(function (Builder $query) use ($score, $bindings) {
            $query->orderByRaw("($score) desc", $bindings);
            $query->orderByDesc('discussions.last_posted_at');
        });
    }
}
