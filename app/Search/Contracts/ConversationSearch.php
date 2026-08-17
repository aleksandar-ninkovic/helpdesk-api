<?php

namespace App\Search\Contracts;

use App\Search\SearchHit;

/**
 * The read side of search: text in, conversation ids out.
 *
 * Narrow on purpose. Nothing here returns models, accepts a query builder, or
 * exposes anything engine-shaped, so the implementation can move behind an
 * HTTP call to a separate service without any caller noticing.
 *
 * Note what this interface does *not* take: a tenant. Implementations read the
 * current tenant themselves and must refuse to run without one. Letting a
 * caller pass the tenant would make cross-tenant search a typo away, and the
 * index has no equivalent of the global scope that protects Eloquent queries.
 */
interface ConversationSearch
{
    /**
     * @return list<SearchHit> ranked best first, at most $limit long
     */
    public function search(string $query, int $limit = 25): array;
}
