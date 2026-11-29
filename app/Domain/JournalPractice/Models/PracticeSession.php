<?php

namespace App\Domain\JournalPractice\Models;

use App\Domain\Journal\Models\JournalEntry;
use App\Models\Concerns\ResolvesCanonicalUlidRouteBindings;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PracticeSession extends Model
{
    use HasUlids, ResolvesCanonicalUlidRouteBindings;

    protected $table = 'journal_practice_sessions';

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['state' => 'array', 'source' => 'array', 'version' => 'integer', 'user_id' => 'integer'];
    }

    public function entry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'entry_id');
    }
}
