<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * One interval a tenant is open, in their own local time.
 *
 * @property int $day_of_week 0 = Sunday, matching Carbon
 * @property string $opens_at 'HH:MM:SS' local wall clock
 * @property string $closes_at 'HH:MM:SS' local wall clock
 */
class BusinessHour extends Model
{
    use BelongsToTenant, HasFactory;

    protected $fillable = ['day_of_week', 'opens_at', 'closes_at'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['day_of_week' => 'integer'];
    }

    /**
     * Whether this interval runs past midnight into the following day, e.g.
     * 22:00–02:00 on a desk that covers the night.
     */
    public function crossesMidnight(): bool
    {
        return $this->closes_at <= $this->opens_at;
    }
}
