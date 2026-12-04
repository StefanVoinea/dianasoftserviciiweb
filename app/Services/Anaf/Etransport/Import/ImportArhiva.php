<?php

namespace App\Services\Anaf\Etransport\Import;

use App\Models\EtransportDeclaratie;
use App\Models\EtransportGestiune;
use App\Services\Anaf\Etransport\EtransportException;

/**
 * Arhiva zilnică a furnizorului: câte o ciornă de declarație pe fiecare factură.
 *
 * Emporio primește de la Teddy câte un ZIP pe zi de livrare, cu câte trei
 * fișiere pe factură: T02_* — recapitulația pe coduri vamale (liniile
 * declarației), D01_* — distinta cu destinația finală (magazinul, codul lui și
 * adresa), FT1_* — detaliul de articole, care nu ne trebuie.
 *
 * La retururi (nota de credit, arhiva „RESO") recapitulația lipsește; în locul
 * ei vine T01_* — lista pe articole, din care liniile ies grupate pe cod vamal.
 * Numele fișierelor nu poartă atunci numărul documentului; el se ia dinăuntru.
 * Returul se declară ca livrare intracomunitară: traseul e întors, de la
 * magazin (codul lui e pe rândul „From" al distinctei) la punctul de frontieră.
 * Adresa magazinului se ia din ultima declarație a aceluiași magazin.
 *
 * Dintr-o arhivă ies gata completate: partenerul, liniile cu denumirile din
 * nomenclator, valoarea în lei la cursul zilei facturii, factura la documente
 * și locul de descărcare — cu județul dedus din oraș. Rămân de completat doar
 * vehiculul, transportatorul și data transportului, apoi se depun pe rând.
 */
class ImportArhiva
{
    /** PTF-ul obișnuit al camioanelor Teddy: Borș 2 - A3. Rămâne editabil. */
    protected const PTF_IMPLICIT = 38;

    /**
     * Fișierele care ne interesează și bucata de nume care le leagă.
     *
     * Ale aceleiași facturi au același nume după prefix:
     * T02_2_TEDDY_..._10053419.TXT și D01_2_TEDDY_..._10053419.TXT.
     */
    protected const TIPAR_FISIER = '/^(T01|T02|D01|T05|D04)_(.+)\.(?:txt|text|prn)$/i';

    /**
     * [2026-12-04] Transferul de marfă între două magazine ale clientului.
     *
     * Vine cu alte două fișiere: T05_* — recapitulația pe coduri vamale, ca
     * T02, dar fără țara de origine — și D04_* — detaliul documentului „TDN SH
     * TRANSFER FROM SHOP", cu magazinul care trimite („Supplier") și cel care
     * primește („Consignee"). Arhiva nu avea niciun fișier cunoscut, iar
     * importul se oprea cu „Nu s-a găsit nimic de citit".
     */
    protected const SEMN_TRANSFER = '/TRANSFER\s+FROM\s+SHOP/i';

    /** Scopul liniilor la transfer: „Transfer între gestiuni". */
    protected const SCOP_TRANSFER = 704;

    /** Orașele reședință de județ, pentru județul locului de descărcare. */
    protected const ORASE = [
        'BUCURESTI' => 40, 'BUCUREŞTI' => 40, 'BUCHARESTI' => 40, 'BUCHAREST' => 40,
        'ALBA IULIA' => 1, 'ARAD' => 2, 'PITESTI' => 3,
        'BACAU' => 4, 'ORADEA' => 5, 'BISTRITA' => 6, 'BOTOSANI' => 7, 'BRASOV' => 8,
        'BRAILA' => 9, 'BUZAU' => 10, 'RESITA' => 11, 'CLUJ-NAPOCA' => 12, 'CLUJ NAPOCA' => 12,
        'CONSTANTA' => 13, 'SFANTU GHEORGHE' => 14, 'TARGOVISTE' => 15, 'CRAIOVA' => 16,
        'GALATI' => 17, 'TARGU JIU' => 18, 'MIERCUREA CIUC' => 19, 'DEVA' => 20,
        'SLOBOZIA' => 21, 'IASI' => 22, 'VOLUNTARI' => 23, 'BAIA MARE' => 24,
        'DROBETA-TURNU SEVERIN' => 25, 'TARGU MURES' => 26, 'PIATRA NEAMT' => 27,
        'SLATINA' => 28, 'PLOIESTI' => 29, 'SATU MARE' => 30, 'ZALAU' => 31, 'SIBIU' => 32,
        'SUCEAVA' => 33, 'ALEXANDRIA' => 34, 'TIMISOARA' => 35, 'TULCEA' => 36,
        'VASLUI' => 37, 'RAMNICU VALCEA' => 38, 'FOCSANI' => 39, 'CALARASI' => 51,
        'GIURGIU' => 52,
    ];

    protected $fisiere;

    public function __construct(?ImportFisiere $fisiere = null)
    {
        $this->fisiere = $fisiere ?: new ImportFisiere();
    }

    /** Gestiunile companiei, pe codul furnizorului; se încarcă la primul import. */
    protected $gestiuni;

    /** Ce e de spus despre ciorna în lucru (adresă lipsă etc.); iese ca avertisment. */
    protected $note = [];

    /**
     * [2026-09-16] Marfa de retur se declară în două etape, deci în două
     * declarații pe fiecare factură.
     *
     * Marfa se strânge din magazine la depozitul transportatorului — transport
     * pe teritoriul național, TTN —, iar de acolo pleacă din țară — livrare
     * intracomunitară, LIC. Sunt două transporturi deosebite, fiecare cu UIT-ul
     * lui, chiar dacă marfa și factura sunt aceleași.
     */
    protected $marfaRetur = false;

    /**
     * [2026-10-09] Documentele de transport ale mărfii gratuite (DT1_*), găsite
     * printre fișiere. Se așază la urmă, în ciorna facturii aceluiași magazin.
     *
     * @var array<int, array{nume: string, continut: string}>
     */
    protected $gratuite = [];

    /**
     * Citește arhiva și face câte o ciornă pe fiecare factură din ea.
     *
     * @return array{ciorne: array<int, array{id: int, factura: string, magazin: ?string}>, avertismente: array<int, string>, gestiuni_noi: array<int, array{cod_furnizor: string, denumire_furnizor: ?string}>}
     */
    public function importa(
        string $caleArhiva,
        ?string $cifDeclarant,
        ?int $userId = null,
        bool $marfaRetur = false,
        ?string $nume = null
    ): array {
        return $this->importaFisiere(
            [['nume' => $nume ?: basename($caleArhiva), 'cale' => $caleArhiva]],
            $cifDeclarant,
            $userId,
            $marfaRetur
        );
    }

    /**
     * [2026-09-16] Același import, dar pe un teanc de fișiere: tot ce s-a găsit
     * într-un dosar.
     *
     * Furnizorul nu trimite totul la fel. Unele zile vin ca arhivă, altele ca
     * fișiere răzlețe puse în dosar, iar de la alți furnizori vine un Excel cu
     * detaliile facturii. Aici se iau toate deodată: arhivele se desfac,
     * fișierele text se adună pe facturi ca și cum ar fi venit dintr-o arhivă,
     * iar fiecare Excel își face ciorna lui.
     *
     * @param array<int, array{nume: string, cale: string}> $fisiere
     * @return array{ciorne: array, avertismente: array<int, string>, gestiuni_noi: array}
     */
    public function importaFisiere(array $fisiere, ?string $cifDeclarant, ?int $userId = null, bool $marfaRetur = false): array
    {
        $this->marfaRetur = $marfaRetur;
        $this->gratuite = [];

        $rezultat = ['ciorne' => [], 'avertismente' => [], 'gestiuni_noi' => []];
        $grupuri = [];
        $excele = [];
        $pdfuri = [];

        foreach ($fisiere as $fisier) {
            $nume = basename($fisier['nume']);
            $extensie = strtolower(pathinfo($nume, PATHINFO_EXTENSION));

            if ($extensie === 'zip' || $this->esteArhiva($fisier['cale'])) {
                $this->desfaArhiva($fisier, $grupuri, $rezultat);
            } elseif (in_array($extensie, ['txt', 'text', 'prn', 'dat'], true)) {
                $this->aseazaRaportul($fisier, $grupuri, $rezultat);
            } elseif (in_array($extensie, ['xls', 'xlsx', 'ods'], true)) {
                $excele[] = $fisier;
            } elseif ($extensie === 'pdf') {
                // [2026-10-14] Factura venita prin curier, fara rapoartele text.
                $pdfuri[] = $fisier;
            } else {
                $rezultat['avertismente'][] = '„' . $nume . '": fel de fișier necunoscut; sărit.';
            }
        }

        if ($grupuri === [] && $excele === [] && $pdfuri === [] && $this->gratuite === []) {
            throw new EtransportException(
                'Nu s-a găsit nimic de citit: se așteaptă arhive ZIP, fișiere T02_*, T01_* și D01_*, ori Excel'
                . ' cu detaliile facturii.'
            );
        }

        $facturi = [];

        foreach ($grupuri as $stem => $bucati) {
            $facturi[$this->numarulFacturii($stem, $bucati)] = $bucati;
        }

        ksort($facturi);

        foreach ($facturi as $factura => $bucati) {
            // Importul facut a doua oara nu dubleaza ciornele.
            $referinte = [
                'Factura ' . $factura,
                'Retur ' . $factura,
                'Retur ' . $factura . ' (TTN)',
                'Retur ' . $factura . ' (LIC)',
                'Transfer ' . $factura,
            ];

            if (EtransportDeclaratie::whereIn('referinta_interna', $referinte)->exists()) {
                $rezultat['avertismente'][] = 'Factura ' . $factura . ' era deja adusă; sărită.';

                continue;
            }

            if (!isset($bucati['T02']) && !isset($bucati['T01'])) {
                $rezultat['avertismente'][] = 'Factura ' . $factura
                    . ': arhiva nu are recapitulația T02 (nici lista T01) — ciorna s-a făcut fără linii;'
                    . ' completați-le manual sau importați-le din fișier.';
            }

            $this->note = [];

            try {
                $declaratii = $this->ciorna((string) $factura, $bucati, $cifDeclarant, $userId);
            } catch (\Exception $e) {
                $rezultat['avertismente'][] = 'Factura ' . $factura . ': ' . $e->getMessage();

                continue;
            }

            foreach ($this->note as $nota) {
                $rezultat['avertismente'][] = 'Factura ' . $factura . ': ' . $nota;
            }

            foreach ($declaratii as $declaratie) {
                $locMagazin = $declaratie->loc_magazin;

                $rezultat['ciorne'][] = [
                    'id' => $declaratie->id,
                    'factura' => $declaratie->referinta_interna,
                    'magazin' => $locMagazin['magazin_denumire'] ?? null,
                ];

                // Un cod de magazin nestiut inca: utilizatorul e intrebat cum se numeste gestiunea.
                $codMagazin = mb_strtoupper((string) ($locMagazin['magazin_cod'] ?? ''));

                if ($codMagazin !== ''
                    && !isset($this->gestiunile()[$codMagazin])
                    && !isset($rezultat['gestiuni_noi'][$codMagazin])) {
                    $rezultat['gestiuni_noi'][$codMagazin] = [
                        'cod_furnizor' => $codMagazin,
                        'denumire_furnizor' => $locMagazin['magazin_denumire'] ?? null,
                    ];
                }
            }
        }

        foreach ($excele as $excel) {
            $this->ciornaDinExcel($excel, $cifDeclarant, $userId, $rezultat);
        }

        foreach ($pdfuri as $pdf) {
            $this->ciornaDinFacturaPdf($pdf, $cifDeclarant, $userId, $rezultat);
        }

        foreach ($this->gratuite as $gratuit) {
            $this->aseazaMarfaGratuita($gratuit, $cifDeclarant, $userId, $rezultat);
        }

        $rezultat['gestiuni_noi'] = array_values($rezultat['gestiuni_noi']);

        return $rezultat;
    }

    /**
     * Desface o arhivă în fișierele ei, adăugându-le la grupurile de facturi.
     *
     * Se citesc numai rapoartele la imprimantă — „.txt", „.prn", „.dat" —, iar
     * fiecare se recunoaște ca și cum ar fi stat singur în dosar: întâi după
     * nume, apoi după ce scrie în el. Restul rămâne acolo: arhiva mai poartă și
     * facturi PDF și alte fișiere care nu ne trebuie.
     */
    protected function desfaArhiva(array $fisier, array &$grupuri, array &$rezultat): void
    {
        $arhiva = new \ZipArchive();

        if ($arhiva->open($fisier['cale']) !== true) {
            $rezultat['avertismente'][] = 'Arhiva „' . basename($fisier['nume']) . '" nu a putut fi deschisă; sărită.';

            return;
        }

        $gasiteAici = 0;

        for ($i = 0; $i < $arhiva->numFiles; $i++) {
            $nume = basename($arhiva->getNameIndex($i));

            /*
             * [2026-09-21] Si din arhiva se citeste tot dupa continut, nu doar
             * dupa nume: furnizorul a inceput sa puna in ea „TARIC ....dat" in
             * loc de „T01_...". Cand se cautau doar numele, distinta intra si
             * lista pe articole nu, iar ciorna iesea fara nicio linie de marfa.
             */
            if (!in_array($this->extensia($nume), ['txt', 'text', 'prn', 'dat'], true)) {
                continue;
            }

            if ($this->aseazaContinut($nume, (string) $arhiva->getFromIndex($i), $grupuri, $rezultat)) {
                $gasiteAici++;
            }
        }

        $arhiva->close();

        if ($gasiteAici === 0) {
            $rezultat['avertismente'][] = 'Arhiva „' . basename($fisier['nume'])
                . '" nu are niciun raport de citit; sărită.';
        }
    }

    /**
     * [2026-10-14] Ciorna dintr-o factură PDF a furnizorului (marfă venită prin
     * curier, fără T02 și D01).
     *
     * Iese bifată „doar pentru Intrastat": marfa adusă de curier nu se declară
     * de noi la e-Transport, dar intră în Intrastat-ul lunii facturii. Bifa se
     * poate scoate din formular, când transportul chiar are nevoie de UIT.
     * Codurile vamale lipsesc din factură; le completează omul.
     */
    protected function ciornaDinFacturaPdf(array $fisier, ?string $cifDeclarant, ?int $userId, array &$rezultat): void
    {
        $nume = basename($fisier['nume']);

        try {
            $text = \App\Services\Anaf\Spv\TextPdf::dinCale($fisier['cale']);
        } catch (\Exception $e) {
            $rezultat['avertismente'][] = '„' . $nume . '": PDF-ul nu a putut fi citit; sărit.';

            return;
        }

        if (!ImportFacturaPdf::recunoaste($text)) {
            $rezultat['avertismente'][] = '„' . $nume . '" nu pare o factură a furnizorului; sărit.';

            return;
        }

        $factura = (new ImportFacturaPdf())->citeste($text);
        $eticheta = 'Factura ' . ($factura['numar'] ?: pathinfo($nume, PATHINFO_FILENAME));

        if ($factura['numar'] !== null && EtransportDeclaratie::whereIn('referinta_interna', [$eticheta, 'Retur ' . $factura['numar']])->exists()) {
            $rezultat['avertismente'][] = $eticheta . ' era deja adusă; sărită.';

            return;
        }

        if ($factura['linii'] === []) {
            $rezultat['avertismente'][] = '„' . $nume . '": factura nu are niciun articol de citit; sărită.';

            return;
        }

        $curs = $factura['data'] ? (float) cursBNR($factura['data'], $factura['valuta']) : 0.0;
        $linii = array_map(function ($linie) use ($curs) {
            $linie['valoare_lei'] = $curs > 0 ? round($linie['valoare'] * $curs, 2) : null;

            return $linie;
        }, $factura['linii']);

        $this->note = [];
        $magazin = $factura['magazin_cod'] ? $this->adresaMagazinului($factura['magazin_cod']) : [];
        $gestiune = $factura['magazin_cod'] ? ($this->gestiunile()[$factura['magazin_cod']] ?? null) : null;

        if ($gestiune !== null) {
            $magazin['magazin_denumire'] = $gestiune->denumire;
        }

        $declaratie = EtransportDeclaratie::create([
            'stare' => 'ciorna',
            'cif_declarant' => $cifDeclarant,
            'referinta_interna' => $eticheta,
            'tip_operatiune' => 10,
            'partener_tara' => 'IT',
            'partener_cod' => '00953910403',
            'partener_denumire' => 'TEDDY S.P.A.',
            'transportator_tara' => 'RO',
            'loc_start' => ['tip' => 'ptf', 'cod_ptf' => self::PTF_IMPLICIT],
            'loc_final' => ['tip' => 'adresa'] + $magazin,
            'documente' => [[
                'tip' => 20,
                'numar' => (string) $factura['numar'],
                'data' => $factura['data'] ?: '',
                'observatii' => 'factură PDF, transport prin curier',
            ]],
            'linii' => $linii,
            'valuta' => $factura['valuta'],
            'curs' => $curs ?: null,
            'doar_intrastat' => true,
            'fisiere_importate' => [$nume],
            'user_id' => $userId,
        ]);

        $rezultat['ciorne'][] = [
            'id' => $declaratie->id,
            'factura' => $eticheta,
            'magazin' => $magazin['magazin_denumire'] ?? $factura['magazin_cod'],
        ];

        $rezultat['avertismente'][] = $eticheta . ': adusă din PDF, bifată „doar pentru Intrastat" (nu se depune'
            . ' la e-Transport). Completați codurile vamale.';

        if ($factura['servicii'] !== []) {
            $rezultat['avertismente'][] = $eticheta . ': lăsate deoparte, fiindcă sunt servicii, nu marfă: '
                . implode('; ', $factura['servicii']) . '.';
        }

        foreach ($this->note as $nota) {
            $rezultat['avertismente'][] = $eticheta . ': ' . $nota;
        }
    }

    /**
     * Ciorna dintr-un Excel cu detaliile facturii.
     *
     * Excelul aduce doar marfa: cod vamal, cantități, greutăți și valori. N-are
     * nici partener, nici destinație, nici număr de factură, așa că ciorna se
     * numește după fișier și se completează în formular.
     */
    protected function ciornaDinExcel(array $fisier, ?string $cifDeclarant, ?int $userId, array &$rezultat): void
    {
        $nume = basename($fisier['nume']);
        $referinta = pathinfo($nume, PATHINFO_FILENAME);

        if (EtransportDeclaratie::where('referinta_interna', $referinta)->exists()) {
            $rezultat['avertismente'][] = '„' . $nume . '" era deja adus; sărit.';

            return;
        }

        try {
            $citit = $this->fisiere->importa([['nume' => $nume, 'cale' => $fisier['cale']]]);
        } catch (\Exception $e) {
            $rezultat['avertismente'][] = '„' . $nume . '": ' . $e->getMessage();

            return;
        }

        if ($citit['linii'] === []) {
            $rezultat['avertismente'][] = '„' . $nume . '" nu are nicio linie de citit; sărit.';

            return;
        }

        $linii = [];

        foreach ($citit['linii'] as $linie) {
            $linie['scop_operatiune'] = 101;
            $linie['valoare_lei'] = null;
            $linii[] = $linie;
        }

        $declaratie = EtransportDeclaratie::create([
            'stare' => 'ciorna',
            'cif_declarant' => $cifDeclarant,
            'referinta_interna' => $referinta,
            'tip_operatiune' => 10,
            'transportator_tara' => 'RO',
            'loc_start' => ['tip' => 'ptf', 'cod_ptf' => self::PTF_IMPLICIT],
            'loc_final' => ['tip' => 'adresa'],
            'linii' => $linii,
            'valuta' => $citit['antet']['valuta'] ?? 'EUR',
            'fisiere_importate' => [$nume],
            'user_id' => $userId,
        ]);

        $rezultat['ciorne'][] = [
            'id' => $declaratie->id,
            'factura' => $referinta,
            'magazin' => null,
        ];

        $rezultat['avertismente'][] = '„' . $nume . '": Excelul aduce doar marfa;'
            . ' completați partenerul, documentul și locul de descărcare.';
    }

    /**
     * Numărul facturii: din coada numelui („..._10053419.TXT"), cum vine la
     * livrări; la retururi numele nu-l poartă și se citește din antetul
     * fișierelor — „Documents: 10074615 of ...", „Doc number: ..." sau, în
     * distinta D01, „Number ......: 10074615 del ...".
     */
    protected function numarulFacturii(string $stem, array $bucati): string
    {
        if (preg_match('/_(\d+)$/', $stem, $gasit)) {
            return $gasit[1];
        }

        foreach (['T02', 'T01', 'D01'] as $tip) {
            $numar = isset($bucati[$tip]) ? $this->numarulDinContinut($bucati[$tip]) : null;

            if ($numar !== null) {
                return $numar;
            }
        }

        return $stem;
    }

    /**
     * O ciornă dintr-o factură: liniile din T02 (sau din T01, la retururi),
     * destinația din D01.
     *
     * Unele arhive vin fără T02 la anumite facturi: ciorna se face atunci
     * doar cu destinația și factura, iar liniile le pune omul.
     */
    /** @return array<int, EtransportDeclaratie> una singură, ori cele două ale unui retur */
    protected function ciorna(string $factura, array $bucati, ?string $cifDeclarant, ?int $userId): array
    {
        $citit = ['linii' => [], 'antet' => []];
        $tipLinii = isset($bucati['T02']) ? 'T02' : (isset($bucati['T01']) ? 'T01' : null);

        if ($tipLinii !== null) {
            // Raportul se citeste cu parserul lui obisnuit, dintr-un fisier trecator.
            $cale = tempnam(sys_get_temp_dir(), 'etr');
            file_put_contents($cale, $bucati[$tipLinii]);

            try {
                $citit = $this->fisiere->importa([['nume' => $tipLinii . '_' . $factura . '.txt', 'cale' => $cale]]);
            } finally {
                @unlink($cale);
            }

            if ($citit['linii'] === []) {
                throw new EtransportException(
                    ($tipLinii === 'T02' ? 'recapitulația T02' : 'lista pe articole T01') . ' nu are nicio linie de citit.'
                );
            }
        }

        $antet = $citit['antet'];

        // [2026-12-04] Transferul intre magazine isi are ciorna lui, pe drum national.
        if (isset($bucati['D04'])) {
            return [$this->ciornaTransferului($factura, $bucati['D04'], $citit, $cifDeclarant, $userId)];
        }

        // Bifa „marfă retur" e mai tare decât ce se citește din fișiere.
        $retur = $this->marfaRetur || $this->esteRetur($bucati);

        /*
         * Magazinul: la livrari e destinatia din blocul „Destinazione" al
         * distinctei; la retururi e expeditorul, cu codul pe randul „From", iar
         * adresa lui se ia din ultima declaratie a aceluiasi magazin.
         */
        $magazin = $retur
            ? $this->magazinulReturului($bucati)
            : (isset($bucati['D01']) ? $this->destinatia($bucati['D01']) : []);

        // Cand gestiunea e stiuta, denumirea magazinului se ia din ea, nu de la furnizor.
        $gestiune = isset($magazin['magazin_cod'])
            ? ($this->gestiunile()[mb_strtoupper($magazin['magazin_cod'])] ?? null)
            : null;

        if ($gestiune !== null) {
            $magazin['magazin_denumire'] = $gestiune->denumire;
        }

        /*
         * [2026-10-30] La livrare, adresa unui magazin cunoscut se ia din
         * ultima lui declaratie validata, nu din distinta. Distinta o taie la
         * 35 de caractere, iar la unele magazine o scrie in italiana: Mega Mall
         * venea cu „CENTRO COMMERCIALE MEGA MALL BULEVA", „BUCHARESTI". Adresa
         * primita deja de ANAF e cea buna; fara una, ramane cea din distinta.
         */
        if (!$retur && $gestiune !== null) {
            $magazin = $this->adresaValidata($magazin);
        }

        $dataFacturii = $antet['document_data']
            ?? (isset($bucati['D01']) ? $this->dataDinD01($bucati['D01']) : null);
        $curs = $dataFacturii ? (float) cursBNR($dataFacturii, $antet['valuta'] ?? 'EUR') : 0.0;

        $linii = [];

        /*
         * [2026-09-16] Marfa care se intoarce nu mai merge spre comercializare,
         * asa ca scopul ei e „Altele" (9901). Se potriveste amandurora
         * drumurilor returului: si transportului national, si livrarii
         * intracomunitare.
         *
         * [2026-10-02] Si la returul recunoscut din fisiere (nota de credit),
         * nu doar la cel bifat: altfel omul schimba scopul linie cu linie.
         */
        $scop = $retur ? 9901 : 101;

        foreach ($citit['linii'] as $linie) {
            $linie['scop_operatiune'] = $scop;
            $linie['valoare_lei'] = $curs > 0 && $linie['valoare'] !== null
                ? round($linie['valoare'] * $curs, 2)
                : null;

            $linii[] = $linie;
        }

        // Livrare: de la frontiera la magazin (AIC). Retur: de la magazin la frontiera (LIC).
        $ptf = ['tip' => 'ptf', 'cod_ptf' => self::PTF_IMPLICIT];
        $adresaMagazin = ['tip' => 'adresa'] + $magazin;

        $comun = [
            'stare' => 'ciorna',
            'cif_declarant' => $cifDeclarant,
            'transportator_tara' => 'RO',
            'documente' => [[
                'tip' => 20,
                'numar' => $factura,
                'data' => $dataFacturii ?: '',
                'observatii' => '',
            ]],
            'linii' => $linii,
            'valuta' => $antet['valuta'] ?? 'EUR',
            'curs' => $curs ?: null,
            'fisiere_importate' => ['arhiva: factura ' . $factura],
            'user_id' => $userId,
        ];

        $partenerStrain = [
            'partener_tara' => $antet['partener_tara'] ?? 'IT',
            'partener_cod' => $antet['partener_cod'] ?? null,
            'partener_denumire' => $antet['partener_denumire'] ?? null,
        ];

        /*
         * [2026-09-16] Marfa de retur face doua drumuri, deci doua declaratii:
         * din magazin la depozitul transportatorului, pe teritoriul national,
         * si de acolo afara din tara. Fiecare isi are UIT-ul ei.
         */
        if ($this->marfaRetur) {
            $depozit = $this->adresaDepozitului();

            return [
                EtransportDeclaratie::create($comun + [
                    'referinta_interna' => 'Retur ' . $factura . ' (TTN)',
                    'tip_operatiune' => 30,
                    // Pe drumul din tara marfa ramane a clientului: el e si partener.
                    'partener_tara' => 'RO',
                    'partener_cod' => $cifDeclarant,
                    'partener_denumire' => $this->denumireaClientului(),
                    'loc_start' => $adresaMagazin,
                    'loc_final' => ['tip' => 'adresa'] + $depozit,
                ]),
                EtransportDeclaratie::create($comun + $partenerStrain + [
                    'referinta_interna' => 'Retur ' . $factura . ' (LIC)',
                    'tip_operatiune' => 20,
                    /*
                     * Din depozit pleaca afara din tara. Din magazin ramane doar
                     * numele, ca sa se stie a cui e declaratia; codul lui nu, ca
                     * altfel adresa depozitului ar trece drept adresa
                     * magazinului la urmatorul retur din acelasi magazin.
                     */
                    'loc_start' => ['tip' => 'adresa'] + $depozit
                        + array_filter(['magazin_denumire' => $magazin['magazin_denumire'] ?? null]),
                    'loc_final' => $ptf,
                ]),
            ];
        }

        return [
            EtransportDeclaratie::create($comun + $partenerStrain + [
                'referinta_interna' => ($retur ? 'Retur ' : 'Factura ') . $factura,
                'tip_operatiune' => $retur ? 20 : 10,
                'loc_start' => $retur ? $adresaMagazin : $ptf,
                'loc_final' => $retur ? $ptf : $adresaMagazin,
            ]),
        ];
    }

    /**
     * [2026-12-04] Ciorna unui transfer de marfă între două magazine.
     *
     * Marfa nu trece frontiera: e un transport național (TTN), de la magazinul
     * care trimite la cel care primește, cu scopul „Transfer între gestiuni".
     * Marfa rămâne a clientului, deci tot el e și partenerul, iar documentul e
     * un aviz de însoțire, nu o factură. Liniile vin din T05, cele două
     * magazine din D04.
     */
    protected function ciornaTransferului(
        string $numar,
        string $detaliu,
        array $citit,
        ?string $cifDeclarant,
        ?int $userId
    ): EtransportDeclaratie {
        $antet = $citit['antet'];
        $data = $antet['document_data'] ?? $this->dataTransferului($detaliu);
        $valuta = $antet['valuta'] ?? 'EUR';
        $curs = $data ? (float) cursBNR($data, $valuta) : 0.0;

        $linii = [];

        foreach ($citit['linii'] as $linie) {
            $linie['scop_operatiune'] = self::SCOP_TRANSFER;
            $linie['valoare_lei'] = $curs > 0 && $linie['valoare'] !== null
                ? round($linie['valoare'] * $curs, 2)
                : null;

            $linii[] = $linie;
        }

        $plecare = $this->magazinulTransferului($detaliu, 'Supplier');
        $sosire = $this->magazinulTransferului($detaliu, 'Consignee');

        foreach (['plecare' => $plecare, 'sosire' => $sosire] as $capat => $magazin) {
            if (trim((string) ($magazin['strada'] ?? '')) === '') {
                $this->note[] = 'nu am găsit adresa magazinului de ' . $capat . '; completați-o pe ciornă.';
            }
        }

        return EtransportDeclaratie::create([
            'stare' => 'ciorna',
            'referinta_interna' => 'Transfer ' . $numar,
            'tip_operatiune' => 30,
            'cif_declarant' => $cifDeclarant,
            'transportator_tara' => 'RO',
            'partener_tara' => 'RO',
            'partener_cod' => $cifDeclarant,
            'partener_denumire' => $this->denumireaClientului(),
            'documente' => [[
                'tip' => 30,
                'numar' => $numar,
                'data' => $data ?: '',
                'observatii' => '',
            ]],
            'linii' => $linii,
            'valuta' => $valuta,
            'curs' => $curs ?: null,
            'loc_start' => ['tip' => 'adresa'] + $plecare,
            'loc_final' => ['tip' => 'adresa'] + $sosire,
            'fisiere_importate' => ['arhiva: transfer ' . $numar],
            'user_id' => $userId,
        ]);
    }

    /**
     * Un magazin al transferului, din antetul detaliului D04:
     *
     *   Supplier.....:  0029818 036
     *   NEG0002450      S.C. EMPORIO COM SRL                Payment .......: ...
     *                   ELECTROPUTERE MALL SHOPPING MALL, CALEA
     *                   200000     CRAIOVA     RO
     *
     * Antetul are două coloane pe același rând; se ia doar cea din stânga,
     * tăiată la trei spații. Strada e tăiată de furnizor la 40 de caractere,
     * așa că la un magazin cunoscut adresa se ia din ultima lui declarație
     * primită de ANAF, iar denumirea din gestiune.
     *
     * @param string $rol  „Supplier" (cine trimite) sau „Consignee" (cine primește)
     * @return array<string, mixed>
     */
    protected function magazinulTransferului(string $detaliu, string $rol): array
    {
        $randuri = preg_split('/\r\n|\r|\n/', $detaliu);
        $magazin = [];

        foreach ($randuri as $index => $rand) {
            if (!preg_match('/^\s*' . $rol . '\.*\s*:/i', $rand)) {
                continue;
            }

            if (preg_match('/^\s*(NEG\w+)\s{2,}(.+?)(?:\s{3,}|\s*$)/i', $randuri[$index + 1] ?? '', $gasit)) {
                $magazin['magazin_cod'] = mb_strtoupper($gasit[1]);
                $magazin['magazin_denumire'] = trim($gasit[2]);
            }

            $oras = '/^\s*(\d{5,6})\s+(.+?)\s{2,}RO(?:\s|$)/i';

            if (!preg_match($oras, $randuri[$index + 2] ?? '')
                && preg_match('/^\s+(\S.*?)(?:\s{3,}|\s*$)/', $randuri[$index + 2] ?? '', $gasit)) {
                $magazin['strada'] = trim($gasit[1], ' ,');
            }

            foreach ([$index + 3, $index + 2] as $randOras) {
                if (!preg_match($oras, $randuri[$randOras] ?? '', $gasit)) {
                    continue;
                }

                $magazin['localitate'] = trim($gasit[2]);

                $judet = self::ORASE[strtoupper(trim($gasit[2]))] ?? null;

                if ($judet !== null) {
                    $magazin['cod_judet'] = $judet;
                }

                if ((int) $gasit[1] !== 0) {
                    $magazin['cod_postal'] = $gasit[1];
                }

                break;
            }

            break;
        }

        $gestiune = isset($magazin['magazin_cod'])
            ? ($this->gestiunile()[$magazin['magazin_cod']] ?? null)
            : null;

        if ($gestiune !== null) {
            $magazin['magazin_denumire'] = $gestiune->denumire;
            $magazin = $this->adresaValidata($magazin);
        }

        return $magazin;
    }

    /** Data transferului, din antetul D04: „Number ......:  150446    Dt   4/12/2026". */
    protected function dataTransferului(string $detaliu): ?string
    {
        if (preg_match('/Number\s*\.*\s*:\s*\d+\s+Dt\s+(\d{1,2})\/(\d{1,2})\/(\d{4})/i', $detaliu, $gasit)) {
            return sprintf('%04d-%02d-%02d', $gasit[3], $gasit[2], $gasit[1]);
        }

        return null;
    }

    /**
     * Așază un raport la factura lui.
     *
     * Fișierele din arhive își spun felul din nume: „T02_...", „D01_...". Cele
     * lăsate de-a dreptul în dosar nu, iar furnizorul le mai schimbă și numele,
     * și extensia — „TARIC 01 ACC SH 10076193.dat" e lista pe articole, iar
     * „236203000002.txt" e distinta ei. De aceea, când numele nu spune nimic,
     * felul se citește din conținut, iar factura de care ține din antet.
     */
    protected function aseazaRaportul(array $fisier, array &$grupuri, array &$rezultat): void
    {
        $this->aseazaContinut(
            basename($fisier['nume']),
            (string) file_get_contents($fisier['cale']),
            $grupuri,
            $rezultat
        );
    }

    /**
     * Pune un raport la factura lui, oriunde ar fi fost găsit.
     *
     * Trece pe aici și ce vine dintr-o arhivă, și ce stă de-a dreptul în dosar:
     * amândouă se recunosc la fel, întâi după nume, apoi după ce scrie în ele.
     *
     * @return bool  s-a așezat undeva
     */
    protected function aseazaContinut(string $nume, string $continut, array &$grupuri, array &$rezultat): bool
    {
        // [2026-10-09] Marfa gratuita: se pune deoparte, se aseaza dupa facturi.
        if (ImportDdtGratuit::recunoaste($nume, $continut)) {
            $this->gratuite[] = ['nume' => $nume, 'continut' => $continut];

            return true;
        }

        // Detaliul de articole al facturii: stim ce e si nu ne trebuie.
        if (preg_match('/^FT1_/i', $nume)) {
            return false;
        }

        if (preg_match(self::TIPAR_FISIER, $nume, $gasit)) {
            $fel = strtoupper($gasit[1]);

            // [2026-12-04] T05 e recapitulatia transferului: se citeste ca T02.
            $grupuri[$gasit[2]][$fel === 'T05' ? 'T02' : $fel] = $continut;

            return true;
        }

        $fel = $this->felulRaportului($continut);

        if ($fel === null) {
            $rezultat['avertismente'][] = '„' . $nume . '" nu e T02, T01 sau D01; sărit.';

            return false;
        }

        $factura = $this->numarulDinContinut($continut);

        if ($factura === null) {
            $rezultat['avertismente'][] = '„' . $nume . '" e ' . $fel
                . ', dar nu-i găsesc numărul facturii în antet; sărit.';

            return false;
        }

        $grupuri[$factura][$fel] = $continut;

        return true;
    }

    /** Extensia, cu litere mici. */
    protected function extensia(string $nume): string
    {
        return strtolower(pathinfo($nume, PATHINFO_EXTENSION));
    }

    /**
     * E o arhivă ZIP, orice ar spune numele?
     *
     * Fișierul încărcat din buton ajunge aici sub numele unuia trecător —
     * „/tmp/phpA1B2C3" —, care n-are nicio extensie. Judecat numai după nume,
     * nu mai era recunoscut ca arhivă, iar importul se oprea cu „Nu s-a găsit
     * nimic de citit", deși înăuntru erau toate rapoartele.
     *
     * Semnul unei arhive stă în primii patru octeți ai ei, si nu minte.
     */
    protected function esteArhiva(string $cale): bool
    {
        $capat = @file_get_contents($cale, false, null, 0, 4);

        return $capat !== false && strncmp($capat, "PK", 4) === 0;
    }

    /**
     * Ce fel de raport e, citit din conținut.
     *
     * Lista pe articole se caută prima: antetul ei poartă și „Made In", dar
     * lipit de coloanele dinaintea lui, nu la începutul rândului ca la
     * recapitulație.
     */
    protected function felulRaportului(string $continut): ?string
    {
        if (ImportRaportArticole::recunoaste($continut)) {
            return 'T01';
        }

        if (ImportRaportText::recunoaste($continut)) {
            return 'T02';
        }

        // [2026-12-04] Detaliul transferului intre magazine.
        if (preg_match(self::SEMN_TRANSFER, $continut) && preg_match('/^\s*Consignee\.*\s*:/mi', $continut)) {
            return 'D04';
        }

        // Distinta: „DISTINTA CON LISTINI VENDITA", cu blocul „Destinazione".
        if (preg_match('/DISTINTA|^\s*Destinazione\.*\s*:/mi', $continut)) {
            return 'D01';
        }

        return null;
    }

    /** Numărul facturii din antetul unui raport. */
    protected function numarulDinContinut(string $continut): ?string
    {
        $tipar = '/^\s*(?:Doc number|Documents|Numero documento|Number)\s*\.*\s*:\s*(\d+)\s+(?:of|del)\b/im';

        if (preg_match($tipar, $continut, $gasit)) {
            return $gasit[1];
        }

        /*
         * [2026-12-04] Detaliul transferului (D04) il poarta altfel, cu zerourile
         * din fata, cum e scris si in recapitulatia lui:
         * „Num.Documento Mitten  023\033     0150446  04.12.2026".
         */
        $transfer = '/Num\.Documento\s+\S+\s+\S+\s+(\d+)\s+\d{2}\.\d{2}\.\d{4}/i';

        return preg_match($transfer, $continut, $gasit) ? $gasit[1] : null;
    }

    /**
     * Magazinul din care pleacă marfa de retur.
     *
     * În distinta unui retur el e expeditorul, cu codul pe rândul „From". Când
     * bifa „marfă retur" e pusă pe o arhivă de livrare, rândul acela lipsește:
     * atunci magazinul e cel din blocul „Destinazione", adică tot el, doar că
     * scris ca destinatar al livrării de atunci.
     *
     * @return array<string, mixed>
     */
    protected function magazinulReturului(array $bucati): array
    {
        $cod = $this->magazinulDinD01($bucati['D01'] ?? '');

        if ($cod !== null) {
            return $this->adresaMagazinului($cod);
        }

        $destinatie = isset($bucati['D01']) ? $this->destinatia($bucati['D01']) : [];

        if ($destinatie !== []) {
            return $destinatie;
        }

        // Nici „From", nici „Destinazione": se spune omului si ramane gol.
        return $this->adresaMagazinului(null);
    }

    /**
     * Depozitul transportatorului, de unde marfa de retur pleacă din țară.
     *
     * Se ia din ultima declarație de transport național a clientului: acolo a
     * fost scris ultima oară. Fără una, ciorna rămâne cu locul gol și se spune
     * omului să-l completeze.
     *
     * @return array<string, mixed>
     */
    protected function adresaDepozitului(): array
    {
        $anterioara = EtransportDeclaratie::where('tip_operatiune', 30)
            ->whereNotNull('loc_final')
            ->orderByDesc('id')
            ->first();

        $depozit = $anterioara ? (array) $anterioara->loc_final : [];

        // Magazinul de pe declaratia veche n-are ce cauta pe cea noua.
        unset($depozit['tip'], $depozit['magazin_cod'], $depozit['magazin_denumire']);

        if ($depozit === []) {
            $this->note[] = 'nu există nicio declarație de transport național din care să iau adresa'
                . ' depozitului transportatorului; completați-o pe cele două ciorne.';
        }

        return $depozit;
    }

    /** Denumirea clientului, partener pe drumul dinăuntrul țării. */
    protected function denumireaClientului(): ?string
    {
        $companie = \App\Support\ContextCompanie::curenta();

        return $companie ? optional(\App\Models\Company::find($companie))->denumire : null;
    }

    /**
     * Retur, nu livrare: distinta e o notă de credit, sau liniile vin din
     * lista T01 în lipsa recapitulației T02 (așa vin arhivele „RESO").
     */
    protected function esteRetur(array $bucati): bool
    {
        if (isset($bucati['D01']) && preg_match('/CREDIT\s+NOTE/i', $bucati['D01'])) {
            return true;
        }

        return isset($bucati['T01']) && !isset($bucati['T02']);
    }

    /**
     * Codul magazinului care trimite returul, de pe rândul distinctei:
     * „From  S.C. EMPORIO COM SRL                     NEG0001474".
     */
    protected function magazinulDinD01(string $continut): ?string
    {
        if (preg_match('/^\s*From\s+.+?\s{2,}(NEG\w+)/im', $continut, $gasit)) {
            return mb_strtoupper($gasit[1]);
        }

        return null;
    }

    /**
     * Adresa magazinului, din ultima declarație care l-a avut ca destinație
     * (sau ca plecare, la un retur anterior). Fără una, ciorna pornește doar
     * cu codul și denumirea, iar adresa o pune omul.
     *
     * @return array<string, mixed>
     */
    protected function adresaMagazinului(?string $cod): array
    {
        if ($cod === null) {
            $this->note[] = 'distinta nu spune de la ce magazin pleacă returul; completați adresa de plecare.';

            return [];
        }

        $anterioara = EtransportDeclaratie::where(function ($q) use ($cod) {
            $q->where('loc_final->magazin_cod', $cod)->orWhere('loc_start->magazin_cod', $cod);
        })->orderByDesc('id')->first();

        if ($anterioara === null) {
            $this->note[] = 'magazinul ' . $cod . ' nu are nicio declarație anterioară din care să-i iau adresa;'
                . ' completați adresa de plecare.';

            return ['magazin_cod' => $cod];
        }

        /*
         * Adresa se ia din locul care poartă chiar codul căutat, nu din cel pe
         * care l-ar bănui felul operațiunii: la transportul național (30)
         * magazinul stă la plecare când marfa se întoarce de la el, și la
         * sosire când i se duce, iar „loc_magazin" nu are cum să le deosebească.
         */
        $adresa = [];

        foreach ([$anterioara->loc_magazin, (array) $anterioara->loc_start, (array) $anterioara->loc_final] as $loc) {
            if (($loc['magazin_cod'] ?? null) === $cod) {
                $adresa = $loc;

                break;
            }
        }

        unset($adresa['tip']);

        return ['magazin_cod' => $cod] + $adresa;
    }

    /**
     * [2026-10-09] Marfa gratuită dintr-un DT1 intră în ciorna facturii aceluiași
     * magazin, din aceeași zi: pleacă în același camion, deci sub același UIT.
     *
     * Se adaugă liniile ei, cu valoare zero și scopul „Gratuități", iar
     * documentul ei se trece al doilea pe declarație. Codul vamal rămâne gol:
     * documentul nu-l are, îl completează omul.
     *
     * Fără o ciornă a magazinului — factura n-a venit, ori declarația ei a
     * plecat deja —, marfa își face ciorna ei, cu valoare zero.
     */
    protected function aseazaMarfaGratuita(array $gratuit, ?string $cifDeclarant, ?int $userId, array &$rezultat): void
    {
        $ddt = (new ImportDdtGratuit())->citeste($gratuit['continut']);
        $eticheta = 'Marfa gratuită ' . ($ddt['numar'] ?: $gratuit['nume']);

        if ($ddt['linii'] === []) {
            $rezultat['avertismente'][] = $eticheta . ': documentul nu are niciun articol de citit; sărit.';

            return;
        }

        // Importul facut a doua oara nu dubleaza liniile.
        if ($ddt['numar'] !== null && $this->ddtDejaAdus($ddt['numar'])) {
            $rezultat['avertismente'][] = $eticheta . ' era deja adusă; sărită.';

            return;
        }

        $document = [
            'tip' => 30,
            'numar' => (string) $ddt['numar'],
            'data' => $ddt['data'] ?: '',
            'observatii' => 'marfă gratuită',
        ];

        $ciorna = $this->ciornaMagazinului($ddt['magazin_cod'], $ddt['data'], $rezultat);
        $cate = count($ddt['linii']);

        if ($ciorna !== null) {
            $ciorna->linii = array_merge($ciorna->linii ?: [], $ddt['linii']);
            $ciorna->documente = array_merge($ciorna->documente ?: [], [$document]);
            $ciorna->save();

            $rezultat['avertismente'][] = sprintf(
                '%s: %d %s cu valoare zero %s la %s (%s); completați codul vamal.',
                $eticheta,
                $cate,
                $cate === 1 ? 'linie' : 'linii',
                $cate === 1 ? 'adăugată' : 'adăugate',
                $ciorna->referinta_interna,
                $ciorna->loc_magazin['magazin_denumire'] ?? $ddt['magazin_cod']
            );

            return;
        }

        $this->note = [];
        $magazin = $this->adresaMagazinului($ddt['magazin_cod']);
        $gestiune = $ddt['magazin_cod'] ? ($this->gestiunile()[$ddt['magazin_cod']] ?? null) : null;

        if ($gestiune !== null) {
            $magazin['magazin_denumire'] = $gestiune->denumire;
        }

        $declaratie = EtransportDeclaratie::create([
            'stare' => 'ciorna',
            'cif_declarant' => $cifDeclarant,
            'referinta_interna' => $eticheta,
            'tip_operatiune' => 10,
            'transportator_tara' => 'RO',
            'partener_tara' => 'IT',
            'partener_denumire' => 'TEDDY S.P.A.',
            'loc_start' => ['tip' => 'ptf', 'cod_ptf' => self::PTF_IMPLICIT],
            'loc_final' => ['tip' => 'adresa'] + $magazin,
            'documente' => [$document],
            'linii' => $ddt['linii'],
            'valuta' => 'EUR',
            'valoare_zero' => true,
            'fisiere_importate' => [$gratuit['nume']],
            'user_id' => $userId,
        ]);

        $rezultat['ciorne'][] = [
            'id' => $declaratie->id,
            'factura' => $declaratie->referinta_interna,
            'magazin' => $magazin['magazin_denumire'] ?? $ddt['magazin_cod'],
        ];

        $rezultat['avertismente'][] = $eticheta . ': magazinul n-are o ciornă de factură din aceeași zi;'
            . ' s-a făcut o ciornă a ei, cu valoare zero. Completați codul vamal.';

        foreach ($this->note as $nota) {
            $rezultat['avertismente'][] = $eticheta . ': ' . $nota;
        }
    }

    /**
     * Ciorna facturii pe care o primește același magazin în aceeași zi.
     *
     * Întâi printre ciornele făcute acum, apoi printre cele rămase nedepuse din
     * zilele dinainte, cu factura din aceeași zi. La două facturi, prima.
     */
    protected function ciornaMagazinului(?string $cod, ?string $data, array $rezultat): ?EtransportDeclaratie
    {
        if ($cod === null) {
            return null;
        }

        $acum = array_column($rezultat['ciorne'], 'id');

        $candidate = EtransportDeclaratie::where('stare', 'ciorna')
            ->where('tip_operatiune', 10)
            ->where('loc_final->magazin_cod', $cod)
            ->where('created_at', '>=', now()->subDays(30))
            ->orderBy('id')
            ->get()
            ->filter(function (EtransportDeclaratie $d) use ($data) {
                $prima = ($d->documente ?: [])[0] ?? [];

                return $data === null || ($prima['data'] ?? null) === $data;
            });

        return $candidate->first(function (EtransportDeclaratie $d) use ($acum) {
            return in_array($d->id, $acum, true);
        }) ?: $candidate->first();
    }

    /** E documentul acesta deja pe vreo declarație, ca marfă gratuită? */
    protected function ddtDejaAdus(string $numar): bool
    {
        return EtransportDeclaratie::where('created_at', '>=', now()->subDays(60))
            ->where(function ($q) use ($numar) {
                $q->where('referinta_interna', 'Marfa gratuită ' . $numar)
                    ->orWhere('documente', 'like', '%"numar": "' . $numar . '"%')
                    ->orWhere('documente', 'like', '%"numar":"' . $numar . '"%');
            })
            ->get()
            ->contains(function (EtransportDeclaratie $d) use ($numar) {
                foreach ($d->documente ?: [] as $document) {
                    if ((string) ($document['numar'] ?? '') === $numar && (int) ($document['tip'] ?? 0) === 30) {
                        return true;
                    }
                }

                return $d->referinta_interna === 'Marfa gratuită ' . $numar;
            });
    }

    /**
     * Adresa magazinului din ultima lui declarație validată (cu UIT), peste cea
     * din distinta. Codul și denumirea rămân cele de acum.
     *
     * @param array<string, mixed> $magazin
     * @return array<string, mixed>
     */
    protected function adresaValidata(array $magazin): array
    {
        $cod = $magazin['magazin_cod'] ?? null;

        if ($cod === null) {
            return $magazin;
        }

        $validata = EtransportDeclaratie::where('stare', 'validata')
            ->where('loc_final->magazin_cod', $cod)
            ->orderByDesc('id')
            ->first();

        $adresa = $validata ? (array) $validata->loc_final : [];

        if (trim((string) ($adresa['strada'] ?? '')) === '') {
            return $magazin;
        }

        $campuri = ['cod_judet', 'localitate', 'strada', 'numar', 'cod_postal', 'alte_info'];
        $pastrate = array_diff_key($magazin, array_flip($campuri));

        return $pastrate + array_intersect_key($adresa, array_flip($campuri));
    }

    /** Gestiunile companiei curente, pe codul furnizorului (NEG*). */
    protected function gestiunile()
    {
        if ($this->gestiuni === null) {
            $this->gestiuni = EtransportGestiune::peCodFurnizor();
        }

        return $this->gestiuni;
    }

    /**
     * Data facturii din antetul distinctei D01, când T02 lipsește:
     * „Number ......:   10053419     del  3/07/2026".
     */
    protected function dataDinD01(string $continut): ?string
    {
        if (preg_match('/(?:Number|Numero)\s*\.*\s*:\s*\d+\s+del\s+(\d{1,2})\/(\d{1,2})\/(\d{4})/i', $continut, $gasit)) {
            return sprintf('%04d-%02d-%02d', $gasit[3], $gasit[2], $gasit[1]);
        }

        return null;
    }

    /**
     * Destinația finală, din antetul distinctei D01.
     *
     * Blocul arată așa, pe trei rânduri:
     *
     *   Destinazione.:  0029818 007 S.C. EMPORIO COM SRL MAGAZIN TERRAN
     *   NEG0000548      BD GEN GH MAGHERU, NR 33, SECTOR 1,
     *                   000000     BUCURESTI     RO
     *
     * Primul rând poartă denumirea magazinului, al doilea codul lui și strada,
     * al treilea orașul — din care se deduce județul.
     *
     * @return array<string, mixed>
     */
    protected function destinatia(string $continut): array
    {
        $randuri = preg_split('/\r\n|\r|\n/', $continut);

        foreach ($randuri as $index => $rand) {
            /*
             * Distinta are doua coloane pe acelasi rand: destinatia in stanga,
             * scadentele si sconturile in dreapta, despartite de spatii multe.
             * Se ia doar coloana din stanga — taiata la 3+ spatii.
             */
            if (!preg_match('/Destinazione\.*\s*:\s*\d+\s+\d+\s+(.+?)(?:\s{3,}|\s*$)/i', $rand, $gasit)) {
                continue;
            }

            $destinatie = ['magazin_denumire' => trim($gasit[1])];
            $oras = '/^\s*(\d{5,6})?\s+(.+?)\s{2,}RO(?:\s|$)/i';

            /*
             * Randul urmator: codul magazinului si strada. Depozitele nu au
             * cod NEG — ramane doar strada, tot in coloana din stanga.
             */
            if (preg_match('/^\s*(NEG\w+)\s{2,}(.+?)(?:\s{3,}|\s*$)/i', $randuri[$index + 1] ?? '', $gasit)) {
                $destinatie['magazin_cod'] = $gasit[1];
                $destinatie['strada'] = trim($gasit[2], ' ,');
            } elseif (!preg_match($oras, $randuri[$index + 1] ?? '')
                && preg_match('/^\s+(\S.*?)(?:\s{3,}|\s*$)/', $randuri[$index + 1] ?? '', $gasit)) {
                $destinatie['strada'] = trim($gasit[1], ' ,');
            }

            // Apoi orasul: "000000     BUCURESTI     RO".
            foreach ([$index + 2, $index + 1] as $randOras) {
                if (!preg_match($oras, $randuri[$randOras] ?? '', $gasit)) {
                    continue;
                }

                $destinatie['localitate'] = trim($gasit[2]);

                $judet = self::ORASE[strtoupper(trim($gasit[2]))] ?? null;

                if ($judet !== null) {
                    $destinatie['cod_judet'] = $judet;
                }

                if (!empty($gasit[1]) && (int) $gasit[1] !== 0) {
                    $destinatie['cod_postal'] = $gasit[1];
                }

                break;
            }

            return $destinatie;
        }

        return [];
    }
}
