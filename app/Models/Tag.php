<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * One entry in a tenant's shared vocabulary.
 *
 * @property string $name normalised on write
 * @property string $colour
 */
class Tag extends Model
{
    use BelongsToTenant, HasFactory;

    protected $fillable = ['name', 'colour'];

    /**
     * Normalised as it is set, not as it is read.
     *
     * Doing it here makes the unique index on (tenant_id, name) the actual
     * guarantee rather than an approximation: "Billing", "billing " and
     * "billing" all become the same stored string, so the second one is
     * rejected by the database instead of relying on anyone comparing
     * carefully. It removes a whole class of duplicate rather than
     * discouraging it.
     */
    protected function name(): Attribute
    {
        return Attribute::set(fn (string $value) => static::normalise($value));
    }

    /**
     * The canonical form of a tag name.
     *
     * Public and static so the unique index, the picker and any importer all
     * agree on what "the same tag" means, rather than each approximating it.
     *
     * @return string lowercased, trimmed, with runs of whitespace collapsed
     */
    public static function normalise(string $name): string
    {
        // Collapses runs of whitespace as well as trimming, because "past  due"
        // and "past due" are the same tag to everyone except a string compare.
        return Str::lower(trim((string) preg_replace('/\s+/u', ' ', $name)));
    }

    /** How many things carry this tag — the number that makes tidying targeted. */
    public function usageCount(): int
    {
        return $this->taggables()->count();
    }

    /**
     * The pivot rows carrying this tag, across every kind of thing it hangs
     * off. Counted for usage, and rewritten by a merge.
     *
     * @return HasMany<Taggable, $this>
     */
    public function taggables()
    {
        return $this->hasMany(Taggable::class);
    }
}
