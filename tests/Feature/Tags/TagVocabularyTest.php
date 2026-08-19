<?php

namespace Tests\Feature\Tags;

use App\Actions\MergeTags;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Tag;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * The vocabulary has to stay usable without relying on anyone following a
 * convention, because tags feed routing, reporting and AI triage — all three
 * of which degrade badly on a mess.
 */
class TagVocabularyTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    private Tenant $acme;

    protected function setUp(): void
    {
        parent::setUp();

        $this->acme = Tenant::factory()->create(['slug' => 'acme']);
    }

    public function test_names_are_normalised_on_the_way_in(): void
    {
        $tag = $this->asTenant($this->acme, fn () => Tag::factory()->create(['name' => '  Billing  ']));

        $this->assertSame('billing', $tag->name);
    }

    public function test_runs_of_whitespace_are_collapsed(): void
    {
        // "past  due" and "past due" are the same tag to everyone except a
        // string compare.
        $tag = $this->asTenant($this->acme, fn () => Tag::factory()->create(['name' => 'Past   Due']));

        $this->assertSame('past due', $tag->name);
    }

    public function test_a_duplicate_is_impossible_rather_than_discouraged(): void
    {
        $this->asTenant($this->acme, function () {
            Tag::factory()->create(['name' => 'billing']);

            // Normalising on write is what makes the unique index a real
            // guarantee: this differs only in case and spacing, so it lands on
            // the same stored name and the database refuses it.
            $this->expectException(QueryException::class);

            Tag::factory()->create(['name' => ' Billing ']);
        });
    }

    public function test_the_same_name_may_exist_in_another_tenant(): void
    {
        $globex = Tenant::factory()->create(['slug' => 'globex']);

        $this->asTenant($this->acme, fn () => Tag::factory()->create(['name' => 'billing']));
        $this->asTenant($globex, fn () => Tag::factory()->create(['name' => 'billing']));

        $this->assertSame(1, $this->asTenant($this->acme, fn () => Tag::count()));
        $this->assertSame(1, $this->asTenant($globex, fn () => Tag::count()));
    }

    public function test_one_vocabulary_serves_conversations_and_contacts(): void
    {
        $this->asTenant($this->acme, function () {
            $tag = Tag::factory()->create(['name' => 'enterprise']);
            $conversation = Conversation::factory()->create();
            $contact = Contact::factory()->create();

            $conversation->tags()->attach($tag);
            $contact->tags()->attach($tag);

            // "enterprise" is plausibly both a thread and a customer thing,
            // which is why the vocabulary is shared rather than split in two.
            $this->assertSame(1, $conversation->tags()->count());
            $this->assertSame(1, $contact->tags()->count());
            $this->assertSame(2, $tag->usageCount());
        });
    }

    public function test_applying_the_same_tag_twice_is_still_once(): void
    {
        $this->asTenant($this->acme, function () {
            $tag = Tag::factory()->create();
            $conversation = Conversation::factory()->create();

            $conversation->tags()->attach($tag);

            $this->expectException(QueryException::class);

            $conversation->tags()->attach($tag);
        });
    }

    public function test_merging_moves_everything_onto_the_survivor(): void
    {
        $this->asTenant($this->acme, function () {
            $loser = Tag::factory()->create(['name' => 'refund-request']);
            $winner = Tag::factory()->create(['name' => 'refund']);

            $first = Conversation::factory()->create();
            $second = Conversation::factory()->create();
            $first->tags()->attach($loser);
            $second->tags()->attach($loser);

            $moved = app(MergeTags::class)($loser, $winner);

            $this->assertSame(2, $moved);
            $this->assertSame(['refund'], $first->fresh()->tags->pluck('name')->all());
            $this->assertSame(['refund'], $second->fresh()->tags->pluck('name')->all());
            $this->assertNull(Tag::find($loser->getKey()));
        });
    }

    public function test_merging_leaves_something_tagged_once_when_it_had_both(): void
    {
        $this->asTenant($this->acme, function () {
            $loser = Tag::factory()->create(['name' => 'refund-request']);
            $winner = Tag::factory()->create(['name' => 'refund']);

            $conversation = Conversation::factory()->create();
            $conversation->tags()->attach([$loser->getKey(), $winner->getKey()]);

            // Moving this row would collide with the unique index, so it is
            // dropped instead. Merging two tags means ending up with one.
            $moved = app(MergeTags::class)($loser, $winner);

            $this->assertSame(0, $moved);
            $this->assertSame(['refund'], $conversation->fresh()->tags->pluck('name')->all());
        });
    }

    public function test_merging_carries_contacts_as_well_as_conversations(): void
    {
        $this->asTenant($this->acme, function () {
            $loser = Tag::factory()->create(['name' => 'vip-customer']);
            $winner = Tag::factory()->create(['name' => 'vip']);

            $contact = Contact::factory()->create();
            $contact->tags()->attach($loser);

            app(MergeTags::class)($loser, $winner);

            $this->assertSame(['vip'], $contact->fresh()->tags->pluck('name')->all());
        });
    }

    public function test_a_tag_cannot_be_merged_into_itself(): void
    {
        $this->asTenant($this->acme, function () {
            $tag = Tag::factory()->create();

            $this->expectException(RuntimeException::class);

            app(MergeTags::class)($tag, $tag);
        });
    }

    public function test_usage_counts_are_what_make_tidying_targeted(): void
    {
        $this->asTenant($this->acme, function () {
            $used = Tag::factory()->create(['name' => 'billing']);
            $stray = Tag::factory()->create(['name' => 'biling']);

            Conversation::factory()->count(3)->create()->each(fn ($c) => $c->tags()->attach($used));
            Conversation::factory()->create()->tags()->attach($stray);

            // The tail of once-used tags is where the duplicates live, which
            // is the whole reason the admin screen shows counts.
            $this->assertSame(3, $used->usageCount());
            $this->assertSame(1, $stray->usageCount());
        });
    }

    public function test_a_tag_records_who_applied_it(): void
    {
        $this->asTenant($this->acme, function () {
            $agent = User::factory()->create();
            $tag = Tag::factory()->create();
            $conversation = Conversation::factory()->create();

            $conversation->tags()->attach($tag, ['applied_by_id' => $agent->getKey()]);

            // Nullable, because automation will apply tags too and a rule is
            // not a user — but when a person does it, it is recorded.
            $this->assertSame(
                $agent->getKey(),
                $conversation->fresh()->tags->first()->pivot->applied_by_id
            );
        });
    }
}
