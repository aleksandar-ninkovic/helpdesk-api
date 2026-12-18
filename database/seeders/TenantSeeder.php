<?php

namespace Database\Seeders;

use App\Enums\AssignmentStrategy;
use App\Enums\AuditAction;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\BusinessHour;
use App\Models\CannedResponse;
use App\Models\Inbox;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;

/**
 * Sets up each demo workspace described in database/demo/<slug>/workspace.php:
 * the company, its staff, inboxes, business hours and canned responses.
 *
 * Conversations are not made here. DemoConversationSeeder plays those through
 * the application afterwards, because they are the part worth showing and
 * writing them directly would bypass everything that handles them.
 *
 * Logins keep their role-based addresses (owner@acme.test and so on), with
 * real names attached, so anyone trying the app can tell from the login screen
 * which role they are about to see.
 */
class TenantSeeder extends Seeder
{
    public function run(TenantContext $context): void
    {
        // Dated a few weeks back, so the workspaces predate the conversations
        // they hold rather than appearing to have been created after them.
        Carbon::setTestNow(now()->subDays(40)->setTime(10, 0));

        try {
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

            foreach (glob(database_path('demo/*/workspace.php')) as $file) {
                $workspace = require $file;
                $slug = basename(dirname($file));

                $tenant = Tenant::firstOrCreate(
                    ['slug' => $slug],
                    ['name' => $workspace['name'], 'timezone' => $workspace['timezone']],
                );

                // Seeding runs in the console, where no tenant is resolved from
                // a request, so the context has to be set explicitly, exactly as
                // a queued job would have to.
                $context->runFor($tenant, function () use ($tenant, $workspace) {
                    $this->seedWorkspace($tenant, $workspace);
                });
            }
        } finally {
            Carbon::setTestNow();
        }
    }

    private function seedWorkspace(Tenant $tenant, array $workspace): void
    {
        $staff = [];

        foreach ($workspace['staff'] as $login => [$first, $last, $role]) {
            $staff[$login] = User::firstOrCreate(
                ['email' => "{$login}@{$tenant->slug}.test"],
                [
                    'name' => "{$first} {$last}",
                    'first_name' => $first,
                    'last_name' => $last,
                    'password' => Hash::make('password'),
                    'role' => UserRole::from($role),
                ],
            );
        }

        // Nothing below is safe to repeat, and the users above are what an
        // earlier run would have left behind.
        if (Inbox::query()->exists()) {
            return;
        }

        $owner = $staff['owner'];

        $tenant->update($workspace['profile']);
        AuditLog::record(AuditAction::TenantProfileUpdated, $tenant, [
            'fields' => array_keys($workspace['profile']),
        ], actor: $owner);

        foreach ($workspace['hours'] as $day => [$opens, $closes]) {
            BusinessHour::create(['day_of_week' => $day, 'opens_at' => $opens, 'closes_at' => $closes]);
        }
        AuditLog::record(AuditAction::BusinessHoursUpdated, $tenant, actor: $owner);

        foreach ($workspace['inboxes'] as $local => $inbox) {
            $created = Inbox::create([
                'name' => $inbox['name'],
                'address' => "{$local}@{$tenant->slug}.test",
                'assignment_strategy' => AssignmentStrategy::from($inbox['assignment']),
                'signature' => $inbox['signature'] ?? null,
            ]);

            $created->members()->sync(collect($inbox['members'])->map(fn ($login) => $staff[$login]->id));

            AuditLog::record(AuditAction::InboxCreated, $created, [
                'members' => $created->members()->pluck('users.id')->all(),
            ], actor: $owner);
        }

        foreach ($workspace['canned_responses'] as $response) {
            CannedResponse::create([
                'user_id' => isset($response['owner']) ? $staff[$response['owner']]->id : null,
                'name' => $response['name'],
                'shortcode' => $response['shortcode'],
                'body' => trim($response['body']),
            ]);
        }
    }
}
