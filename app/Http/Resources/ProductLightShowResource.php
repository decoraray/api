<?php

namespace App\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

class ProductLightShowResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return array|\Illuminate\Contracts\Support\Arrayable|\JsonSerializable
     */
    public function toArray($request)
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'slug' => $this->slug,
            'thumbnail' => $this->images->isNotEmpty() ? $this->thumbnail->imagePath  : null,
            'old_price' => $this->lowestOldPrice,
            'discount' => $this->deal ? $this->deal->discount : 0,
            'price' => $this->lowestPrice,
        ];
    }
}
