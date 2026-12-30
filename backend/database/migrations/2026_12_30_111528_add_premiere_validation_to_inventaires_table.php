<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Première validation d'un inventaire, gardée quand il est rouvert puis
     * revalidé (valide_le / valide_par = dernière validation, la mise à jour).
     * Les inventaires existants sont repris depuis le journal d'audit.
     */
    public function up(): void
    {
        Schema::table('inventaires', function (Blueprint $table) {
            $table->timestamp('premiere_validation_le')->nullable()->after('valide_le');
            $table->foreignId('premiere_validation_par')->nullable()->after('premiere_validation_le')->constrained('users')->nullOnDelete();
        });

        $inventaires = DB::table('inventaires')->whereNotNull('valide_le')->get(['id', 'valide_le', 'valide_par']);
        foreach ($inventaires as $inventaire) {
            $premiere = DB::table('audit_logs')
                ->where('subject_type', 'Inventaire')
                ->where('subject_id', $inventaire->id)
                ->where('action', 'MODIFIE')
                ->orderBy('id')
                ->get(['new_values'])
                ->map(fn (object $log) => json_decode((string) $log->new_values, true) ?: [])
                ->first(fn (array $valeurs) => ($valeurs['statut'] ?? null) === 'VALIDE' && ! empty($valeurs['valide_le']));

            DB::table('inventaires')->where('id', $inventaire->id)->update([
                'premiere_validation_le' => $premiere['valide_le'] ?? $inventaire->valide_le,
                'premiere_validation_par' => $premiere['valide_par'] ?? $inventaire->valide_par,
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('inventaires', function (Blueprint $table) {
            $table->dropConstrainedForeignId('premiere_validation_par');
            $table->dropColumn('premiere_validation_le');
        });
    }
};
