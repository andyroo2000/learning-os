<?php

namespace App\Domain\JournalPractice\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PracticeOperation extends Model
{
    protected $table = 'journal_practice_operations';

    protected $guarded = ['*'];

    public $incrementing = false;

    protected $keyType = 'string';

    protected function casts(): array
    {
        return ['input' => 'array', 'draft' => 'array', 'repairs' => 'integer', 'attempt' => 'integer'];
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(PracticeSession::class, 'session_id');
    }
}
