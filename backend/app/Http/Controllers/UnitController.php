<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\Unit;
use App\Models\User;
use App\Support\Doublon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class UnitController extends Controller
{
    private const MANAGE_ROLES = ['LG_ADMIN', 'DG_ADMIN', 'SUPERADMIN', 'CDG_ADMIN'];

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

        if (! $request->hasAny(['search', 'with_trashed', 'sort', 'dir', 'per_page'])) {
            return Cache::remember('units.index', 300, fn () => $this->buildIndex($request));
        }

        return $this->buildIndex($request);
    }

    private function buildIndex(Request $request): JsonResponse
    {
        $query = Unit::query();

        if ($request->boolean('with_trashed')) {
            $query->withTrashed();
        }

        if ($search = $request->input('search')) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('symbol', 'like', "%{$search}%");
            });
        }

        if ($sort = $request->input('sort')) {
            $direction = $request->input('dir') === 'desc' ? 'desc' : 'asc';
            $query->orderBy($sort, $direction);
        } else {
            $query->orderBy('name')->orderBy('id');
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
            'name' => 'required|string|max:255',
            'symbol' => 'required|string|max:50|unique:units,symbol',
        ]);

        // Pas deux unités du même nom ni du même symbole.
        Doublon::refuser(Unit::class, 'name', $validated['name'], null, 'L\'unité');
        Doublon::refuser(Unit::class, 'symbol', $validated['symbol'], null, 'Le symbole');

        $unit = Unit::create($validated);

        Cache::forget('units.index');

        return response()->json(['data' => $unit], 201);
    }

    public function show(Request $request, Unit $unit): JsonResponse
    {
        $this->authorizeUser($request);

        return response()->json(['data' => $unit]);
    }

    public function update(Request $request, Unit $unit): JsonResponse
    {
        $this->authorizeUser($request);

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'symbol' => ['required', 'string', 'max:50', Rule::unique('units', 'symbol')->ignore($unit->id)],
        ]);

        Doublon::refuser(Unit::class, 'name', $validated['name'], $unit->id, 'L\'unité');
        Doublon::refuser(Unit::class, 'symbol', $validated['symbol'], $unit->id, 'Le symbole');

        $unit->update($validated);

        Cache::forget('units.index');

        return response()->json(['data' => $unit]);
    }

    /** Suppression : Super admin uniquement, et jamais une unité encore utilisée par un produit. */
    public function destroy(Request $request, Unit $unit): Response
    {
        abort_unless($request->user()->role === 'SUPERADMIN', 403, 'Suppression réservée au Super admin.');

        $nombre = Product::withTrashed()->where('unit_id', $unit->id)->count();
        if ($nombre > 0) {
            throw ValidationException::withMessages([
                'unit' => "Impossible de supprimer : l'unité « {$unit->name} » est liée à {$nombre} produit(s).",
            ]);
        }

        $unit->delete();

        Cache::forget('units.index');

        return response()->noContent();
    }
}
