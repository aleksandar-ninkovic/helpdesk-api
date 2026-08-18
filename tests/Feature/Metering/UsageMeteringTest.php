<?php

namespace Tests\Feature\Metering;

use App\Models\Tenant;
use App\Models\UsageEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Metering exists ahead of any billing model, because counters cannot be
 * backfilled. These cover the two properties that make the table worth having
 * at all: it never double-counts, and it never holds anything about a person.
 */
class UsageMeteringTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    public function test_usage_is_recorded_against_the_current_tenant(): void
    {
        $acme = Tenant::factory()->create(['slug' => 'acme']);

        $this->asTenant($acme, fn () => UsageEvent::record('ai.tokens.input', 1200));

        $event = UsageEvent::acrossAllTenants()->sole();

        $this->assertSame($acme->id, $event->tenant_id);
        $this->assertSame('ai.tokens.input', $event->metric);
        $this->assertSame(1200, $event->quantity);
        $this->assertNotNull($event->occurred_at);
    }

    public function test_the_same_idempotency_key_is_only_counted_once(): void
    {
        $acme = Tenant::factory()->create(['slug' => 'acme']);

        // A queued job that times out and retries would otherwise bill the
        // same work twice, with nothing downstream able to tell.
        $this->asTenant($acme, function () {
            UsageEvent::record('ai.tokens.input', 1200, 'message:42');
            UsageEvent::record('ai.tokens.input', 1200, 'message:42');
        });

        $this->assertSame(1, UsageEvent::acrossAllTenants()->count());
    }

    public function test_usage_without_a_key_is_counted_every_time(): void
    {
        $acme = Tenant::factory()->create(['slug' => 'acme']);

        // Not everything can name itself. Where a caller has no natural key,
        // recording twice is the honest default — under-counting silently
        // would be worse than the risk of a duplicate.
        $this->asTenant($acme, function () {
            UsageEvent::record('api.requests', 1);
            UsageEvent::record('api.requests', 1);
        });

        $this->assertSame(2, UsageEvent::acrossAllTenants()->count());
    }

    public function test_one_tenants_usage_is_not_visible_to_another(): void
    {
        $acme = Tenant::factory()->create(['slug' => 'acme']);
        $globex = Tenant::factory()->create(['slug' => 'globex']);

        $this->asTenant($acme, fn () => UsageEvent::record('ai.tokens.input', 1200));

        $this->assertSame(0, $this->asTenant($globex, fn () => UsageEvent::count()));
        $this->assertSame(1, $this->asTenant($acme, fn () => UsageEvent::count()));
    }

    public function test_the_table_holds_no_personal_data(): void
    {
        // Structural rather than a matter of discipline: there is no column a
        // name, address or message body could be put in, which is what lets an
        // append-only table coexist with the right to erasure.
        $columns = array_map(
            fn ($c) => $c->Field,
            DB::select('SHOW COLUMNS FROM usage_events')
        );

        sort($columns);

        $this->assertSame(
            ['created_at', 'id', 'idempotency_key', 'metric', 'occurred_at', 'quantity', 'tenant_id'],
            $columns,
            'a new column here needs deliberate thought about erasure'
        );
    }

    public function test_a_request_records_when_the_user_was_last_seen(): void
    {
        $acme = Tenant::factory()->create(['slug' => 'acme']);
        $user = $this->asTenant($acme, fn () => User::factory()->admin()->create());

        $this->assertNull($user->last_seen_at);

        $this->actingAs($user)
            ->getJson($this->urlFor($acme, '/api/conversations'))
            ->assertOk();

        $this->assertNotNull($user->fresh()->last_seen_at);
    }

    public function test_the_user_list_exposes_when_someone_was_last_seen(): void
    {
        $acme = Tenant::factory()->create(['slug' => 'acme']);

        [$admin, $dormant] = $this->asTenant($acme, fn () => [
            User::factory()->admin()->create(),
            User::factory()->create(['last_seen_at' => null]),
        ]);

        $response = $this->actingAs($admin)
            ->getJson($this->urlFor($acme, '/api/users'))
            ->assertOk();

        // An admin deciding whether a seat is worth paying for needs to see
        // this; it is the first thing the column is useful for, long before
        // any billing exists.
        $response->assertJsonPath(
            'data.'.$this->indexOf($response->json('data'), $dormant->id).'.last_seen_at',
            null
        );
    }

    /** @param array<int, array<string, mixed>> $rows */
    private function indexOf(array $rows, int $id): int
    {
        foreach ($rows as $index => $row) {
            if ($row['id'] === $id) {
                return $index;
            }
        }

        $this->fail("user {$id} was not in the list");
    }

    public function test_last_seen_is_not_rewritten_on_every_request(): void
    {
        $acme = Tenant::factory()->create(['slug' => 'acme']);
        $user = $this->asTenant($acme, fn () => User::factory()->admin()->create());

        $this->actingAs($user)->getJson($this->urlFor($acme, '/api/conversations'))->assertOk();
        $first = $user->fresh()->last_seen_at;

        $this->actingAs($user)->getJson($this->urlFor($acme, '/api/conversations'))->assertOk();

        // Throttled to a window, so the column doesn't put an UPDATE in front
        // of every read to answer a question asked once a month.
        $this->assertTrue($first->equalTo($user->fresh()->last_seen_at));
    }

    public function test_touching_last_seen_does_not_look_like_an_edit(): void
    {
        $acme = Tenant::factory()->create(['slug' => 'acme']);
        $user = $this->asTenant($acme, fn () => User::factory()->admin()->create());
        $updatedAt = $user->updated_at;

        $this->travel(1)->minutes();

        $this->actingAs($user)->getJson($this->urlFor($acme, '/api/conversations'))->assertOk();

        // An audit trail showing every user edited on every request would be
        // worse than not having one.
        $this->assertTrue($updatedAt->equalTo($user->fresh()->updated_at));
    }
}
