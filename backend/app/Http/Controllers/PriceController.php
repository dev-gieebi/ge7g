<?php

namespace App\Http\Controllers;

use App\Models\Price;
use App\Models\Product;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

class PriceController extends Controller
{
    /** Prix / Barème : Direction et Super admin uniquement. */
    private const MANAGE_ROLES = DashboardController::FINANCE_ROLES;

    private function authorizeUser(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        if (! in_array($user->role, self::MANAGE_ROLES, true)) {
            abort(403, 'Accès réservé.');
        }

        return $user;
    }

    public function index(Request $request): JsonResponse
    {
        $this->authorizeUser($request);

        // Barèmes des produits archivés masqués.
        $query = Price::query()->with(['product', 'zone'])
            ->whereIn('product_id', Product::query()->select('id'));

        if ($request->boolean('with_trashed')) {
            $query->withTrashed();
        }

        if ($request->has('product_id') && $request->input('product_id') !== '') {
            $query->where('product_id', (int) $request->input('product_id'));
        }

        if ($request->has('zone_id') && $request->input('zone_id') !== '') {
            $query->where('zone_id', $request->input('zone_id') ? (int) $request->input('zone_id') : null);
        }

        if ($request->has('for_pos') && $request->input('for_pos') !== '') {
            $query->where('for_pos', $request->boolean('for_pos'));
        }

        if ($search = $request->input('search')) {
            $query->whereHas('product', function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('reference', 'like', "%{$search}%");
            });
        }

        if ($sort = $request->input('sort')) {
            $direction = $request->input('dir') === 'desc' ? 'desc' : 'asc';
            $query->orderBy($sort, $direction);
        } else {
            $query->orderBy(Product::select('name')->whereColumn('products.id', 'prices.product_id'))
                ->orderBy('zone_id')
                ->orderBy('id');
        }

        $perPage = (int) $request->input('per_page', 20);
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
        $this->authorizeUser($request);

        $validated = $request->validate([
            'product_id' => 'required|integer|exists:products,id,deleted_at,NULL',
            'zone_id' => 'nullable|integer|exists:zones,id',
            'competitor_price' => 'sometimes|nullable|numeric|min:0',
            'amount' => 'sometimes|numeric|min:0',
            'factory_price' => 'sometimes|nullable|numeric|min:0',
            'for_pos' => 'sometimes|boolean',
        ]);

        if ($message = $this->conflictingPriceExists((int) $validated['product_id'], $validated['zone_id'] ?? null)) {
            throw ValidationException::withMessages(['zone_id' => $message]);
        }

        $forPos = (bool) ($validated['for_pos'] ?? false);
        if ($forPos && $this->duplicateForPosExists((int) $validated['product_id'])) {
            throw ValidationException::withMessages(['for_pos' => 'Un barème caisse existe déjà pour ce produit. Modifiez-le au lieu d\'en créer un nouveau.']);
        }

        $price = Price::create([
            'product_id' => $validated['product_id'],
            'zone_id' => $validated['zone_id'] ?? null,
            'competitor_price' => (float) ($validated['competitor_price'] ?? 0),
            'amount' => (float) ($validated['amount'] ?? 0),
            'factory_price' => (float) ($validated['factory_price'] ?? 0),
            'for_pos' => (bool) ($validated['for_pos'] ?? false),
        ]);

        $price->load(['product', 'zone']);

        return response()->json(['data' => $price], 201);
    }

    public function show(Request $request, Price $price): JsonResponse
    {
        $this->authorizeUser($request);

        $price->load(['product', 'zone']);

        return response()->json(['data' => $price]);
    }

    public function update(Request $request, Price $price): JsonResponse
    {
        $this->authorizeUser($request);

        $validated = $request->validate([
            'product_id' => 'sometimes|integer|exists:products,id,deleted_at,NULL',
            'zone_id' => 'sometimes|integer|exists:zones,id|nullable',
            'competitor_price' => 'sometimes|nullable|numeric|min:0',
            'amount' => 'sometimes|numeric|min:0',
            'factory_price' => 'sometimes|nullable|numeric|min:0',
            'for_pos' => 'sometimes|boolean',
        ]);

        $newProductId = $validated['product_id'] ?? $price->product_id;
        $newZoneId = array_key_exists('zone_id', $validated) ? $validated['zone_id'] : $price->zone_id;
        $newForPos = array_key_exists('for_pos', $validated) ? (bool) $validated['for_pos'] : $price->for_pos;

        if ($newProductId != $price->product_id || $newZoneId !== $price->zone_id) {
            if ($message = $this->conflictingPriceExists((int) $newProductId, $newZoneId === null ? null : (int) $newZoneId, $price->id)) {
                throw ValidationException::withMessages(['zone_id' => $message]);
            }
        }

        if ($newForPos && ($newProductId != $price->product_id || ! $price->for_pos)) {
            if ($this->duplicateForPosExists((int) $newProductId, $price->id)) {
                throw ValidationException::withMessages(['for_pos' => 'Un barème caisse existe déjà pour ce produit. Modifiez-le au lieu d\'en créer un nouveau.']);
            }
        }

        $price->update([
            'product_id' => $validated['product_id'] ?? $price->product_id,
            'zone_id' => array_key_exists('zone_id', $validated) ? $validated['zone_id'] : $price->zone_id,
            'competitor_price' => (float) ($validated['competitor_price'] ?? $price->competitor_price),
            'amount' => (float) ($validated['amount'] ?? $price->amount),
            'factory_price' => (float) ($validated['factory_price'] ?? $price->factory_price),
            'for_pos' => array_key_exists('for_pos', $validated) ? (bool) $validated['for_pos'] : $price->for_pos,
        ]);

        $price->load(['product', 'zone']);

        return response()->json(['data' => $price]);
    }

    public function destroy(Request $request, Price $price): Response
    {
        $this->authorizeUser($request);
        abort_unless($request->user()->role === 'SUPERADMIN', 403, 'Suppression réservée au Super admin.');

        $price->delete();

        return response()->noContent();
    }

    /**
     * Un prix « Toutes les villes » (zone_id null) est exclusif : il fixe le
     * prix du produit partout et interdit les barèmes par ville, et inversement.
     */
    private function conflictingPriceExists(int $productId, ?int $zoneId, ?int $exclude = null): ?string
    {
        $query = Price::where('product_id', $productId);
        if ($exclude) {
            $query->where('id', '!=', $exclude);
        }

        if ($zoneId === null) {
            return $query->exists()
                ? 'Des prix par ville existent déjà pour ce produit. Supprimez-les pour définir un prix unique toutes villes.'
                : null;
        }

        if ((clone $query)->whereNull('zone_id')->exists()) {
            return 'Un prix « Toutes les villes » existe déjà pour ce produit. Modifiez-le pour définir des prix par ville.';
        }

        if ((clone $query)->where('zone_id', $zoneId)->exists()) {
            return 'Un barème existe déjà pour ce produit et cette ville. Modifiez-le au lieu d\'en créer un nouveau.';
        }

        return null;
    }

    private function duplicateForPosExists(int $productId, ?int $exclude = null): bool
    {
        $query = Price::where('product_id', $productId)->where('for_pos', true);

        if ($exclude) {
            $query->where('id', '!=', $exclude);
        }

        return $query->exists();
    }
}
