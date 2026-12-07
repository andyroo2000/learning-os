<?php

namespace App\Domain\Study\ClozeConversion;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

class ClozeConversionPlan extends Model
{
    use HasUlids;

    protected function casts(): array
    {
        return ['user_id' => 'integer', 'input' => 'array', 'before_cards' => 'array', 'applied_at' => 'datetime'];
    }
}
