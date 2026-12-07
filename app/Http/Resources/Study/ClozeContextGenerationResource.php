<?php

namespace App\Http\Resources\Study;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ClozeContextGenerationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return ['id' => $this->id, 'contextId' => $this->context_id, 'kind' => $this->kind,
            'status' => $this->status, 'error' => $this->error, 'expectedVersion' => $this->editor_version];
    }
}
