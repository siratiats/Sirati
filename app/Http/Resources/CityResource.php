<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\City */
class CityResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'code' => $this->code,
            'name_ar' => $this->name_ar,
            'name_en' => $this->name_en,
            'region' => $this->region,
            'province_ar' => $this->province_ar,
            'province_en' => $this->province_en,
            'synonyms' => $this->synonyms ?? [],
            'sort_order' => $this->sort_order,
        ];
    }
}
