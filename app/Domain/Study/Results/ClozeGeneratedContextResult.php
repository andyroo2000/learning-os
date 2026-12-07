<?php

namespace App\Domain\Study\Results;

use App\Domain\Media\Models\MediaAsset;

final readonly class ClozeGeneratedContextResult
{
    public function __construct(public array $fields, public ?MediaAsset $media = null) {}
}
