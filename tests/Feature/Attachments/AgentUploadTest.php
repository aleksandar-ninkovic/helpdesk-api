<?php

namespace Tests\Feature\Attachments;

use App\Mail\ConversationReply;
use App\Models\Attachment;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Inbox;
use App\Models\Message;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

class AgentUploadTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    private Tenant $acme;

    private Inbox $inbox;

    private Conversation $conversation;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        Storage::fake('s3');

        $this->acme = Tenant::factory()->create(['slug' => 'acme']);

        [$this->inbox, $this->conversation] = $this->asTenant($this->acme, function () {
            $inbox = Inbox::factory()->create(['address' => 'support@acme.test']);
            $contact = Contact::factory()->create(['email' => 'ana@example.com']);

            return [$inbox, Conversation::factory()->inInbox($inbox)->from($contact)->create()];
        });
    }

    private function admin(): User
    {
        return $this->asTenant($this->acme, fn () => User::factory()->admin()->create());
    }

    /** Named submit(), not post(): post() is public on Laravel's TestCase. */
    private function submit(User $as, array $payload)
    {
        return $this->actingAs($as)->post(
            $this->urlFor($this->acme, "/api/conversations/{$this->conversation->id}/messages"),
            $payload,
        );
    }

    public function test_an_agent_can_reply_with_a_file(): void
    {
        Mail::fake();

        $response = $this->submit($this->admin(), [
            'body' => 'The signed copy is attached.',
            'attachments' => [UploadedFile::fake()->create('contract.pdf', 12, 'application/pdf')],
        ])->assertCreated();

        $response->assertJsonPath('data.attachments.0.filename', 'contract.pdf');

        $attachment = $this->asTenant($this->acme, fn () => Attachment::sole());
        Storage::disk('s3')->assertExists($attachment->path);
    }

    public function test_the_reply_leaves_with_its_files_attached(): void
    {
        Mail::fake();

        $this->submit($this->admin(), [
            'body' => 'The signed copy is attached.',
            'attachments' => [UploadedFile::fake()->create('contract.pdf', 12, 'application/pdf')],
        ])->assertCreated();

        // The ordering guarantee. Attachments are stored before
        // MessageRecorded is dispatched, so the listener that builds this mail
        // sees a message that already has them. Stored afterwards, the reply
        // would go out promising a file it didn't carry.
        Mail::assertSent(ConversationReply::class, function (ConversationReply $mail) {
            $attached = $mail->attachments();

            return count($attached) === 1;
        });
    }

    public function test_several_files_are_all_kept(): void
    {
        Mail::fake();

        $this->submit($this->admin(), [
            'body' => 'Both documents attached.',
            'attachments' => [
                UploadedFile::fake()->create('contract.pdf', 8, 'application/pdf'),
                UploadedFile::fake()->create('invoice.pdf', 8, 'application/pdf'),
            ],
        ])->assertCreated();

        $this->assertSame(2, $this->asTenant($this->acme, fn () => Attachment::count()));
    }

    public function test_a_note_may_carry_a_file_without_sending_anything(): void
    {
        Mail::fake();

        $this->submit($this->admin(), [
            'body' => 'Scan of what they sent by post.',
            'visibility' => 'internal',
            'attachments' => [UploadedFile::fake()->create('scan.pdf', 8, 'application/pdf')],
        ])->assertCreated();

        $this->assertSame(1, $this->asTenant($this->acme, fn () => Attachment::count()));

        // An internal note is internal whatever is attached to it.
        Mail::assertNothingSent();
    }

    public function test_an_oversized_file_is_rejected_before_anything_is_written(): void
    {
        Mail::fake();
        config(['attachments.max_bytes' => 1024]);

        $this->submit($this->admin(), [
            'body' => 'Too big.',
            'attachments' => [UploadedFile::fake()->create('huge.pdf', 5000, 'application/pdf')],
        ])->assertStatus(422);

        // Unlike inbound mail, where an oversized file is skipped so the
        // message survives, there is someone here who can be told and can try
        // again. Nothing is recorded at all.
        $this->assertSame(0, $this->asTenant($this->acme, fn () => Attachment::count()));
        $this->assertSame(0, $this->asTenant($this->acme, fn () => Message::count()));
        Mail::assertNothingSent();
    }

    public function test_too_many_files_are_rejected(): void
    {
        Mail::fake();

        $files = [];

        for ($i = 0; $i < 11; $i++) {
            $files[] = UploadedFile::fake()->create("f{$i}.pdf", 1, 'application/pdf');
        }

        $this->submit($this->admin(), ['body' => 'Everything.', 'attachments' => $files])
            ->assertStatus(422);

        $this->assertSame(0, $this->asTenant($this->acme, fn () => Message::count()));
    }

    public function test_an_agent_who_cannot_reply_cannot_upload(): void
    {
        Mail::fake();

        $outsider = $this->asTenant($this->acme, fn () => User::factory()->create());

        $this->submit($outsider, [
            'body' => 'Not mine to answer.',
            'attachments' => [UploadedFile::fake()->create('contract.pdf', 8, 'application/pdf')],
        ])->assertForbidden();

        $this->assertSame(0, $this->asTenant($this->acme, fn () => Attachment::count()));
    }
}
