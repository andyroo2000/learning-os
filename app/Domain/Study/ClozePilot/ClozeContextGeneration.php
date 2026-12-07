<?php

namespace App\Domain\Study\ClozePilot;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

class ClozeContextGeneration extends Model
{
    use HasUlids;

    protected function casts(): array
    {
        return ['input' => 'array', 'result' => 'array', 'editor_version' => 'integer', 'user_id' => 'integer'];
    }

    public function terminal(): bool
    {
        return in_array($this->status, ['ready', 'stale', 'failed'], true);
    }
}
