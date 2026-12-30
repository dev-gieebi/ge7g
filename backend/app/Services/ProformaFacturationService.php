<?php

namespace App\Services;

use App\Models\PosSale;
use App\Models\PosSaleItem;
use App\Models\Product;
use App\Models\Quote;
use App\Models\QuoteItem;
use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Proforma validée basculée en facture : les articles choisis deviennent une
 * vente (même client, ville, prix, remise et taxes que la proforma), livrée
 * tout de suite, donc sortie du stock. Une proforma peut être facturée en
 * plusieurs fois : un article entièrement facturé n'est plus proposé.
 */
class ProformaFacturationService
{
    public function __construct(private NumerotationService $numerotation) {}

    /**
     * @param  list<array{quote_item_id: int, quantity: numeric}>  $lignes
     */
    public function facturer(Quote $quote, array $lignes, string $modePaiement, User $user): PosSale
    {
        if (! in_array($quote->status, ['VALIDE', 'ENVOYE'], true)) {
            abort(422, 'Seule une proforma validée peut être basculée en facture.');
        }

        return DB::transaction(function () use ($quote, $lignes, $modePaiement, $user) {
            $items = $quote->items()->lockForUpdate()->get()->keyBy('id');
            $produits = Product::withTrashed()->whereKey($items->pluck('product_id'))->lockForUpdate()->get()->keyBy('id');

            $aFacturer = $this->verifierLignes($lignes, $items, $produits);
            // Premier passage en facture : les frais annexes de la proforma suivent.
            $premiereFacture = ! $quote->ventes()->exists();

            $sale = PosSale::create([
                'number' => $this->numerotation->nextAnneeDabord('VNT'),
                'user_id' => $user->id,
                'zone_id' => $quote->zone_id,
                'quote_id' => $quote->id,
                'customer_name' => $quote->customer_name,
                'customer_phone' => $quote->customer_phone,
                'customer_address' => $quote->customer_address,
                'discount_rate' => (float) $quote->discount_rate,
                'subtotal' => 0,
                'tax_type' => $quote->tax_type ?: 'AUCUNE',
                'tax_rate' => (float) $quote->tax_rate,
                'tax_amount' => 0,
                'total' => 0,
                'payment_method' => $modePaiement,
                'status' => 'PAYEE',
            ]);

            $subtotal = 0.0;
            foreach ($aFacturer as ['item' => $item, 'quantite' => $quantite]) {
                $produit = $produits->get($item->product_id);
                $total = round($quantite * (float) $item->unit_price, 4);

                PosSaleItem::create([
                    'pos_sale_id' => $sale->id,
                    'product_id' => $produit->id,
                    'quantity' => $quantite,
                    'delivered_quantity' => $quantite,
                    'unit_price' => $item->unit_price,
                    'total' => $total,
                ]);

                $produit->stock_quantity = round((float) $produit->stock_quantity - $quantite, 4);
                $produit->save();

                StockMovement::create([
                    'product_id' => $produit->id,
                    'type' => 'VENTE',
                    'quantity' => -$quantite,
                    'balance_after' => $produit->stock_quantity,
                    'reference_type' => 'PosSale',
                    'reference_id' => $sale->id,
                    'reference_number' => $sale->number,
                    'note' => 'Vente issue de la proforma '.$quote->number,
                    'user_id' => $user->id,
                ]);

                $item->quantite_facturee = round((float) $item->quantite_facturee + $quantite, 4);
                $item->save();

                $subtotal += $total;
            }

            $this->fixerTotaux($sale, $quote, $subtotal);

            if ($premiereFacture) {
                $sale->extras()->createMany(
                    $quote->extras->map(fn ($x) => ['label' => $x->label, 'amount' => $x->amount])->all()
                );
            }

            return $sale;
        });
    }

    /**
     * Articles de cette proforma, quantité > 0, jamais plus que le reste à
     * facturer ni que le stock disponible. Toutes les ruptures sont
     * signalées ensemble, article par article.
     *
     * @param  list<array{quote_item_id: int, quantity: numeric}>  $lignes
     * @param  Collection<int, QuoteItem>  $items
     * @param  Collection<int, Product>  $produits
     * @return list<array{item: QuoteItem, quantite: float}>
     */
    private function verifierLignes(array $lignes, Collection $items, Collection $produits): array
    {
        $aFacturer = [];
        $ruptures = [];

        foreach ($lignes as $i => $ligne) {
            /** @var QuoteItem|null $item */
            $item = $items->get((int) $ligne['quote_item_id']);
            if (! $item) {
                throw ValidationException::withMessages(["lignes.{$i}.quote_item_id" => 'Cet article ne fait pas partie de la proforma.']);
            }

            $produit = $produits->get($item->product_id);
            $quantite = round((float) $ligne['quantity'], 4);
            $nom = $produit->name ?? 'cet article';

            if ($quantite > $item->quantite_restante) {
                throw ValidationException::withMessages([
                    "lignes.{$i}.quantity" => "« {$nom} » : il ne reste que ".$this->nombre($item->quantite_restante).' à facturer sur cette proforma.',
                ]);
            }

            $disponible = round((float) $produit->stock_quantity - (float) $produit->reserved_quantity, 4);
            if ($quantite > $disponible) {
                $ruptures[] = $disponible <= 0
                    ? "« {$nom} » : rupture de stock (demandé ".$this->nombre($quantite).', disponible 0).'
                    : "« {$nom} » : stock insuffisant (demandé ".$this->nombre($quantite).', disponible '.$this->nombre($disponible).').';

                continue;
            }

            $aFacturer[] = ['item' => $item, 'quantite' => $quantite];
        }

        if ($ruptures) {
            throw ValidationException::withMessages(['stock' => $ruptures]);
        }

        return $aFacturer;
    }

    /** Remise de la proforma puis ses taxes (taux figés) sur le HT net. */
    private function fixerTotaux(PosSale $sale, Quote $quote, float $subtotal): void
    {
        $netSubtotal = $subtotal - round($subtotal * (float) $quote->discount_rate / 100);

        $taxAmount = 0;
        $details = array_map(function (array $t) use ($netSubtotal, &$taxAmount) {
            $signed = $t['type'] === 'TPS' ? -(float) $t['rate'] : (float) $t['rate'];
            $t['amount'] = (int) round($netSubtotal * $signed / 100);
            $taxAmount += $t['amount'];

            return $t;
        }, is_array($quote->tax_details) ? $quote->tax_details : []);

        $sale->subtotal = $subtotal;
        $sale->tax_details = $details;
        $sale->tax_amount = $taxAmount;
        $sale->total = $netSubtotal + $taxAmount;
        $sale->save();
    }

    private function nombre(float $n): string
    {
        return rtrim(rtrim(number_format($n, 4, ',', ' '), '0'), ',');
    }
}
