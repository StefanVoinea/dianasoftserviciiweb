<?php

namespace App\Services\Anaf\Spv;

use App\Models\AnafDeclaratie;
use App\Models\SpvMesaj;
use Carbon\Carbon;

/**
 * Invata depunerile din recipisele venite in SPV.
 *
 * O declaratie depusa prin DianaSoft isi are randul ei in Declaratii fiscale,
 * cu index de recipisa, iar situatia depunerilor din vectorul fiscal o numara
 * de acolo. Dar o declaratie depusa altundeva — de pe alt program, ori pentru
 * o firma la care contabilul nu e imputernicit in SPV — nu lasa un asemenea
 * rand: in SPV vine doar recipisa, fara ca aplicatia sa fi depus ceva.
 *
 * Recipisa aceea e insa dovada ca ANAF a primit depunerea. De aici se scrie,
 * daca inca nu exista, randul ei: tip, index, luna si anul, luate din chiar
 * textul recipisei. Randul e istoric incheiat — „finalizat", ca sa nu intre in
 * coada care mai cere recipise de la ANAF — si nu e al nimanui, deci se vede de
 * toti cei ce lucreaza firma. Un rand pe acelasi index, lucrat in aplicatie, nu
 * se atinge: recipisa se recunoaste dupa indexul de incarcare, acelasi pe care
 * ANAF l-a dat la depunere.
 */
class DepuneriDinRecipise
{
    /**
     * Scrie depunerile lipsa pentru CUI-urile date si intoarce cate s-au scris.
     *
     * @param  array<int, string|int>  $cifuri
     */
    public function pentruCuiuri(array $cifuri): int
    {
        $cifuri = array_values(array_unique(array_filter(
            array_map('strval', $cifuri),
            function ($cif) {
                return $cif !== '';
            }
        )));

        if ($cifuri === []) {
            return 0;
        }

        // Toate certificatele firmei: situatia depunerilor priveste firma
        // intreaga, nu doar recipisele aduse de un certificat sau altul.
        $recipise = SpvMesaj::query()->toateCertificatele()
            ->whereIn('cif', $cifuri)
            ->whereRaw('UPPER(tip) = ?', ['RECIPISA'])
            ->whereNotNull('detalii')
            ->get();

        $scrise = 0;

        foreach ($recipise as $mesaj) {
            if ($this->scrieDepunerea($mesaj)) {
                $scrise++;
            }
        }

        return $scrise;
    }

    /** Scrie randul unei recipise, daca textul se intelege si randul lipseste. */
    protected function scrieDepunerea(SpvMesaj $mesaj): bool
    {
        $date = $this->descifreaza((string) $mesaj->detalii);

        if ($date === null || !$mesaj->cif) {
            return false;
        }

        // Fara filtrarea pe utilizator: un rand depus in aplicatie de un coleg
        // tine acelasi index, iar noi n-am avea voie sa-l vedem — si am scrie un
        // dublet. Compania ramane filtrata de domeniul global.
        $declaratie = AnafDeclaratie::query()->totiUtilizatorii()->firstOrCreate(
            [
                'cui' => (string) $mesaj->cif,
                'tip' => $date['tip'],
                'index_recipisa' => $date['index'],
            ],
            [
                'luna' => $date['luna'],
                'anul' => $date['anul'],
                'rectificativa' => false,
                'nume_fisier' => '',
                // Istoric incheiat: recipisa e deja in SPV, nu mai e de cerut.
                'pas' => 'finalizat',
                'semnat' => true,
                'data_recipisa' => $mesaj->data_creare ? Carbon::parse($mesaj->data_creare) : null,
            ]
        );

        return $declaratie->wasRecentlyCreated;
    }

    /**
     * Scoate din textul recipisei tipul declaratiei, indexul de incarcare si
     * perioada raportata.
     *
     * Textul recipisei arata asa:
     *
     *   recipisa pentru CIF 33526142, tip D112,
     *   numar_inregistrare INTERNT-1328624496-2026/09-12-2026,
     *   perioada raportare 11.2026
     *
     * Indexul e numarul lung dinaintea anului din „numar_inregistrare";
     * declaratiile anuale isi scriu perioada doar cu anul, fara luna.
     *
     * @return array{tip: string, index: string, luna: ?int, anul: ?int}|null
     */
    protected function descifreaza(string $detalii): ?array
    {
        if (!preg_match('/\btip\s+([A-Z]\d{3,}[A-Z]?)\b/i', $detalii, $potTip)) {
            return null;
        }

        if (!preg_match('/-(\d{7,})-\d{4}\//', $detalii, $potIndex)) {
            return null;
        }

        $luna = null;
        $anul = null;

        if (preg_match('/perioada\s+raportare\s+(\d{1,2})\.(\d{4})/i', $detalii, $potPerioada)) {
            $luna = (int) $potPerioada[1];
            $anul = (int) $potPerioada[2];
        } elseif (preg_match('/perioada\s+raportare\s+(\d{4})\b/i', $detalii, $potAn)) {
            $anul = (int) $potAn[1];
        }

        return [
            'tip' => strtoupper($potTip[1]),
            'index' => $potIndex[1],
            'luna' => $luna,
            'anul' => $anul,
        ];
    }
}
