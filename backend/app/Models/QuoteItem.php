<?php

namespace App\Models;

use Database\Factories\QuoteItemFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['quote_id', 'product_id', 'quantity', 'quantite_facturee', 'unit_price', 'total'])]
class QuoteItem extends Model
{
    /** @use HasFactory<QuoteItemFactory> */
    use HasFactory;

    /** @var list<string> */
    protected $appends = ['quantite_restante'];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:4',
            'quantite_facturee' => 'decimal:4',
            'unit_price' => 'decimal:4',
            'total' => 'decimal:4',
        ];
    }

    /** Quantité encore à facturer (proforma basculée en facture par parties). */
    public function getQuantiteRestanteAttribute(): float
    {
        return max(0.0, round((float) $this->quantity - (float) $this->quantite_facturee, 4));
    }

    public function quote(): BelongsTo
    {
        return $this->belongsTo(Quote::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }
}
