<?php

namespace App\Domain\Study\ClozePilot;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

class ClozeContextRevision extends Model
{
    use HasUlids;

    public $timestamps = false;

    protected function casts(): array
    {
        return ['content' => 'array', 'bundle' => 'array', 'revision' => 'integer'];
    }
}
