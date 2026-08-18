<?php

namespace Tests\Feature\Attachments;

use App\Jobs\ProcessInboundEmail;
use App\Models\Attachment;
use App\Models\Conversation;
use App\Models\InboundEmail;
use App\Models\Inbox;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Driven by a real .eml with a real PDF part and a real inline image, for the
 * same reason the rest of the ingestion suite is: the interesting behaviour is
 * in what mail clients actually emit — multipart nesting, base64, Content-ID —
 * not in a hand-built array of what we imagined they emit.
 */
class InboundAttachmentTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    private Tenant $acme;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        Storage::fake('s3');

        $this->acme = Tenant::factory()->create(['slug' => 'acme']);

        $this->asTenant(
            $this->acme,
            fn () => Inbox::factory()->create(['name' => 'Support', 'address' => 'support@acme.test'])
        );
    }

    private function ingest(string $fixture = 'with-attachments.eml'): void
    {
        $raw = file_get_contents(base_path("tests/Fixtures/mail/{$fixture}"));

        preg_match('/^Message-ID:\s*<([^>]+)>/mi', $raw, $matches);

        ProcessInboundEmail::dispatchSync(InboundEmail::create([
            'raw' => $raw,
            'message_id' => $matches[1] ?? null,
            'status' => InboundEmail::STATUS_PENDING,
        ]));
    }

    public function test_an_attached_file_is_stored_and_linked_to_the_message(): void
    {
        $this->ingest();

        $attachment = $this->asTenant(
            $this->acme,
            fn () => Attachment::where('filename', 'invoice.pdf')->sole()
        );

        $this->assertSame('application/pdf', $attachment->mime_type);
        $this->assertGreaterThan(0, $attachment->size_bytes);
        $this->assertNotNull($attachment->checksum);
        Storage::disk('s3')->assertExists($attachment->path);
    }

    public function test_the_stored_key_is_ours_and_not_the_senders_filename(): void
    {
        $this->ingest();

        $attachment = $this->asTenant(
            $this->acme,
            fn () => Attachment::where('filename', 'invoice.pdf')->sole()
        );

        // A filename off an email is attacker-controlled. Using it as a path
        // invites traversal, collisions between tenants, and names the
        // filesystem reads as instructions.
        $this->assertStringStartsWith("tenants/{$this->acme->id}/messages/", $attachment->path);
        $this->assertStringNotContainsString('invoice', $attachment->path);
    }

    public function test_an_inline_image_is_stored_but_marked_inline(): void
    {
        $this->ingest();

        $logo = $this->asTenant($this->acme, fn () => Attachment::where('filename', 'logo.png')->sole());

        // Kept, because an HTML body refers to it and dropping it would break
        // the message. Marked, because listing a signature logo beside the
        // invoice would bury the thing the customer actually sent.
        $this->assertTrue($logo->isInline());
        $this->assertSame('logo-1@example.com', $logo->content_id);
    }

    public function test_the_api_lists_real_attachments_and_hides_inline_ones(): void
    {
        $this->ingest();

        [$admin, $conversation] = $this->asTenant($this->acme, fn () => [
            User::factory()->admin()->create(),
            Conversation::sole(),
        ]);

        $response = $this->actingAs($admin)
            ->getJson($this->urlFor($this->acme, "/api/conversations/{$conversation->id}"))
            ->assertOk();

        $response->assertJsonCount(1, 'data.messages.0.attachments');
        $response->assertJsonPath('data.messages.0.attachments.0.filename', 'invoice.pdf');
    }

    public function test_an_oversized_attachment_is_skipped_without_losing_the_message(): void
    {
        config(['attachments.max_bytes' => 10]);

        $this->ingest();

        // The mail still lands. Failing the whole email would retry it
        // forever, and no number of retries makes a file smaller.
        $this->assertSame(1, $this->asTenant($this->acme, fn () => Conversation::count()));
        $this->assertSame(0, $this->asTenant($this->acme, fn () => Attachment::count()));

        $this->assertSame(
            InboundEmail::STATUS_PROCESSED,
            InboundEmail::sole()->status
        );
    }

    public function test_purging_removes_the_object_as_well_as_the_row(): void
    {
        $this->ingest();

        $attachment = $this->asTenant($this->acme, fn () => Attachment::where('filename', 'invoice.pdf')->sole());
        $path = $attachment->path;

        $this->asTenant($this->acme, fn () => $attachment->purge());

        // A row deleted without its object leaves a file nobody can reach and
        // nobody will remember — which is precisely what an erasure request
        // must not leave behind.
        Storage::disk('s3')->assertMissing($path);
        $this->assertSame(
            0,
            $this->asTenant($this->acme, fn () => Attachment::whereKey($attachment->id)->count())
        );

        // The inline logo is untouched: purging one file must not take the
        // rest of the message's with it.
        $this->assertSame(1, $this->asTenant($this->acme, fn () => Attachment::count()));
    }
}
