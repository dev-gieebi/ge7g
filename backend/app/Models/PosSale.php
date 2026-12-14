<?php

namespace App\Models;

use App\Models\Concerns\AUneCleUrl;
use Database\Factories\PosSaleFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

#[Fillable(['number', 'user_id', 'zone_id', 'quote_id', 'customer_name', 'customer_phone', 'customer_address', 'subtotal', 'discount_rate', 'tax_type', 'tax_rate', 'tax_amount', 'tax_details', 'total', 'payment_method', 'amount_received', 'avance', 'status', 'source', 'annulee', 'facture_id', 'soldee_le'])]
class PosSale extends Model
{
    /** Clé opaque dans les adresses (URL) à la place de l'identifiant. */
    use AUneCleUrl;

    /** @use HasFactory<PosSaleFactory> */
    use HasFactory;

    /** @var list<string> */
    protected $appends = ['delivery_status', 'cle'];

    protected function casts(): array
    {
        return [
            'subtotal' => 'decimal:4',
            'discount_rate' => 'decimal:4',
            'tax_rate' => 'decimal:4',
            'tax_amount' => 'decimal:4',
            'tax_details' => 'array',
            'total' => 'decimal:4',
            'amount_received' => 'decimal:4',
            'avance' => 'decimal:2',
            'soldee_le' => 'datetime',
        ];
    }

    /**
     * LIVREE / PARTIELLEMENT_LIVREE / A_LIVRER selon les quantités livrées.
     * Nécessite la relation `items` (chargée en eager loading par le contrôleur).
     */
    public function getDeliveryStatusAttribute(): string
    {
        $ordered = (float) $this->items->sum('quantity');
        $delivered = (float) $this->items->sum('delivered_quantity');

        if ($ordered <= 0 || $delivered >= $ordered) {
            return 'LIVREE';
        }

        return $delivered > 0 ? 'PARTIELLEMENT_LIVREE' : 'A_LIVRER';
    }

    public function cashier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function zone(): BelongsTo
    {
        return $this->belongsTo(Zone::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(PosSaleItem::class);
    }

    /** Envois (un par chauffeur) : bons de livraison et listes de colisage. */
    public function envois(): HasMany
    {
        return $this->hasMany(PosSaleEnvoi::class)->orderBy('rang');
    }

    /** Frais annexes (manutention, livraison…) imprimés sur le document. */
    public function extras(): MorphMany
    {
        return $this->morphMany(Extra::class, 'extraable');
    }
}
