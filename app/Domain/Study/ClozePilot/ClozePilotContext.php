<?php

namespace App\Domain\Study\ClozePilot;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

class ClozePilotContext extends Model
{
    use HasUlids;

    protected function casts(): array
    {
        return [
            'bundle' => 'array', 'disabled_at' => 'datetime', 'removed_at' => 'datetime',
            'draft' => 'array', 'published_content' => 'array',
            'revision' => 'integer', 'editor_version' => 'integer', 'evidence_version' => 'integer',
        ];
    }
}
