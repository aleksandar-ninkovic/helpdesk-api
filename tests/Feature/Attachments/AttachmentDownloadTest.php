<?php

namespace Tests\Feature\Attachments;

use App\Attachments\AttachmentStore;
use App\Models\Attachment;
use App\Models\Conversation;
use App\Models\Inbox;
use App\Models\Message;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Downloads go through the application rather than a signed bucket URL, so
 * every request is an authorization decision. These are the cases where
 * getting that wrong hands one customer's files to someone else.
 */
class AttachmentDownloadTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        Storage::fake('s3');
    }

    /** @return array{Attachment, Inbox} */
    private function attachmentIn(Tenant $tenant, string $contents = 'the bytes'): array
    {
        return $this->asTenant($tenant, function () use ($contents) {
            $inbox = Inbox::factory()->create();
            $conversation = Conversation::factory()->inInbox($inbox)->create();
            $message = Message::factory()->inConversation($conversation)->create();

            $attachment = app(AttachmentStore::class)->store(
                message: $message,
                contents: $contents,
                filename: 'invoice.pdf',
                mimeType: 'application/pdf',
            );

            return [$attachment, $inbox];
        });
    }

    public function test_an_admin_can_download_an_attachment(): void
    {
        $acme = Tenant::factory()->create(['slug' => 'acme']);
        [$attachment] = $this->attachmentIn($acme);
        $admin = $this->asTenant($acme, fn () => User::factory()->admin()->create());

        $response = $this->actingAs($admin)
            ->get($this->urlFor($acme, "/api/attachments/{$attachment->id}"))
            ->assertOk();

        $this->assertSame('the bytes', $response->streamedContent());
    }

    public function test_the_response_refuses_to_be_rendered_in_the_browser(): void
    {
        $acme = Tenant::factory()->create(['slug' => 'acme']);
        [$attachment] = $this->attachmentIn($acme);
        $admin = $this->asTenant($acme, fn () => User::factory()->admin()->create());

        $response = $this->actingAs($admin)
            ->get($this->urlFor($acme, "/api/attachments/{$attachment->id}"))
            ->assertOk();

        // An HTML or SVG attachment served as its own type, inline, is stored
        // XSS against the tenant viewing it. The type is fixed, the
        // disposition forced, and the browser told not to guess.
        $this->assertSame('application/octet-stream', $response->headers->get('Content-Type'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertStringStartsWith('attachment;', (string) $response->headers->get('Content-Disposition'));
    }

    public function test_an_agent_outside_the_inbox_is_refused(): void
    {
        $acme = Tenant::factory()->create(['slug' => 'acme']);
        [$attachment] = $this->attachmentIn($acme);

        $outsider = $this->asTenant($acme, fn () => User::factory()->create());

        // Authorization is the conversation's, not the file's. An agent who
        // cannot open the thread cannot have what was attached to it.
        $this->actingAs($outsider)
            ->get($this->urlFor($acme, "/api/attachments/{$attachment->id}"))
            ->assertForbidden();
    }

    public function test_an_agent_in_the_inbox_may_download(): void
    {
        $acme = Tenant::factory()->create(['slug' => 'acme']);
        [$attachment, $inbox] = $this->attachmentIn($acme);

        $agent = $this->asTenant($acme, function () use ($inbox) {
            $agent = User::factory()->create();
            $agent->inboxes()->attach($inbox);

            return $agent;
        });

        $this->actingAs($agent)
            ->get($this->urlFor($acme, "/api/attachments/{$attachment->id}"))
            ->assertOk();
    }

    public function test_another_tenants_attachment_is_not_found(): void
    {
        $acme = Tenant::factory()->create(['slug' => 'acme']);
        $globex = Tenant::factory()->create(['slug' => 'globex']);

        [$foreign] = $this->attachmentIn($globex, 'globex secrets');
        $admin = $this->asTenant($acme, fn () => User::factory()->admin()->create());

        // Route model binding runs inside the tenant scope, so this is a 404
        // before the policy is ever consulted — an id from another tenant
        // simply does not resolve.
        $this->actingAs($admin)
            ->get($this->urlFor($acme, "/api/attachments/{$foreign->id}"))
            ->assertNotFound();
    }

    public function test_an_anonymous_request_is_rejected(): void
    {
        $acme = Tenant::factory()->create(['slug' => 'acme']);
        [$attachment] = $this->attachmentIn($acme);

        $this->get($this->urlFor($acme, "/api/attachments/{$attachment->id}"))
            ->assertUnauthorized();
    }
}
