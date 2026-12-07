<?php

namespace App\Domain\Study\ClozeOffline;

use Illuminate\Database\Eloquent\Model;

class ClozeOfflineLease extends Model
{
    public $incrementing = false;

    public $timestamps = false;

    protected $keyType = 'string';

    protected $dateFormat = 'Y-m-d H:i:s.v';

    protected function casts(): array
    {
        return ['snapshot' => 'array', 'issued_at' => 'datetime', 'expires_at' => 'datetime'];
    }
}
