<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class UserResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'mobile' => $this->mobile,
            'pan' => $this->pan,
            'dob' => $this->dob?->format('Y-m-d'),
            'preferred_language' => $this->preferred_language,
            'email_verified' => $this->email_verified_at !== null,
            'kind' => $this->resource->kind(),
            'registration_no' => $this->registration_no,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
