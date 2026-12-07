<?php

namespace App\Domain\Study\ClozePilot;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

class ClozePilotTarget extends Model
{
    use HasUlids;

    protected function casts(): array
    {
        return ['remaining_context_ids' => 'array', 'cycle' => 'integer', 'user_id' => 'integer',
            'policy_settings' => 'array', 'policy_state' => 'array', 'policy_version' => 'integer', 'production_activated_at' => 'datetime'];
    }
}
