<?php

namespace App\Console\Commands;

use App\Jobs\ProcessInboundEmail;
use App\Models\InboundEmail;
use Illuminate\Console\Command;

/**
 * Feeds a .eml file through the same pipeline the endpoint uses.
 *
 * This is how mail arrives in development: no provider account, no public URL,
 * no domain. It deliberately goes through InboundEmail and the queue rather
 * than calling the parser directly, so what's exercised locally is the real
 * path rather than a shortcut that happens to work.
 */
class IngestEmailFile extends Command
{
    protected $signature = 'mail:ingest {file : Path to a .eml file}';

    protected $description = 'Ingest a raw email file as if a provider had delivered it';

    /**
     * Feeds a .eml file through the real ingestion path, for local testing
     * without a mail provider.
     *
     * @return int self::SUCCESS, or self::FAILURE when the file cannot be read
     */
    public function handle(): int
    {
        $path = $this->argument('file');

        if (! is_file($path)) {
            $this->error("No such file: {$path}");

            return self::FAILURE;
        }

        $raw = file_get_contents($path);

        $inbound = InboundEmail::create([
            'raw' => $raw,
            'message_id' => $this->peekMessageId($raw),
            'status' => InboundEmail::STATUS_PENDING,
        ]);

        ProcessInboundEmail::dispatch($inbound);

        $this->info("Queued inbound email #{$inbound->id} from {$path}");

        return self::SUCCESS;
    }

    /**
     * Reads the Message-ID out of raw MIME without parsing the whole message,
     * so the command can report which mail it queued.
     */
    private function peekMessageId(string $raw): ?string
    {
        if (preg_match('/^Message-ID:\s*<([^>]+)>/mi', $raw, $matches) !== 1) {
            return null;
        }

        return trim($matches[1]) ?: null;
    }
}
