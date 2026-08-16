<?php

namespace Tests\Feature\Mail;

use App\Jobs\ProcessInboundEmail;
use App\Models\InboundEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * The endpoint is necessarily public — a mail provider can't authenticate as a
 * user — so the shared secret is the only thing between the internet and the
 * ability to inject messages into a tenant's conversations.
 */
class InboundEndpointTest extends TestCase
{
    use RefreshDatabase;

    private function deliver(array $server = [], ?string $body = null)
    {
        return $this->call(
            'POST',
            'https://helpdesk.test/api/mail/inbound',
            server: array_merge(['CONTENT_TYPE' => 'message/rfc822'], $server),
            content: $body ?? file_get_contents(base_path('tests/Fixtures/mail/new-thread.eml')),
        );
    }

    public function test_a_valid_secret_is_accepted_and_the_work_is_queued(): void
    {
        Queue::fake();
        config(['mail_ingestion.secret' => 'test-secret']);

        $this->deliver(['HTTP_X_INBOUND_SECRET' => 'test-secret'])
            ->assertStatus(202)
            ->assertJsonPath('status', 'accepted');

        // Accepted before anything was parsed: providers time out and redeliver,
        // so the request does the least it can.
        $this->assertSame(InboundEmail::STATUS_PENDING, InboundEmail::sole()->status);
        Queue::assertPushed(ProcessInboundEmail::class);
    }

    public function test_a_wrong_secret_is_refused(): void
    {
        config(['mail_ingestion.secret' => 'test-secret']);

        $this->deliver(['HTTP_X_INBOUND_SECRET' => 'not-the-secret'])->assertUnauthorized();

        $this->assertSame(0, InboundEmail::count());
    }

    public function test_a_missing_secret_is_refused(): void
    {
        config(['mail_ingestion.secret' => 'test-secret']);

        $this->deliver()->assertUnauthorized();
    }

    public function test_an_unconfigured_environment_refuses_everything(): void
    {
        // Fails closed. An environment nobody has configured must not be an
        // open door.
        config(['mail_ingestion.secret' => null]);

        $this->deliver(['HTTP_X_INBOUND_SECRET' => 'anything'])->assertStatus(503);
    }

    public function test_an_empty_body_is_rejected(): void
    {
        config(['mail_ingestion.secret' => 'test-secret']);

        $this->deliver(['HTTP_X_INBOUND_SECRET' => 'test-secret'], '')->assertStatus(422);
    }
}
