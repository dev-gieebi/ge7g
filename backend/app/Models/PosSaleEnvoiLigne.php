<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['pos_sale_envoi_id', 'pos_sale_item_id', 'quantity'])]
class PosSaleEnvoiLigne extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:4',
        ];
    }

    public function envoi(): BelongsTo
    {
        return $this->belongsTo(PosSaleEnvoi::class, 'pos_sale_envoi_id');
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(PosSaleItem::class, 'pos_sale_item_id');
    }
}
