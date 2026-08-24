<?php

namespace App\Console\Commands;

use App\Models\Message;
use App\Search\Contracts\MessageIndexer;
use Illuminate\Console\Command;

/**
 * Rebuilds the search index from MariaDB.
 *
 * This command is what makes the index safe to treat as disposable, and it
 * exists as much for that guarantee as for its use: if it can always be run,
 * then a bad mapping, a lost volume or a bug in a listener costs a rebuild
 * rather than data. Anything that ever made this command unable to reproduce
 * the index would mean search had quietly become a system of record.
 */
class ReindexSearch extends Command
{
    protected $signature = 'search:reindex
                            {--fresh : Drop the index first, for a mapping change}';

    protected $description = 'Rebuild the search index from the database';

    /**
     * Rebuilds the search index from MariaDB, which is the source of record.
     *
     * Safe to run at any time: everything the index holds is derived, so the
     * worst case of a bad index is this command rather than data loss.
     *
     * @return int self::SUCCESS
     */
    public function handle(MessageIndexer $indexer): int
    {
        if ($this->option('fresh')) {
            $this->components->task('Dropping index', fn () => $indexer->deleteIndex());
        }

        $indexer->ensureIndex();

        // No tenant is resolved in the console, and TenantScope deliberately
        // doesn't filter in that case — so this walks every tenant. Written
        // through the named escape hatch anyway, so a reader doesn't have to
        // know that rule to see that crossing tenants is intended here.
        $query = Message::acrossAllTenants()->with('conversation');

        $total = (clone $query)->count();

        if ($total === 0) {
            $this->components->info('Nothing to index.');

            return self::SUCCESS;
        }

        $bar = $this->output->createProgressBar($total);

        // chunkById rather than chunk: paginating with an offset while writing
        // would skip rows as the result set shifts underneath.
        $query->chunkById(500, function ($messages) use ($indexer, $bar) {
            $indexer->indexMany($messages);
            $bar->advance($messages->count());
        });

        $bar->finish();
        $this->newLine(2);

        $indexer->refresh();

        $this->components->info("Indexed {$total} messages.");

        return self::SUCCESS;
    }
}
