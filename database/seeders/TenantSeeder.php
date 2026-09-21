<?php

namespace Database\Seeders;

use App\Enums\AssignmentStrategy;
use App\Enums\ConversationStatus;
use App\Enums\UserRole;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Inbox;
use App\Models\Message;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class TenantSeeder extends Seeder
{
    public function run(): void
    {
        $tenants = [
            ['name' => 'Acme', 'slug' => 'acme'],
            ['name' => 'Globex', 'slug' => 'globex'],
        ];

        // Platform staff belong to no tenant, so this must happen outside
        // any TenantContext or BelongsToTenant would stamp one.
        User::firstOrCreate(
            ['email' => 'platform@helpdesk.test'],
            [
                'name' => 'Platform Admin',
                'password' => Hash::make('password'),
                'role' => UserRole::PlatformAdmin,
            ],
        );

        foreach ($tenants as $attributes) {
            $tenant = Tenant::firstOrCreate(['slug' => $attributes['slug']], $attributes);

            // Seeding runs in the console, where no tenant is resolved from a
            // request, so the context has to be set explicitly, exactly as a
            // queued job would have to.
            app(TenantContext::class)->runFor($tenant, function () use ($tenant) {
                $this->seedTenant($tenant);
            });
        }
    }

    private function seedTenant(Tenant $tenant): void
    {
        $owner = User::firstOrCreate(
            ['email' => "owner@{$tenant->slug}.test"],
            [
                'name' => "{$tenant->name} Owner",
                'password' => Hash::make('password'),
                'role' => UserRole::Owner,
            ],
        );

        // A second full-access user, so the owner/admin distinction is
        // visible without editing data.
        User::firstOrCreate(
            ['email' => "admin@{$tenant->slug}.test"],
            [
                'name' => "{$tenant->name} Admin",
                'password' => Hash::make('password'),
                'role' => UserRole::Admin,
            ],
        );

        // An agent with access to support only, so the difference between
        // admin reach and inbox membership is visible without editing data.
        $agent = User::firstOrCreate(
            ['email' => "agent@{$tenant->slug}.test"],
            [
                'name' => "{$tenant->name} Agent",
                'password' => Hash::make('password'),
                'role' => UserRole::Agent,
            ],
        );

        // A second agent, so round-robin has something to round-robin
        // between. One agent makes every strategy look identical.
        $second = User::firstOrCreate(
            ['email' => "agent2@{$tenant->slug}.test"],
            [
                'name' => "{$tenant->name} Second Agent",
                'password' => Hash::make('password'),
                'role' => UserRole::Agent,
            ],
        );

        $support = Inbox::firstOrCreate(
            ['address' => "support@{$tenant->slug}.test"],
            ['name' => 'Support', 'assignment_strategy' => AssignmentStrategy::RoundRobin],
        );

        $billing = Inbox::firstOrCreate(
            ['address' => "billing@{$tenant->slug}.test"],
            ['name' => 'Billing'],
        );

        // Support takes turns between the two agents; billing is left manual,
        // so both halves of the setting are visible side by side.
        $agent->inboxes()->syncWithoutDetaching([$support->id]);
        $second->inboxes()->syncWithoutDetaching([$support->id]);

        if (Conversation::query()->exists()) {
            return;
        }

        $this->seedThread(
            $support,
            'ana@example.com',
            'Ana Petrović',
            'Password reset email never arrives',
            "I've asked for a reset three times and nothing turns up, spam included.",
            $owner,
            "Checked the logs — they're being accepted then bounced at their end.",
            ConversationStatus::Open,
        );

        $this->seedThread(
            $billing,
            'finance@example.org',
            'Marko Ilić',
            'Duplicate charge on invoice 2291',
            'We appear to have been billed twice for the same month.',
            $owner,
            'Confirmed a duplicate. Refund raised, should land in a few days.',
            ConversationStatus::Resolved,
        );
    }

    private function seedThread(
        Inbox $inbox,
        string $email,
        string $name,
        string $subject,
        string $inbound,
        User $agent,
        string $reply,
        ConversationStatus $status,
    ): void {
        $contact = Contact::firstOrCreate(['email' => $email], ['name' => $name]);

        $conversation = Conversation::create([
            'inbox_id' => $inbox->id,
            'contact_id' => $contact->id,
            'subject' => $subject,
            'status' => $status,
        ]);

        $this->addMessage($conversation, $contact, $inbound);
        $this->addMessage($conversation, $agent, $reply);
    }

    private function addMessage(Conversation $conversation, Contact|User $author, string $body): void
    {
        $message = Message::make(['body_text' => $body]);
        $message->conversation()->associate($conversation);
        $message->author()->associate($author);
        $message->save();
    }
}
