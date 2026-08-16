<?php

namespace Tests\Feature\Conversations;

use App\Models\Conversation;
use App\Models\Inbox;
use App\Models\Message;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * The split is computed on read, so this is where it becomes visible to a
 * client. The unit tests cover which text is quoted; these cover that the API
 * hands over both halves and never loses the stored original.
 */
class QuotedBodyTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    private const BODY = "Still nothing, I'm afraid.\n\n> Have you tried a password reset?";

    /** @return array{User, Conversation} */
    private function conversationWithBody(string $body): array
    {
        $tenant = Tenant::factory()->create(['slug' => 'acme']);

        return $this->asTenant($tenant, function () use ($tenant, $body) {
            $inbox = Inbox::factory()->create();
            $admin = User::factory()->admin()->create();
            $conversation = Conversation::factory()->inInbox($inbox)->create();

            Message::factory()->inConversation($conversation)->create(['body_text' => $body]);

            return [$admin, $conversation, $tenant];
        });
    }

    public function test_the_api_splits_a_quoted_reply(): void
    {
        [$admin, $conversation, $tenant] = $this->conversationWithBody(self::BODY);

        $response = $this->actingAs($admin)
            ->getJson($this->urlFor($tenant, "/api/conversations/{$conversation->id}"))
            ->assertOk();

        // body_text is the part someone wrote, so a client rendering only that
        // field is already correct without knowing quoting exists.
        $response->assertJsonPath('data.messages.0.body_text', "Still nothing, I'm afraid.");
        $response->assertJsonPath('data.messages.0.body_quoted', '> Have you tried a password reset?');
    }

    public function test_the_stored_body_is_never_modified(): void
    {
        [$admin, $conversation, $tenant] = $this->conversationWithBody(self::BODY);

        $this->actingAs($admin)
            ->getJson($this->urlFor($tenant, "/api/conversations/{$conversation->id}"))
            ->assertOk();

        // The whole reason the split happens on read: rendering must not be
        // able to cost us the original, however wrong the heuristic turns out
        // to be.
        $stored = $this->asTenant($tenant, fn () => Message::sole());
        $this->assertSame(self::BODY, $stored->body_text);
    }

    public function test_a_message_without_a_quote_reports_null(): void
    {
        $body = 'I asked for a reset three times and nothing arrived.';

        [$admin, $conversation, $tenant] = $this->conversationWithBody($body);

        $response = $this->actingAs($admin)
            ->getJson($this->urlFor($tenant, "/api/conversations/{$conversation->id}"))
            ->assertOk();

        $response->assertJsonPath('data.messages.0.body_text', $body);
        $response->assertJsonPath('data.messages.0.body_quoted', null);
    }
}
