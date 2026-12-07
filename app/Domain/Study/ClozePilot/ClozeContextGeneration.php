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

    public function expire(): void
    {
        if (! $this->terminal() && $this->created_at->addHours(3)->lte(now())) {
            $this->status = 'failed';
            $this->error = 'Generation expired. Start a new request.';
            $this->saveOrFail();
        }
    }
}
