<?php

namespace App\Domain\Study\ClozePilot;

use Illuminate\Database\Eloquent\Model;

class ClozePlaybackReceipt extends Model
{
    public $incrementing = false;

    public $timestamps = false;

    protected $keyType = 'string';

    protected $dateFormat = 'Y-m-d H:i:s.v';

    protected function casts(): array
    {
        return ['input' => 'array', 'outcome' => 'array', 'created_at' => 'datetime'];
    }
}
