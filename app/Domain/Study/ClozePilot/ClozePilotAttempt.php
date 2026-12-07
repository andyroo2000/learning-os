<?php

namespace App\Domain\Study\ClozePilot;

use App\Domain\Flashcards\Models\Card;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

class ClozePilotAttempt extends Model
{
    use HasUlids;

    protected $dateFormat = 'Y-m-d H:i:s.v';

    protected function casts(): array
    {
        return [
            'card_snapshot' => 'array', 'exposed_at' => 'datetime',
            'revealed_at' => 'datetime', 'reviewed_at' => 'datetime',
        ];
    }

    public static function fingerprint(Card $card): string
    {
        return hash('sha256', json_encode([
            $card->content_revision, $card->study_status, $card->scheduler_state,
            $card->due_at, $card->last_reviewed_at,
        ], JSON_THROW_ON_ERROR));
    }
}
