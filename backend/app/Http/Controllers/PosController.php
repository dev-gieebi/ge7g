<?php

namespace App\Http\Controllers;

use App\Models\PosSale;
use App\Models\PosSaleItem;
use App\Models\Price;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\Tax;
use App\Models\User;
use App\Services\NumerotationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PosController extends Controller
{
    /** Établissement des factures : caissier, agent logistique et direction. */
    private const SALE_ROLES = ['LG_ADMIN', 'DG_ADMIN', 'SUPERADMIN', 'CAISSIER'];

    /** Consultation : circuit commercial (CDG_ADMIN consulte les ventes). */
    private const VIEW_ROLES = ['LG_ADMIN', 'DG_ADMIN', 'SUPERADMIN', 'CAISSIER', 'CDG_ADMIN'];

    /** Catalogue + barème ville : caisse et création de proformas (CDG_ADMIN inclus). */
    private const PRODUCT_ROLES = ['LG_ADMIN', 'DG_ADMIN', 'SUPERADMIN', 'CAISSIER', 'CDG_ADMIN'];

    /** Saisie des livraisons : rôles opérationnels + CDG_ADMIN. */
    private const DELIVER_ROLES = ['LG_ADMIN', 'DG_ADMIN', 'SUPERADMIN', 'CDG_ADMIN'];

    /** Ajout de produits à une vente déjà enregistrée : agent logistique, Direction, Super admin. */
    private const ADD_ITEMS_ROLES = ['LG_ADMIN', 'DG_ADMIN', 'SUPERADMIN'];

    private function authorizeUser(Request $request, array $roles = self::SALE_ROLES): User
    {
        /** @var User $user */
        $user = $request->user();

        if (! in_array($user->role, $roles, true)) {
            abort(403, 'Accès réservé.');
        }

        return $user;
    }

    public function products(Request $request): JsonResponse
    {
        $this->authorizeUser($request, self::PRODUCT_ROLES);

        $zoneId = $request->filled('zone_id') ? (int) $request->input('zone_id') : null;

        if ($zoneId) {
            // Point de vente par ville : produits ayant un barème pour la zone
            // choisie, ou un prix « Toutes les villes » (zone_id null) en repli.
            $priceQuery = Price::query()
                ->select('product_id')
                ->selectRaw(
                    'COALESCE(MAX(CASE WHEN zone_id = ? THEN amount END), MAX(CASE WHEN zone_id IS NULL THEN amount END)) as pos_price',
                    [$zoneId]
                )
                ->where(fn ($q) => $q->where('zone_id', $zoneId)->orWhereNull('zone_id'))
                ->groupBy('product_id');

            $query = Product::query()
                ->with(['category', 'unit'])
                ->joinSub($priceQuery, 'pos_prices', 'pos_prices.product_id', '=', 'products.id')
                ->select('products.*')
                ->addSelect('pos_prices.pos_price');
        } else {
            $priceQuery = Price::query()
                ->select('product_id', DB::raw('MIN(amount) as pos_price'))
                ->where('for_pos', true)
                ->whereNull('deleted_at')
                ->groupBy('product_id');

            $query = Product::query()
                ->with(['category', 'unit'])
                ->leftJoinSub($priceQuery, 'pos_prices', 'pos_prices.product_id', '=', 'products.id')
                ->select('products.*')
                ->addSelect(DB::raw('pos_prices.pos_price'));
        }

        if ($request->has('category_id') && $request->input('category_id') !== '') {
            $query->where('products.category_id', (int) $request->input('category_id'));
        }

        if ($search = $request->input('search')) {
            $query->where(function ($q) use ($search) {
                $q->where('products.name', 'like', "%{$search}%")
                    ->orWhere('products.reference', 'like', "%{$search}%");
            });
        }

        $query->orderBy('products.name')->orderBy('products.id');

        $perPage = (int) $request->input('per_page', 200);
        $paginator = $query->paginate($perPage);

        $items = $paginator->items();

        foreach ($items as $item) {
            if ($item->pos_price !== null) {
                $item->sale_price = (float) $item->pos_price;
            }
        }

        return response()->json([
            'data' => $items,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'from' => $paginator->firstItem(),
                'to' => $paginator->lastItem(),
            ],
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        $this->authorizeUser($request, self::VIEW_ROLES);

        $query = PosSale::query()->with(['cashier', 'zone', 'items.product.unit']);

        if ($request->filled('zone_id')) {
            $query->where('zone_id', (int) $request->input('zone_id'));
        }

        // Source : ventes de caisse ou commandes de la boutique en ligne.
        if ($request->filled('source')) {
            $query->where('source', $request->input('source'));
        }

        if ($request->has('payment_method') && $request->input('payment_method') !== '') {
            $query->where('payment_method', $request->input('payment_method'));
        }

        if ($from = $request->input('from')) {
            $query->whereDate('created_at', '>=', $from);
        }

        if ($to = $request->input('to')) {
            $query->whereDate('created_at', '<=', $to);
        }

        if ($search = $request->input('search')) {
            $query->where(function ($q) use ($search) {
                $q->where('number', 'like', "%{$search}%")
                    ->orWhere('customer_name', 'like', "%{$search}%");
            });
        }

        if ($sort = $request->input('sort')) {
            $direction = $request->input('dir') === 'desc' ? 'desc' : 'asc';
            $query->orderBy($sort, $direction);
        } else {
            $query->orderByDesc('id');
        }

        $perPage = (int) $request->input('per_page', 25);
        $paginator = $query->paginate($perPage);

        return response()->json([
            'data' => $paginator->items(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'from' => $paginator->firstItem(),
                'to' => $paginator->lastItem(),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $user = $this->authorizeUser($request);

        $validated = $request->validate([
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required|integer|exists:products,id,deleted_at,NULL',
            'items.*.quantity' => 'required|numeric|min:0.01',
            'items.*.delivered_quantity' => 'nullable|numeric|min:0',
            'items.*.unit_price' => 'nullable|numeric|min:0',
            'zone_id' => 'required|integer|exists:zones,id',
            'tax_ids' => 'nullable|array',
            'tax_ids.*' => 'integer|exists:taxes,id',
            'payment_method' => 'required|in:ESPECES,CARTE,CHEQUE,VIREMENT,MOBILE_MONEY,AUTRE',
            // Le caissier vend au comptoir sans fiche client ; les autres rôles doivent renseigner le client.
            'customer_name' => $user->role === 'CAISSIER' ? 'nullable|string|max:120' : 'required|string|max:120',
            'customer_phone' => $user->role === 'CAISSIER' ? 'nullable|string|max:40' : 'required|string|max:40',
            'customer_address' => $user->role === 'CAISSIER' ? 'nullable|string|max:255' : 'required|string|max:255',
            'discount_rate' => 'nullable|numeric|min:0|max:100',
            'amount_received' => 'nullable|numeric|min:0',
        ]);

        $taxIds = ! empty($validated['tax_ids']) ? $validated['tax_ids'] : [];
        $taxes = $taxIds ? Tax::whereIn('id', $taxIds)->get() : Tax::where('is_default', true)->get();
        if ($taxes->isEmpty()) {
            $taxes = collect([new Tax(['type' => 'AUCUNE', 'rate' => 0])]);
        }

        $taxRate = (float) $taxes->sum(fn ($t) => $t->type === 'TPS' ? -$t->rate : $t->rate);
        $taxType = $taxes->pluck('type')->implode(' + ');

        $productIds = array_column($validated['items'], 'product_id');
        $zoneId = isset($validated['zone_id']) ? (int) $validated['zone_id'] : null;
        $prices = $this->g7gPrices($productIds, $zoneId);

        $sale = DB::transaction(function () use ($validated, $user, $taxRate, $taxType, $taxes, $prices, $zoneId) {
            $sale = PosSale::create([
                // N° annuel : la première vente de chaque année repart à 00001.
                'number' => app(NumerotationService::class)->nextAnneeDabord('VNT'),
                'user_id' => $user->id,
                'zone_id' => $zoneId,
                'customer_name' => $validated['customer_name'] ?? null,
                'customer_phone' => $validated['customer_phone'] ?? null,
                'customer_address' => $validated['customer_address'] ?? null,
                'discount_rate' => (float) ($validated['discount_rate'] ?? 0),
                'subtotal' => 0,
                'tax_type' => $taxType,
                'tax_rate' => $taxRate / 100,
                'tax_amount' => 0,
                'total' => 0,
                'payment_method' => $validated['payment_method'],
                'amount_received' => $validated['amount_received'] ?? null,
                'status' => 'PAYEE',
            ]);

            $subtotal = 0.0;

            foreach ($validated['items'] as $input) {
                $product = Product::withTrashed()->lockForUpdate()->findOrFail($input['product_id']);
                $qty = (float) $input['quantity'];
                // Quantité livrée immédiatement : bornée entre 0 et la quantité commandée.
                $delivered = isset($input['delivered_quantity'])
                    ? min(max((float) $input['delivered_quantity'], 0.0), $qty)
                    : $qty;
                $available = (float) $product->stock_quantity - (float) $product->reserved_quantity;

                if ($delivered > $available) {
                    throw new \InvalidArgumentException('Stock insuffisant pour '.$product->name.'.');
                }

                $g7gPrice = $prices->get($product->id);
                // Prix plancher : barème de la ville (ou prix produit en repli). Le prix
                // peut être majoré mais jamais inférieur au seuil de la ville.
                $floor = $g7gPrice && (float) $g7gPrice->amount > 0 ? (float) $g7gPrice->amount : (float) $product->sale_price;
                $unitPrice = isset($input['unit_price']) ? (float) $input['unit_price'] : $floor;

                if ($unitPrice < $floor - 0.0001) {
                    throw ValidationException::withMessages([
                        'items' => 'Le prix de « '.$product->name.' » ne peut pas être inférieur au barème de la ville ('.number_format($floor, 0, ',', ' ').' FCFA).',
                    ]);
                }

                $lineTotal = round($qty * $unitPrice, 4);

                PosSaleItem::create([
                    'pos_sale_id' => $sale->id,
                    'product_id' => $product->id,
                    'quantity' => $qty,
                    'delivered_quantity' => $delivered,
                    'unit_price' => $unitPrice,
                    'total' => $lineTotal,
                ]);

                if ($delivered > 0) {
                    $newStock = (float) $product->stock_quantity - $delivered;
                    $product->stock_quantity = $newStock;
                    $product->save();

                    StockMovement::create([
                        'product_id' => $product->id,
                        'type' => 'VENTE',
                        'quantity' => -$delivered,
                        'balance_after' => $newStock,
                        'reference_type' => 'PosSale',
                        'reference_id' => $sale->id,
                        'reference_number' => $sale->number,
                        'note' => $delivered < $qty ? 'Vente point de vente (livraison partielle)' : 'Vente point de vente',
                        'user_id' => $user->id,
                    ]);
                }

                $subtotal += $lineTotal;
            }

            // Remise éventuelle : les taxes s'appliquent sur le HT net (après remise).
            $discountAmount = round($subtotal * (float) $sale->discount_rate / 100);
            $netSubtotal = $subtotal - $discountAmount;

            $taxDetails = [];
            $taxAmount = 0;
            foreach ($taxes as $tax) {
                $signedRate = $tax->type === 'TPS' ? -(float) $tax->rate : (float) $tax->rate;
                $amount = (int) round($netSubtotal * $signedRate / 100);
                $taxAmount += $amount;
                $taxDetails[] = ['type' => $tax->type, 'name' => $tax->name, 'rate' => (float) $tax->rate, 'amount' => $amount];
            }

            $sale->subtotal = $subtotal;
            $sale->tax_amount = $taxAmount;
            $sale->tax_details = $taxDetails;
            $sale->total = $netSubtotal + $taxAmount;
            $sale->save();

            return $sale;
        });

        $sale->load(['cashier', 'zone', 'items.product.unit']);

        return response()->json(['data' => $sale], 201);
    }

    /**
     * Produits ajoutés à une vente de caisse déjà enregistrée, livrés tout de
     * suite (sortie de stock). Impossible d'ajouter plus que le stock
     * disponible ni un produit en rupture. Un produit déjà présent voit sa
     * quantité augmenter au prix de sa ligne ; les totaux sont recalculés.
     */
    public function addItems(Request $request, PosSale $sale): JsonResponse
    {
        $user = $this->authorizeUser($request, self::ADD_ITEMS_ROLES);

        if ($sale->annulee) {
            abort(422, 'Une vente annulée ne peut plus être modifiée.');
        }
        if ($sale->source === 'boutique_en_ligne') {
            abort(422, 'Une vente de la boutique en ligne se modifie depuis sa commande.');
        }
        if ($sale->soldee_le) {
            abort(422, 'Une facture soldée ne peut plus recevoir de produits.');
        }

        $validated = $request->validate([
            'items' => 'required|array|min:1|max:50',
            'items.*.product_id' => 'required|integer|exists:products,id,deleted_at,NULL',
            'items.*.quantity' => 'required|numeric|min:0.01',
            'items.*.unit_price' => 'nullable|numeric|min:0',
        ]);

        $prices = $this->g7gPrices(array_column($validated['items'], 'product_id'), $sale->zone_id);

        DB::transaction(function () use ($sale, $validated, $prices, $user) {
            foreach ($validated['items'] as $input) {
                $product = Product::withTrashed()->lockForUpdate()->findOrFail($input['product_id']);
                $qty = (float) $input['quantity'];
                $available = max(0.0, (float) $product->stock_quantity - (float) $product->reserved_quantity);

                // On n'ajoute jamais plus que le stock disponible.
                if ($qty > $available) {
                    throw ValidationException::withMessages([
                        'items' => $available > 0
                            ? 'Stock insuffisant pour « '.$product->name.' » : il ne reste que '.rtrim(rtrim(number_format($available, 2, ',', ' '), '0'), ',').', impossible d\'en ajouter '.rtrim(rtrim(number_format($qty, 2, ',', ' '), '0'), ',').'.'
                            : '« '.$product->name.' » est en rupture de stock : il ne peut pas être ajouté.',
                    ]);
                }
                $delivered = $qty;

                $item = $sale->items()->where('product_id', $product->id)->first();
                if ($item) {
                    $item->quantity = (float) $item->quantity + $qty;
                    $item->delivered_quantity = (float) $item->delivered_quantity + $delivered;
                    $item->total = round((float) $item->quantity * (float) $item->unit_price, 4);
                    $item->save();
                } else {
                    $g7gPrice = $prices->get($product->id);
                    $floor = $g7gPrice && (float) $g7gPrice->amount > 0 ? (float) $g7gPrice->amount : (float) $product->sale_price;
                    $unitPrice = isset($input['unit_price']) ? (float) $input['unit_price'] : $floor;

                    if ($unitPrice < $floor - 0.0001) {
                        throw ValidationException::withMessages([
                            'items' => 'Le prix de « '.$product->name.' » ne peut pas être inférieur au barème de la ville ('.number_format($floor, 0, ',', ' ').' FCFA).',
                        ]);
                    }

                    PosSaleItem::create([
                        'pos_sale_id' => $sale->id,
                        'product_id' => $product->id,
                        'quantity' => $qty,
                        'delivered_quantity' => $delivered,
                        'unit_price' => $unitPrice,
                        'total' => round($qty * $unitPrice, 4),
                    ]);
                }

                if ($delivered > 0) {
                    $newStock = (float) $product->stock_quantity - $delivered;
                    $product->stock_quantity = $newStock;
                    $product->save();

                    StockMovement::create([
                        'product_id' => $product->id,
                        'type' => 'VENTE',
                        'quantity' => -$delivered,
                        'balance_after' => $newStock,
                        'reference_type' => 'PosSale',
                        'reference_id' => $sale->id,
                        'reference_number' => $sale->number,
                        'note' => 'Ajout à la vente',
                        'user_id' => $user->id,
                    ]);
                }
            }

            $this->recalculerTotaux($sale);
        });

        $sale->load(['cashier', 'zone', 'items.product.unit', 'extras']);

        return response()->json(['data' => $sale]);
    }

    /**
     * Produit retiré d'une vente déjà enregistrée (vendu par erreur) : la
     * quantité déjà livrée revient en stock (mouvement RETOUR_ANNULATION)
     * et les totaux de la facture sont recalculés. Mêmes conditions que
     * l'ajout de produits ; la dernière ligne ne peut pas être retirée.
     */
    public function removeItem(Request $request, PosSale $sale, PosSaleItem $item): JsonResponse
    {
        $user = $this->authorizeUser($request, self::ADD_ITEMS_ROLES);

        abort_unless((int) $item->pos_sale_id === (int) $sale->id, 404);

        if ($sale->annulee) {
            abort(422, 'Une vente annulée ne peut plus être modifiée.');
        }
        if ($sale->source === 'boutique_en_ligne') {
            abort(422, 'Une vente de la boutique en ligne se modifie depuis sa commande.');
        }
        if ($sale->soldee_le) {
            abort(422, 'Une facture soldée ne peut plus être modifiée.');
        }
        if ($sale->items()->count() <= 1) {
            throw ValidationException::withMessages([
                'item' => 'Impossible de retirer le dernier produit de la facture.',
            ]);
        }

        DB::transaction(function () use ($sale, $item, $user) {
            $livre = (float) $item->delivered_quantity;

            if ($livre > 0) {
                $product = Product::withTrashed()->lockForUpdate()->findOrFail($item->product_id);
                $newStock = (float) $product->stock_quantity + $livre;
                $product->stock_quantity = $newStock;
                $product->save();

                StockMovement::create([
                    'product_id' => $product->id,
                    'type' => 'RETOUR_ANNULATION',
                    'quantity' => $livre,
                    'balance_after' => $newStock,
                    'reference_type' => 'PosSale',
                    'reference_id' => $sale->id,
                    'reference_number' => $sale->number,
                    'note' => 'Produit retiré de la vente '.$sale->number,
                    'user_id' => $user->id,
                ]);
            }

            $item->delete();
            $this->recalculerTotaux($sale);
        });

        $sale->load(['cashier', 'zone', 'items.product.unit', 'extras']);

        return response()->json(['data' => $sale]);
    }

    /**
     * Vente soldée : enregistrée, elle passe en « Payée » et le tampon
     * « Soldé » reste sur la facture. Elle ne se retire que sur demande
     * explicite (`soldee` = false).
     */
    public function solder(Request $request, PosSale $sale): JsonResponse
    {
        $this->authorizeUser($request, self::DELIVER_ROLES);

        $validated = $request->validate(['soldee' => 'required|boolean']);

        if ($sale->annulee) {
            abort(422, 'Une vente annulée ne peut pas être soldée.');
        }

        if ($validated['soldee']) {
            $sale->soldee_le ??= now();
            $sale->status = 'PAYEE';
        } else {
            $sale->soldee_le = null;
        }
        $sale->save();

        $sale->load(['cashier', 'zone', 'items.product.unit', 'extras']);

        return response()->json(['data' => $sale]);
    }

    /** Totaux depuis les lignes, avec la remise et les taux de taxe figés de la vente. */
    private function recalculerTotaux(PosSale $sale): void
    {
        $subtotal = (float) $sale->items()->sum('total');
        $netSubtotal = $subtotal - round($subtotal * (float) $sale->discount_rate / 100);

        if (is_array($sale->tax_details) && count($sale->tax_details) > 0) {
            $taxAmount = 0;
            $sale->tax_details = array_map(function (array $t) use ($netSubtotal, &$taxAmount) {
                $signed = $t['type'] === 'TPS' ? -(float) $t['rate'] : (float) $t['rate'];
                $t['amount'] = (int) round($netSubtotal * $signed / 100);
                $taxAmount += $t['amount'];

                return $t;
            }, $sale->tax_details);
        } else {
            $taxAmount = (int) round($netSubtotal * (float) $sale->tax_rate);
        }

        $sale->subtotal = $subtotal;
        $sale->tax_amount = $taxAmount;
        $sale->total = $netSubtotal + $taxAmount;
        $sale->save();
    }

    public function applyDiscount(Request $request, PosSale $sale): JsonResponse
    {
        $this->authorizeUser($request);

        $validated = $request->validate([
            'discount_rate' => 'required|numeric|min:0|max:100',
        ]);

        // Facture soldée (ou vente annulée) : la remise est figée.
        if ($sale->soldee_le) {
            abort(422, 'Une facture soldée ne peut plus recevoir de remise.');
        }
        if ($sale->annulee) {
            abort(422, 'Une vente annulée ne peut plus être modifiée.');
        }

        $subtotal = (float) $sale->subtotal;
        $discountAmount = round($subtotal * (float) $validated['discount_rate'] / 100);
        $netSubtotal = $subtotal - $discountAmount;

        // Recalcule chaque taxe sur le HT net à partir des taux figés dans tax_details.
        if (is_array($sale->tax_details) && count($sale->tax_details) > 0) {
            $taxAmount = 0;
            $sale->tax_details = array_map(function (array $t) use ($netSubtotal, &$taxAmount) {
                $signed = $t['type'] === 'TPS' ? -(float) $t['rate'] : (float) $t['rate'];
                $t['amount'] = (int) round($netSubtotal * $signed / 100);
                $taxAmount += $t['amount'];

                return $t;
            }, $sale->tax_details);
        } else {
            // Ventes antérieures sans détail : on applique le taux global historique.
            $taxAmount = (int) round($netSubtotal * (float) $sale->tax_rate);
        }

        $sale->discount_rate = (float) $validated['discount_rate'];
        $sale->tax_amount = $taxAmount;
        $sale->total = $netSubtotal + $taxAmount;
        $sale->save();

        $sale->load(['cashier', 'zone', 'items.product.unit']);

        return response()->json(['data' => $sale]);
    }

    /**
     * Frais annexes (manutention, livraison…) : libellé + montant, ajoutés
     * au TOTAL TTC du document imprimé sans toucher le total comptable.
     */
    public function saveExtras(Request $request, PosSale $sale): JsonResponse
    {
        $this->authorizeUser($request, self::DELIVER_ROLES);

        $validated = $request->validate([
            'extras' => 'present|array|max:20',
            'extras.*.label' => 'required|string|max:80',
            'extras.*.amount' => 'required|numeric|min:0|max:999999999',
        ]);

        $rows = collect($validated['extras'])
            ->map(fn (array $x) => ['label' => trim($x['label']), 'amount' => (float) $x['amount']])
            ->filter(fn (array $x) => $x['label'] !== '' && $x['amount'] > 0)
            ->values()
            ->all();

        $sale->extras()->delete();
        $sale->extras()->createMany($rows);

        $sale->load(['cashier', 'zone', 'items.product.unit', 'extras']);

        return response()->json(['data' => $sale]);
    }

    /**
     * Avance reçue sur la facture : imprimée sous le TOTAL TTC avec le reste
     * à payer. Jamais plus que le TOTAL TTC (frais annexes compris) ; 0 l'efface.
     */
    public function saveAvance(Request $request, PosSale $sale): JsonResponse
    {
        $this->authorizeUser($request, self::DELIVER_ROLES);

        $validated = $request->validate([
            'avance' => 'required|numeric|min:0',
        ]);

        if ($sale->annulee) {
            abort(422, 'Une vente annulée ne peut plus être modifiée.');
        }
        if ($sale->soldee_le) {
            abort(422, 'Une facture soldée est entièrement payée : pas d\'avance à saisir.');
        }

        $totalTtc = round((float) $sale->total + (float) $sale->extras()->sum('amount'), 2);
        $avance = round((float) $validated['avance'], 2);
        if ($avance > $totalTtc) {
            throw ValidationException::withMessages([
                'avance' => 'L\'avance ne peut pas dépasser le TOTAL TTC ('.number_format($totalTtc, 0, ',', ' ').' FCFA).',
            ]);
        }

        $sale->avance = $avance > 0 ? $avance : null;
        $sale->save();

        $sale->load(['cashier', 'zone', 'items.product.unit', 'extras', 'envois.lignes']);

        return response()->json(['data' => $sale]);
    }

    public function show(Request $request, PosSale $sale): JsonResponse
    {
        $this->authorizeUser($request, self::VIEW_ROLES);

        $sale->load(['cashier', 'zone', 'items.product.unit', 'extras', 'envois.lignes']);

        return response()->json(['data' => $sale]);
    }

    /**
     * Livre tout ou partie du reste d'une vente : déduit le stock au fur
     * et à mesure et met à jour delivered_quantity sur chaque ligne.
     */
    public function deliver(Request $request, PosSale $sale): JsonResponse
    {
        $user = $this->authorizeUser($request, self::DELIVER_ROLES);

        $validated = $request->validate([
            'items' => 'required|array|min:1',
            'items.*.id' => 'required|integer',
            'items.*.quantity' => 'required|numeric|min:0.01',
        ]);

        $sale->load('items');

        DB::transaction(function () use ($validated, $sale, $user) {
            foreach ($validated['items'] as $input) {
                $item = $sale->items->firstWhere('id', (int) $input['id']);

                if (! $item) {
                    throw new \InvalidArgumentException('Ligne de vente inconnue.');
                }

                $qty = (float) $input['quantity'];
                $remaining = (float) $item->quantity - (float) $item->delivered_quantity;

                if ($qty > $remaining) {
                    throw new \InvalidArgumentException('Quantité à livrer supérieure au reste pour '.($item->product->name ?? 'le produit').'.');
                }

                $product = Product::withTrashed()->lockForUpdate()->findOrFail($item->product_id);
                $available = (float) $product->stock_quantity - (float) $product->reserved_quantity;

                if ($qty > $available) {
                    throw new \InvalidArgumentException('Stock insuffisant pour '.$product->name.'.');
                }

                $newStock = (float) $product->stock_quantity - $qty;
                $product->stock_quantity = $newStock;
                $product->save();

                $item->delivered_quantity = (float) $item->delivered_quantity + $qty;
                $item->save();

                StockMovement::create([
                    'product_id' => $product->id,
                    'type' => 'VENTE',
                    'quantity' => -$qty,
                    'balance_after' => $newStock,
                    'reference_type' => 'PosSale',
                    'reference_id' => $sale->id,
                    'reference_number' => $sale->number,
                    'note' => 'Livraison reliquat vente '.$sale->number,
                    'user_id' => $user->id,
                ]);
            }
        });

        $sale->load(['cashier', 'zone', 'items.product.unit']);

        return response()->json(['data' => $sale]);
    }

    private function g7gPrices(array|Collection $productIds, ?int $zoneId = null): Collection
    {
        if ($zoneId) {
            // Prix de la ville en priorité, sinon prix « Toutes les villes ».
            return Price::whereIn('product_id', $productIds)
                ->where(fn ($q) => $q->where('zone_id', $zoneId)->orWhereNull('zone_id'))
                ->get()
                ->sortByDesc(fn ($p) => (int) $p->zone_id === $zoneId ? 1 : 0)
                ->unique('product_id')
                ->keyBy('product_id');
        }

        return Price::whereIn('product_id', $productIds)
            ->where(fn ($q) => $q->where('for_pos', true)->orWhereNull('zone_id'))
            ->get()
            ->sortByDesc(fn ($p) => (int) $p->for_pos)
            ->unique('product_id')
            ->keyBy('product_id');
    }
}
