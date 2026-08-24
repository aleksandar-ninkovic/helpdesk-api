<?php

namespace App\Providers;

use App\Messages\QuotedText;
use App\Search\Contracts\ConversationSearch;
use App\Search\Contracts\MessageIndexer;
use App\Search\Noop\NoopMessageIndex;
use App\Search\OpenSearch\OpenSearchMessageIndex;
use App\Tenancy\TenantContext;
use Illuminate\Support\ServiceProvider;
use OpenSearch\GuzzleClientFactory;

class SearchServiceProvider extends ServiceProvider
{
    /**
     * Binds the search ports to an adapter, chosen by config.
     *
     * The indirection is what keeps OpenSearch liftable: nothing outside this
     * provider names a concrete implementation.
     */
    public function register(): void
    {
        // One instance behind both interfaces: the read and write sides share
        // an index, and under the null driver the tests need the writes they
        // recorded to be visible to the reader they assert against.
        $this->app->singleton(OpenSearchMessageIndex::class, function ($app) {
            // ClientBuilder is deprecated as of 2.4 and goes away in 3.0.
            $client = (new GuzzleClientFactory)->create([
                'base_uri' => config('search.host'),
            ]);

            return new OpenSearchMessageIndex(
                client: $client,
                tenants: $app->make(TenantContext::class),
                quoted: $app->make(QuotedText::class),
                index: config('search.index'),
            );
        });

        $this->app->singleton(NoopMessageIndex::class);

        $this->app->bind(ConversationSearch::class, fn ($app) => $app->make($this->driver()));
        $this->app->bind(MessageIndexer::class, fn ($app) => $app->make($this->driver()));
    }

    /**
     * @return class-string
     */
    private function driver(): string
    {
        return match (config('search.driver')) {
            'none' => NoopMessageIndex::class,
            default => OpenSearchMessageIndex::class,
        };
    }
}
