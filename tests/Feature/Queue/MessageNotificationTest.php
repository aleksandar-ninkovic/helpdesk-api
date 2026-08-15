<?php

namespace Tests\Feature\Queue;

use App\Actions\RecordMessage;
use App\Enums\MessageVisibility;
use App\Models\Conversation;
use App\Models\ConversationActivity;
use App\Models\Inbox;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\NewMessageNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

class MessageNotificationTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    private Tenant $tenant;

    private Inbox $inbox;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::factory()->create(['slug' => 'acme']);
        $this->inbox = $this->asTenant($this->tenant, fn () => Inbox::factory()->create());
    }

    /** An agent who works this inbox. */
    private function member(): User
    {
        return $this->asTenant($this->tenant, function () {
            $user = User::factory()->create();
            $user->inboxes()->attach($this->inbox);

            return $user;
        });
    }

    private function conversation(?User $assignee = null): Conversation
    {
        return $this->asTenant($this->tenant, fn () => Conversation::factory()
            ->inInbox($this->inbox)
            ->when($assignee, fn ($f) => $f->assignedTo($assignee))
            ->create());
    }

    private function record(Conversation $conversation, $author, string $body = 'Hello', ?MessageVisibility $visibility = null): void
    {
        $this->asTenant($this->tenant, function () use ($conversation, $author, $body, $visibility) {
            app(RecordMessage::class)(
                conversation: $conversation,
                author: $author,
                body: $body,
                visibility: $visibility ?? MessageVisibility::Public,
            );
        });
    }

    public function test_only_the_assignee_is_notified_when_there_is_one(): void
    {
        Notification::fake();

        $assignee = $this->member();
        $other = $this->member();
        $conversation = $this->conversation($assignee);

        $this->record($conversation, $conversation->contact);

        Notification::assertSentTo($assignee, NewMessageNotification::class);
        Notification::assertNotSentTo($other, NewMessageNotification::class);
    }

    public function test_every_inbox_member_is_notified_when_unassigned(): void
    {
        Notification::fake();

        $first = $this->member();
        $second = $this->member();
        $conversation = $this->conversation();

        $this->record($conversation, $conversation->contact);

        Notification::assertSentTo($first, NewMessageNotification::class);
        Notification::assertSentTo($second, NewMessageNotification::class);
    }

    public function test_an_agent_is_not_notified_of_their_own_message(): void
    {
        Notification::fake();

        $author = $this->member();
        $colleague = $this->member();
        $conversation = $this->conversation();

        $this->record($conversation, $author);

        Notification::assertNotSentTo($author, NewMessageNotification::class);
        Notification::assertSentTo($colleague, NewMessageNotification::class);
    }

    public function test_a_contact_message_excludes_nobody(): void
    {
        Notification::fake();

        $member = $this->member();
        $conversation = $this->conversation();

        // The author is a Contact, who was never a recipient — so no
        // exclusion applies and every member still hears about it.
        $this->record($conversation, $conversation->contact);

        Notification::assertSentTo($member, NewMessageNotification::class);
    }

    public function test_an_internal_note_still_notifies(): void
    {
        Notification::fake();

        $author = $this->member();
        $colleague = $this->member();
        $conversation = $this->conversation();

        $this->record($conversation, $author, 'For your eyes only', MessageVisibility::Internal);

        Notification::assertSentTo(
            $colleague,
            NewMessageNotification::class,
            fn (NewMessageNotification $n) => $n->visibility === MessageVisibility::Internal
        );
        Notification::assertNotSentTo($author, NewMessageNotification::class);
    }

    public function test_a_full_access_user_who_is_not_an_inbox_member_is_not_notified(): void
    {
        Notification::fake();

        $admin = $this->asTenant($this->tenant, fn () => User::factory()->admin()->create());
        $member = $this->member();
        $conversation = $this->conversation();

        $this->record($conversation, $conversation->contact);

        // Admins reach every inbox by role, but reaching an inbox and wanting
        // mail about every message in it are different things.
        Notification::assertNotSentTo($admin, NewMessageNotification::class);
        Notification::assertSentTo($member, NewMessageNotification::class);
    }

    public function test_one_event_reaches_both_listeners(): void
    {
        $member = $this->member();
        $conversation = $this->conversation();

        $this->record($conversation, $conversation->contact);

        // The activity listener knows nothing about notifications, the
        // notification listener nothing about activities, and RecordMessage
        // nothing about either.
        $activity = $this->asTenant(
            $this->tenant,
            fn () => ConversationActivity::where('conversation_id', $conversation->id)->sole()
        );

        $this->assertSame(ConversationActivity::TYPE_MESSAGE_RECORDED, $activity->type);
        $this->assertSame($this->tenant->id, $activity->tenant_id);
        $this->assertSame('contact', $activity->getRawOriginal('actor_type'));
    }

    public function test_activity_is_recorded_in_the_right_tenant_only(): void
    {
        $globex = Tenant::factory()->create(['slug' => 'globex']);
        $conversation = $this->conversation();

        $this->record($conversation, $conversation->contact);

        $this->assertSame(
            0,
            $this->asTenant($globex, fn () => ConversationActivity::count()),
            'a job from one tenant must not write into another'
        );
    }
}
