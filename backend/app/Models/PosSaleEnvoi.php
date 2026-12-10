<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Envoi d'une vente : un chauffeur, son véhicule et les articles qu'il
 * transporte (bon de livraison + liste de colisage propres à l'envoi).
 */
#[Fillable(['pos_sale_id', 'rang', 'chauffeur', 'immatriculation', 'vehicule', 'user_id'])]
class PosSaleEnvoi extends Model
{
    protected $table = 'pos_sale_envois';

    public function posSale(): BelongsTo
    {
        return $this->belongsTo(PosSale::class);
    }

    public function lignes(): HasMany
    {
        return $this->hasMany(PosSaleEnvoiLigne::class);
    }
}
