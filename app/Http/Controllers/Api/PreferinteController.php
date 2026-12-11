<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Alegerile omului din interfata, tinute pe contul lui.
 *
 * Deocamdata bifele de imprimare din SPV Curier. Sunt personale: nu tin de
 * societatea selectata si nu le vede nimeni altcineva.
 *
 * Cat timp tabelul n-a ajuns pe server (codul vine inaintea migrarii), nu se
 * tine minte nimic si nu cade nimic: bifele pornesc ca pana acum.
 */
class PreferinteController extends Controller
{
    /** Doar ce e trecut aici se poate scrie; toate sunt bife, da sau nu. */
    public const CHEI = [
        'spv.imprima_declaratii_semnate',
        'spv.imprima_recipise',
        'spv.imprima_raspunsuri',
    ];

    protected const TABEL = 'preferinte_utilizatori';

    public function aleMele(Request $request)
    {
        $alese = [];

        if ($this->areTabel()) {
            $scrise = DB::table(self::TABEL)
                ->where('user_id', $request->user()->id)
                ->whereIn('cheie', self::CHEI)
                ->pluck('valoare', 'cheie');

            foreach ($scrise as $cheie => $valoare) {
                $alese[$cheie] = $valoare === '1';
            }
        }

        // Obiect si cand e gol, ca interfata sa nu primeasca o lista.
        return response()->json(['success' => true, 'data' => (object) $alese]);
    }

    public function tine(Request $request)
    {
        $date = $request->validate([
            'cheie' => 'required|string|in:' . implode(',', self::CHEI),
            'valoare' => 'required|boolean',
        ]);

        if ($this->areTabel()) {
            DB::table(self::TABEL)->updateOrInsert(
                ['user_id' => $request->user()->id, 'cheie' => $date['cheie']],
                [
                    'valoare' => $request->boolean('valoare') ? '1' : '0',
                    'updated_at' => now(),
                ]
            );
        }

        return response()->json(['success' => true, 'tinuta' => $this->areTabel()]);
    }

    protected function areTabel(): bool
    {
        try {
            return Schema::hasTable(self::TABEL);
        } catch (\Throwable $e) {
            return false;
        }
    }
}
