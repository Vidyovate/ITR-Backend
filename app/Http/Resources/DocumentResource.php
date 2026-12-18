<?php

namespace App\Http\Resources;

use App\Tax\Documents\DocumentCatalog;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class DocumentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $def = DocumentCatalog::get($this->type);

        return [
            'id' => $this->id,
            'filing_id' => $this->filing_id,
            'type' => $this->type,
            'name' => $def['name'] ?? ['en' => $this->type, 'hi' => $this->type],
            'original_name' => $this->original_name,
            'mime' => $this->mime,
            'size' => $this->size,
            'status' => $this->status,
            'extraction_engine' => $this->extraction_engine,
            'confidence' => $this->confidence,
            'extracted_data' => $this->extracted_data,
            'confirmed_data' => $this->confirmed_data,
            'data' => $this->data(),
            'warnings' => $this->warnings ?? [],
            'error' => $this->resource->errorText('en'),
            'error_bi' => $this->resource->errorBi(),
            'password_protected' => $this->password_protected,
            'has_file' => (bool) $this->getRawOriginal('path'),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
