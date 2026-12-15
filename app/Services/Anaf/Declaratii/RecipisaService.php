<?php

namespace App\Services\Anaf\Declaratii;

use App\Models\AnafCertificat;
use App\Models\AnafDeclaratie;
use App\Models\AnafSocietate;
use App\Services\Anaf\Arhiva\ArhivaService;
use App\Services\Anaf\Spv\CertificatService;
use App\Services\Anaf\Spv\SpvClient;
use App\Services\Anaf\Spv\SpvException;
use App\Services\Anaf\Spv\SpvStorage;
use App\Services\Anaf\Spv\TextPdf;
use App\Services\Anaf\Jurnal;
use Illuminate\Support\Facades\Storage;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Preluarea recipiselor pentru declaratiile depuse. Sursa principala este SPV
 * (mesaje de tip RECIPISA, potrivite dupa indicele de incarcare); cand SPV nu
 * are inca mesajul, starea se interogheaza public pe StareD112.
 */
class RecipisaService
{
    protected $config;
    protected $spvClient;
    protected $spvStorage;

    /** Arhiva de pe calculatorul clientului; lipseste doar in teste. */
    protected $arhiva;

    /** Alegerea certificatului cu care se intreaba SPV; lipseste doar in teste. */
    protected $certificate;

    /** Listele de mesaje SPV deja aduse, una pe certificat. */
    protected $liste = [];

    /**
     * Paginile StareD112 aduse deodată, pe numărul declarației.
     *
     * Se țin doar cât ține cererea de acum: starea unei declarații se schimbă
     * la ANAF de la un ceas la altul, iar o pagină păstrată mai mult ar spune
     * ce era, nu ce este.
     */
    protected $paginiStare = [];

    /**
     * Gazda StareD112 care raspunde acum, tinuta minte cat tine cererea.
     *
     * StareD112 traieste pe mai multe gazde-surori; cand una cade, cererea trece
     * la urmatoarea (vezi `bazaStare`). O data aleasa, aceeasi gazda serveste tot
     * ce urmeaza — lista starilor, pagina fiecarei declaratii, recipisa —, ca sa
     * nu fie cautata la fiecare pas.
     */
    protected $bazaStare = null;

    public function __construct(
        array $config,
        SpvClient $spvClient,
        SpvStorage $spvStorage,
        ?ArhivaService $arhiva = null,
        ?CertificatService $certificate = null
    ) {
        $this->config = $config;
        $this->spvClient = $spvClient;
        $this->spvStorage = $spvStorage;
        $this->arhiva = $arhiva;
        $this->certificate = $certificate;
    }

    /**
     * Verifica toate declaratiile care asteapta recipisa.
     *
     * @return array{verificate: int, descarcate: int, erori: array}
     */
    public function verificaToate(int $zile = 60): array
    {
        $this->arhiveazaRamase();

        $declaratii = AnafDeclaratie::asteaptaRecipisa()->get();

        if ($declaratii->isEmpty()) {
            return ['verificate' => 0, 'descarcate' => 0, 'descarcate_id' => [], 'erori' => []];
        }

        $erori = [];

        // Se retin si declaratiile a caror recipisa tocmai a venit: din ele se
        // poate face pe loc un singur fisier de tiparit.
        $descarcate = [];

        $this->pregatesteStarilePublice($declaratii);

        foreach ($declaratii as $declaratie) {
            try {
                if ($this->verificaDeclaratie($declaratie, $this->mesajele($declaratie, $zile, $erori))) {
                    $descarcate[] = $declaratie->id;
                }
            } catch (\Exception $e) {
                $erori[] = $declaratie->index_recipisa . ': ' . $e->getMessage();
            }
        }

        return [
            'verificate' => $declaratii->count(),
            'descarcate' => count($descarcate),
            'descarcate_id' => $descarcate,
            'erori' => $erori,
        ];
    }

    /**
     * Aceeasi verificare, dar spusa pe masura ce se face.
     *
     * O sesiune cu cateva zeci de declaratii tine minute: pentru fiecare se
     * intreaba ANAF de starea ei, iar recipisa gasita se aduce. Cu un raspuns
     * obisnuit, omul vede o rotita si atat. Aici afla dupa fiecare declaratie a
     * cata e din cate si a cui e.
     *
     * @return \Generator randurile trimise filei, in ordinea lucrului
     */
    public function pasCuPas(int $zile = 60): \Generator
    {
        $this->arhiveazaRamase();

        $declaratii = AnafDeclaratie::asteaptaRecipisa()->get();

        yield ['tip' => 'inceput', 'total' => $declaratii->count()];

        if ($declaratii->isEmpty()) {
            yield ['tip' => 'gata', 'verificate' => 0, 'descarcate' => 0, 'descarcate_id' => [], 'erori' => []];

            return;
        }

        $erori = [];
        $descarcate = [];
        $facute = 0;

        // Starile publice se intreaba toate deodata, inainte de lucrul propriu-zis:
        // ele nu tin nici de certificat, nici de pauza ceruta de ANAF pentru SPV.
        $this->pregatesteStarilePublice($declaratii);

        foreach ($declaratii as $declaratie) {
            // Fiecare declaratie isi cere ragazul ei, socotit de la capat.
            ragaz(120);

            $adusa = false;

            try {
                $adusa = $this->verificaDeclaratie($declaratie, $this->mesajele($declaratie, $zile, $erori));

                if ($adusa) {
                    $descarcate[] = $declaratie->id;
                }
            } catch (\Exception $e) {
                $erori[] = $declaratie->index_recipisa . ': ' . $e->getMessage();
            }

            $facute++;

            yield [
                'tip' => 'pas',
                'facute' => $facute,
                'total' => $declaratii->count(),
                'adus' => $adusa,
                'ce' => trim($declaratie->tip . ' ' . $declaratie->cui),
            ];
        }

        yield [
            'tip' => 'gata',
            'verificate' => $declaratii->count(),
            'descarcate' => count($descarcate),
            'descarcate_id' => $descarcate,
            'erori' => $erori,
        ];
    }

    /**
     * [2026-11-25] Recipisele rămase doar pe server se duc în arhiva clientului.
     *
     * Când scrierea în arhivă nu izbutește — calculatorul cu tokenul închis,
     * drumul până la el aglomerat —, recipisa se păstrează pe server și
     * declarația se încheie. Până acum rămânea acolo pentru totdeauna: nimeni
     * nu mai încerca, iar omul n-o găsea în dosarul firmei (șapte D112 din
     * 20.11.2026) și o aducea cu mâna de la ANAF.
     *
     * La fiecare verificare de recipise se mai încearcă o dată pentru cele din
     * ultimele 90 de zile. La primul eșec se oprește: dacă arhiva nu răspunde
     * acum, nu răspunde nici pentru celelalte, și verificarea nu are de ce să
     * aștepte după ea.
     *
     * @return int câte au ajuns acum în arhivă
     */
    public function arhiveazaRamase(): int
    {
        if (!$this->arhiva || !$this->arhiva->activa()) {
            return 0;
        }

        $ramase = AnafDeclaratie::whereNotNull('cale_recipisa')
            ->whereNull('arhiva_recipisa')
            ->where('data_recipisa', '>=', now()->subDays(90))
            ->orderBy('id')
            ->limit(100)
            ->get();

        $duse = 0;

        foreach ($ramase as $declaratie) {
            if (!Storage::exists($declaratie->cale_recipisa)) {
                continue;
            }

            // Arhiva e pe calculatorul certificatului cu care s-a depus.
            if ($declaratie->certificat_id && $this->certificate) {
                $alLui = AnafCertificat::where('activ', true)->find($declaratie->certificat_id);

                if ($alLui) {
                    $this->certificate->foloseste($alLui);
                }
            }

            $nume = ArhivaService::numeDeclaratie($declaratie, 'recipisa', '.pdf');

            try {
                $cale = $this->arhiva->pune(
                    Storage::get($declaratie->cale_recipisa),
                    ArhivaService::dosarFirma($declaratie->den_firma, $declaratie->cui),
                    ArhivaService::curata($declaratie->tip) ?: 'Diverse',
                    $nume
                );
            } catch (\Exception $e) {
                Log::info('Recipisa ramasa pe server nu a ajuns nici acum in arhiva: ' . $e->getMessage(), [
                    'declaratie' => $declaratie->id,
                ]);

                break;
            }

            $peServer = $declaratie->cale_recipisa;

            // Ca la celelalte documente: odata ajunsa la client, copia de aici nu mai are rost.
            $declaratie->update($this->arhiva->stergeDePeServer()
                ? ['arhiva_recipisa' => $cale, 'cale_recipisa' => null]
                : ['arhiva_recipisa' => $cale]);

            if ($this->arhiva->stergeDePeServer()) {
                Storage::delete($peServer);
            }

            $this->arhiva->copiazaInToate($cale, $nume);
            $duse++;
        }

        if ($duse > 0) {
            Jurnal::scrie(
                'mesaj_arhivare',
                'A dus în arhivă ' . $duse . ' recipise rămase pe server de la o verificare dinainte'
            );
        }

        return $duse;
    }

    /**
     * Mesajele SPV printre care se cauta recipisa acestei declaratii.
     *
     * Lista se cere cu certificatul cu care a fost depusa declaratia: pe un
     * calculator cu doua tokene, recipisa vine pe drepturile certificatului
     * care a depus, iar lista celuilalt n-o cuprinde. Cat timp se intreba o
     * singura data, cu certificatul activ intamplator, jumatate din recipise
     * nu se gaseau niciodata.
     *
     * Se aduce o lista pe certificat, nu una pe declaratie: acelasi token
     * raspunde de obicei de multe firme, iar SPV cere pauza intre intrebari.
     */
    protected function mesajele(AnafDeclaratie $declaratie, int $zile, array &$erori): array
    {
        $cheie = $declaratie->certificat_id ?: 0;

        if (array_key_exists($cheie, $this->liste)) {
            return $this->liste[$cheie];
        }

        if ($cheie && $this->certificate) {
            $alLui = AnafCertificat::where('activ', true)->find($cheie);

            if ($alLui) {
                $this->certificate->foloseste($alLui);
            }
        }

        try {
            $lista = $this->spvClient->listaMesaje($zile);

            return $this->liste[$cheie] = isset($lista['mesaje']) && is_array($lista['mesaje'])
                ? $lista['mesaje']
                : [];
        } catch (SpvException $e) {
            // SPV indisponibil sau fara mesaje — se continua doar cu StareD112.
            $erori[] = 'SPV: ' . $e->getMessage();

            return $this->liste[$cheie] = [];
        }
    }

    public function verificaDeclaratie(AnafDeclaratie $declaratie, array $mesaje = []): bool
    {
        $this->intregeste($declaratie);

        $mesaj = $this->potrivesteMesaj($declaratie, $mesaje);

        if ($mesaj !== null) {
            return $this->preiaDinSpv($declaratie, $mesaj);
        }

        return $this->preiaStareaPublica($declaratie);
    }

    /**
     * Intregeste declaratiile ramase fara CUI sau fara certificat.
     *
     * PDF-urile din alte programe (mai ales D406/SAF-T) au intrat o vreme fara
     * CUI — analiza XML nu-l gasea — si fara certificat, ca veneau gata
     * semnate. Fara ele, recipisa nu se potrivea si firma aparea cu liniute.
     * Numele fisierului le poarta insa pe amandoua; aici se pun la locul lor,
     * inclusiv pentru randurile intrate inainte de indreptarea incarcarii.
     */
    protected function intregeste(AnafDeclaratie $declaratie): void
    {
        $deScris = [];

        if (!trim((string) $declaratie->cui) && $declaratie->nume_fisier) {
            $meta = app(DeclaratieXml::class)->completeazaDinNume([
                'tip' => $declaratie->tip,
                'cui' => null,
                'luna' => $declaratie->luna,
                'anul' => $declaratie->anul,
            ], $declaratie->nume_fisier);

            if (!empty($meta['cui'])) {
                $deScris['cui'] = $meta['cui'];
                $deScris['luna'] = $declaratie->luna ?: $meta['luna'];
                $deScris['anul'] = $declaratie->anul ?: $meta['anul'];
            }
        }

        $cui = $deScris['cui'] ?? $declaratie->cui;

        if ($cui && (!$declaratie->den_firma || !$declaratie->certificat_id)) {
            $societate = AnafSocietate::where('cif', $cui)->first();

            if ($societate) {
                $deScris['den_firma'] = $declaratie->den_firma ?: $societate->denumire;
                $deScris['certificat_id'] = $declaratie->certificat_id ?: $societate->certificat_id;
            }
        }

        if ($deScris !== []) {
            $declaratie->update(array_filter($deScris));
        }
    }

    /** Mesajul SPV de tip RECIPISA al carui text contine indicele de incarcare. */
    protected function potrivesteMesaj(AnafDeclaratie $declaratie, array $mesaje): ?array
    {
        if (!$declaratie->index_recipisa) {
            return null;
        }

        foreach ($mesaje as $mesaj) {
            $tip = strtoupper($mesaj['tip'] ?? '');
            $detalii = $mesaj['detalii'] ?? '';

            if ($tip === 'RECIPISA' && strpos($detalii, $declaratie->index_recipisa) !== false) {
                return $mesaj;
            }
        }

        return null;
    }

    protected function preiaDinSpv(AnafDeclaratie $declaratie, array $mesaj): bool
    {
        $inregistrat = $this->spvStorage->saveMessage($mesaj, $mesaj['cif'] ?? $declaratie->cui);

        /*
         * Recipisa merge de la ANAF drept in arhiva clientului — in dosarul SPV
         * al firmei si, pe deasupra, cu o copie langa declaratia la care
         * raspunde. Incoace vine doar textul din ea, atat cat sa se stie
         * verdictul ANAF.
         */
        $adus = $this->spvStorage->aduce($inregistrat, true, 'recipise');

        $stare = $adus['text'] !== null
            ? $this->verdictul($adus['text'], $declaratie->cui)
            : 'In prelucrare';

        $declaratie->update([
            'cale_recipisa' => $adus['pe_server'],
            'stare_declaratie' => mb_substr($stare, 0, 1000),
            'data_recipisa' => now(),
            'pas' => 'finalizat',
        ]);

        return true;
    }

    /**
     * Starea publica de pe StareD112 (fara certificat). Se cauta randul cu
     * indicele de incarcare in tabelul HTML returnat.
     */
    /**
     * Intreaba deodata starea publica a mai multor declaratii.
     *
     * StareD112 e o pagina publica, ceruta de pe serverul nostru: n-are nici
     * certificat, nici bridge, nici pauza ceruta de ANAF pentru SPV. Nimic nu
     * cere deci ca intrebarile sa stea la rand — iar pe rand ele adaugau o
     * secunda de fiecare declaratie fara recipisa.
     *
     * Ce se afla se tine minte pentru cererea de acum; declaratiile ale caror
     * pagini n-au venit trec mai departe pe drumul dinainte, una cate una.
     *
     * @param iterable<AnafDeclaratie> $declaratii
     */
    public function pregatesteStarilePublice(iterable $declaratii): void
    {
        $deIntrebat = [];

        foreach ($declaratii as $declaratie) {
            if ($declaratie->index_recipisa && !isset($this->paginiStare[$declaratie->id])) {
                $deIntrebat[] = $declaratie;
            }
        }

        if ($deIntrebat === []) {
            return;
        }

        $deodata = max(1, (int) ($this->config['stari_deodata'] ?? 8));

        foreach (array_chunk($deIntrebat, $deodata) as $lot) {
            $this->intreabaStareaLotului($lot);
        }
    }

    /**
     * Intreaba starea unui lot, trecand la gazda-sora daca prima nu raspunde.
     *
     * Gazda nu se cauta cu o cerere aparte: chiar raspunsul lotului o arata. Cat
     * timp niciun raspuns nu vine de la o gazda (legatura resetata, cerere
     * neajunsa), se incearca urmatoarea. Prima care intoarce o pagina ramane
     * aleasa pentru tot ce urmeaza — loturile urmatoare, paginile declaratiilor,
     * recipisa —, ca sa nu se mai bata drumul inchis.
     *
     * @param array<AnafDeclaratie> $lot
     */
    protected function intreabaStareaLotului(array $lot): void
    {
        // O gazda deja dovedita buna se foloseste de-a dreptul, fara a le reincerca.
        $gazde = $this->bazaStare !== null ? [$this->bazaStare] : $this->gazdeStare();

        foreach ($gazde as $gazda) {
            $raspunsuri = Http::pool(function (Pool $bazin) use ($lot, $gazda) {
                $cereri = [];

                foreach ($lot as $declaratie) {
                    $cereri[] = $bazin->as((string) $declaratie->id)
                        ->asForm()
                        ->timeout($this->config['timeout'])
                        ->post($gazda, [
                            'ghis' => 'N',
                            'id' => $declaratie->index_recipisa,
                            'cui' => $declaratie->cui,
                        ]);
                }

                return $cereri;
            });

            $aRaspuns = false;

            foreach ($lot as $declaratie) {
                $raspuns = $raspunsuri[(string) $declaratie->id] ?? null;

                /*
                 * Ce n-a venit nu se tine minte: declaratia va merge pe drumul
                 * dinainte, cu o intrebare a ei, si acolo pricina ajunge in
                 * jurnal ca pana acum.
                 */
                if ($raspuns instanceof Response && $this->aVenitCuBine($raspuns)) {
                    $this->paginiStare[$declaratie->id] = $raspuns->body();
                    $aRaspuns = true;
                }
            }

            if ($aRaspuns) {
                $this->bazaStare = $gazda;

                return;
            }
        }
    }

    /**
     * Raspunsul din lot chiar poarta o pagina?
     *
     * Cand legatura cu ANAF cade inainte de orice raspuns (expirare, legatura
     * refuzata), lotul intoarce un Response gol pe dinauntru, iar intrebat de
     * stare arunca „getStatusCode() on null" si oprea toata preluarea
     * recipiselor. Un asemenea raspuns e doar unul care n-a venit.
     */
    protected function aVenitCuBine(Response $raspuns): bool
    {
        try {
            return $raspuns->successful();
        } catch (\Throwable $e) {
            return false;
        }
    }

    protected function preiaStareaPublica(AnafDeclaratie $declaratie): bool
    {
        /*
         * Cand intrebarea nu ajunge la ANAF, omului i se spune „In prelucrare”:
         * e adevarul, fiindca nu se stie nimic altceva. Dar in jurnal trebuie sa
         * ramana pricina — altfel o declaratie care asteapta un raspuns arata
         * intocmai ca una despre care nu s-a putut afla nimic, si o adresa
         * mutata poate trece luni de zile neobservata.
         */
        $nuSAPutut = function (string $pricina) use ($declaratie) {
            Log::warning('Starea publica D112 nu s-a putut afla: ' . $pricina, [
                'declaratie' => $declaratie->id,
                'adresa' => $this->bazaStare(),
            ]);

            $declaratie->update(['stare_declaratie' => 'In prelucrare']);
        };

        // Pagina adusa in lotul dinainte nu se mai cere inca o data.
        $html = $this->paginiStare[$declaratie->id] ?? null;

        if ($html === null) {
            try {
                $raspuns = Http::asForm()
                    ->timeout($this->config['timeout'])
                    ->post($this->bazaStare(), [
                        'ghis' => 'N',
                        'id' => $declaratie->index_recipisa,
                        'cui' => $declaratie->cui,
                    ]);

                $html = $raspuns->body();
            } catch (\Exception $e) {
                $nuSAPutut($e->getMessage());

                return false;
            }

            /*
             * O adresa mutata nu arunca exceptie: intoarce o pagina de eroare,
             * care trece de aici mai departe si sfarseste tot in „In
             * prelucrare”. Asa a si trecut neobservata mutarea StareD112 pe
             * alta gazda.
             */
            if ($raspuns->failed()) {
                $nuSAPutut('ANAF a raspuns ' . $raspuns->status());

                return false;
            }
        }

        if (strpos($html, 'Fisierul depus nu este un document valid') !== false) {
            $declaratie->update(['stare_declaratie' => 'Fisierul depus nu este un document valid']);

            return false;
        }

        if (strpos($html, '<td>' . $declaratie->index_recipisa . '</td>') !== false) {
            $stare = mb_substr($this->stareaDinPagina($html, $declaratie->index_recipisa), 0, 1000);

            $declaratie->update(['stare_declaratie' => $stare]);

            return $this->preiaRecipisaPublica($declaratie, $html, $stare);
        }

        $declaratie->update(['stare_declaratie' => 'In prelucrare']);

        return false;
    }

    /**
     * [2026-11-10] Recipisa, de pe pagina publică, când SPV nu o are.
     *
     * Cine depune pentru o firmă la care nu e împuternicit în SPV nu primește
     * niciodată mesajul RECIPISA: SPV-ul lui nu vede firma aceea. Declarația
     * rămânea astfel fără recipisă, deși ANAF o dă oricui știe indicele de
     * încărcare — rândul declarației din StareD112 are legătura „recipisa"
     * (ObtineRecipisa?numefisier=<index>.pdf), fără certificat și fără SPV.
     *
     * Se ia numai după ce ANAF a terminat prelucrarea. Recipisa merge în arhiva
     * clientului, lângă declarație, ca aceea venită din SPV; fără arhivă,
     * rămâne pe server. Verdictul se citește din ea, ca la SPV.
     */
    protected function preiaRecipisaPublica(AnafDeclaratie $declaratie, string $html, string $stare): bool
    {
        if (in_array(self::clasifica($stare), ['in_asteptare', 'in_prelucrare'], true)) {
            return false;
        }

        if ($declaratie->cale_recipisa || $declaratie->arhiva_recipisa) {
            return false;
        }

        $legatura = $this->legaturaRecipisei($html, (string) $declaratie->index_recipisa);

        if ($legatura === null) {
            return false;
        }

        try {
            $raspuns = Http::timeout($this->config['timeout'])->get($legatura);
        } catch (\Exception $e) {
            Log::warning('Recipisa publica nu s-a putut descarca: ' . $e->getMessage(), ['declaratie' => $declaratie->id]);

            return false;
        }

        $continut = $raspuns->body();

        if ($raspuns->failed() || strncmp($continut, '%PDF', 4) !== 0) {
            Log::warning('Recipisa publica nu e un PDF', [
                'declaratie' => $declaratie->id,
                'stare_http' => $raspuns->status(),
            ]);

            return false;
        }

        $nume = ArhivaService::numeDeclaratie($declaratie, 'recipisa', '.pdf');
        $campuri = [];

        if ($this->arhiva && $this->arhiva->activa()) {
            try {
                $cale = $this->arhiva->pune(
                    $continut,
                    ArhivaService::dosarFirma($declaratie->den_firma, $declaratie->cui),
                    ArhivaService::curata($declaratie->tip) ?: 'Diverse',
                    $nume
                );

                $campuri['arhiva_recipisa'] = $cale;
                $this->arhiva->copiazaInToate($cale, $nume);
            } catch (\Exception $e) {
                Jurnal::esec(
                    'mesaj_arhivare',
                    'Recipisa ' . $declaratie->tip . ' pentru ' . $declaratie->cui
                        . ' nu a putut fi pusă în arhivă: ' . $e->getMessage(),
                    [],
                    $declaratie->cui
                );
            }
        }

        // Fara arhiva la client — ori cu ea neizbutita — recipisa ramane aici.
        if (!isset($campuri['arhiva_recipisa'])) {
            $cale = ($this->config['storage_path'] ?? 'declaratii') . '/recipise/'
                . preg_replace('/\D/', '', (string) $declaratie->index_recipisa) . '.pdf';
            Storage::put($cale, $continut);
            $campuri['cale_recipisa'] = $cale;
        }

        // Verdictul din recipisa, ca la SPV; necitita, ramane starea din pagina.
        try {
            $text = TextPdf::dinContinut($continut);
            $verdict = trim($text) !== '' ? $this->verdictul($text, (string) $declaratie->cui) : $stare;
        } catch (\Exception $e) {
            $verdict = $stare;
        }

        $declaratie->update($campuri + [
            'stare_declaratie' => mb_substr($verdict, 0, 1000),
            'data_recipisa' => now(),
            'pas' => 'finalizat',
        ]);

        return true;
    }

    /**
     * Gazda StareD112 catre care se intreaba acum.
     *
     * Se incearca gazdele din `gazde_stare` in ordine si se alege prima care
     * raspunde. In decembrie 2026 „stare.anaf.ro” primea legatura si o reseta
     * indata, iar recipisele firmelor neinrolate in SPV ramaneau neaduse;
     * „epatrim.anaf.ro” raspundea. Alegerea se tine minte cat tine cererea, asa
     * ca gazda se cauta o singura data, nu la fiecare declaratie. Cand niciuna
     * nu raspunde, ramane prima: cererea merge pe drumul dinainte si pricina
     * ajunge in jurnal ca pana acum.
     */
    protected function bazaStare(): string
    {
        if ($this->bazaStare !== null) {
            return $this->bazaStare;
        }

        $gazde = $this->gazdeStare();

        foreach ($gazde as $gazda) {
            if ($this->gazdaRaspunde($gazda)) {
                return $this->bazaStare = $gazda;
            }
        }

        return $this->bazaStare = (string) ($gazde[0] ?? '');
    }

    /** Gazdele StareD112 de incercat, in ordinea preferintei. */
    protected function gazdeStare(): array
    {
        $gazde = $this->config['gazde_stare'] ?? [];

        if (is_string($gazde)) {
            $gazde = array_map('trim', explode(',', $gazde));
        }

        $gazde = array_values(array_filter((array) $gazde));

        // Fara lista in config (unele teste dau doar „url_stare”), merge adresa unica.
        if ($gazde === [] && !empty($this->config['url_stare'])) {
            $gazde = [(string) $this->config['url_stare']];
        }

        return $gazde;
    }

    /**
     * Gazda chiar raspunde? Un GET scurt pe formular: o legatura resetata sau
     * neajunsa arunca (gazda cazuta), o pagina de eroare da peste 400 (gazda
     * mutata). Doar un raspuns sub 400 o socoteste buna.
     */
    protected function gazdaRaspunde(string $url): bool
    {
        try {
            return Http::timeout(min(15, (int) ($this->config['timeout'] ?? 15)))
                ->get($url)
                ->status() < 400;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** Adresa întreagă a recipisei, din rândul indicelui de pe StareD112. */
    protected function legaturaRecipisei(string $html, string $index): ?string
    {
        if ($index === '') {
            return null;
        }

        preg_match_all('#<tr[^>]*>(.*?)</tr>#si', $html, $randuri);

        foreach ($randuri[1] as $rand) {
            if (strpos($rand, '>' . $index . '<') === false) {
                continue;
            }

            if (!preg_match('#href="([^"]*ObtineRecipisa[^"]*)"#i', $rand, $m)) {
                return null;
            }

            $legatura = html_entity_decode($m[1], ENT_QUOTES, 'UTF-8');

            if (preg_match('#^https?://#i', $legatura)) {
                return $legatura;
            }

            $baza = parse_url($this->bazaStare());

            return ($baza['scheme'] ?? 'https') . '://' . ($baza['host'] ?? 'stare.anaf.ro') . '/' . ltrim($legatura, '/');
        }

        return null;
    }

    /**
     * Starea declaratiei, scoasa din randul ei din pagina StareD112.
     *
     * Pagina insira toate depunerile din ultimele luni; inainte se pastra tot
     * textul ei, cu antetul ministerului si cu entitatile HTML nedecodate —
     * "Ministerul Finan&#355;elor... IndexTip documentStare..." — iar starea
     * adevarata, "Documentul este valid", se ineca in el. Se ia doar randul
     * indicelui cautat: tipul, starea si numarul de inregistrare.
     */
    protected function stareaDinPagina(string $html, string $index): string
    {
        preg_match_all('#<tr[^>]*>(.*?)</tr>#si', $html, $randuri);

        foreach ($randuri[1] as $rand) {
            if (strpos($rand, '>' . $index . '<') === false) {
                continue;
            }

            preg_match_all('#<td[^>]*>(.*?)</td>#si', $rand, $celule);

            $curate = [];

            foreach ($celule[1] as $celula) {
                $text = trim(preg_replace(
                    '/\s+/u',
                    ' ',
                    html_entity_decode(strip_tags($celula), ENT_QUOTES | ENT_HTML401, 'UTF-8')
                ));

                // Fara indicele cautat (e deja pe declaratie) si fara textul
                // legaturii "recipisa" — raman tipul, starea si inregistrarea.
                if ($text === '' || $text === $index || strcasecmp($text, 'recipisa') === 0) {
                    continue;
                }

                $curate[] = $text;
            }

            if ($curate !== []) {
                return implode(' ', $curate);
            }
        }

        // Randul nu s-a lasat citit: macar tot textul, dar decodat si curat.
        return trim(preg_replace(
            '/\s+/u',
            ' ',
            html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML401, 'UTF-8')
        )) ?: 'In prelucrare';
    }

    /**
     * Verdictul ANAF din recipisa: textul de dupa prima aparitie a CUI-ului.
     *
     * Lucreaza pe textul documentului, nu pe fisierul lui: recipisa e citita pe
     * calculatorul clientului, acolo unde ramane, iar incoace vine doar ce scrie
     * in ea.
     */
    public function verdictul(string $text, string $cui): string
    {
        $pozitie = strpos($text, $cui);

        if ($pozitie === false) {
            return trim(preg_replace('/\s+/', ' ', $text)) ?: 'In prelucrare';
        }

        $verdict = substr($text, $pozitie + strlen($cui));

        return trim(preg_replace('/\s+/', ' ', $verdict)) ?: 'In prelucrare';
    }

    /** Clasificarea verdictului, ca in aplicatia desktop. */
    public static function clasifica(?string $stare): string
    {
        if ($stare === null || trim($stare) === '') {
            return 'in_asteptare';
        }

        if (stripos($stare, 'In prelucrare') !== false) {
            return 'in_prelucrare';
        }

        if (stripos($stare, 'are erori de validare') !== false) {
            return 'invalid';
        }

        if (mb_stripos($stare, 'ATENȚIONĂRI') !== false || stripos($stare, 'ATENTIONARI') !== false) {
            return 'valid_cu_atentionari';
        }

        if (stripos($stare, 'Documentul este valid') !== false
            || (stripos($stare, 'Nu exist') !== false && stripos($stare, 'erori de validare') !== false)) {
            return 'valid';
        }

        return 'necunoscut';
    }
}
