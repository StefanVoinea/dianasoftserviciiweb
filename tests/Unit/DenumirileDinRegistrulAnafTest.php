<?php

namespace Tests\Unit;

use App\Models\AnafSocietate;
use App\Services\Anaf\DateFirma;
use App\Services\Anaf\Spv\SocietatiService;
use App\Support\ContextCompanie;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * [2026-12-11] Numele firmelor se iau dintr-o dată, din serviciul public ANAF.
 *
 * Un contabil cu 1.285 de entități în certificat a apăsat „Solicită datele
 * lipsă din SPV". După cinci ore aveau nume 46 de firme: numele venea numai din
 * documentul de identificare, cerut și descărcat prin token, firmă cu firmă.
 * Restul stăteau în listă doar cu codul.
 *
 * Serviciul public răspunde fără certificat, pentru o sută de coduri deodată.
 */
class DenumirileDinRegistrulAnafTest extends TestCase
{
    protected const COMPANIE = 994;

    protected function setUp(): void
    {
        parent::setUp();

        ContextCompanie::fixeaza(self::COMPANIE);

        // Fara pauza intre transe, ca proba sa nu stea degeaba.
        $this->app->bind(DateFirma::class, function () {
            return new DateFirma(15, 0);
        });
    }

    protected function tearDown(): void
    {
        AnafSocietate::query()->where('company_id', self::COMPANIE)->delete();
        ContextCompanie::elibereaza();

        parent::tearDown();
    }

    protected function societate(string $cif, array $peste = []): AnafSocietate
    {
        return AnafSocietate::create(array_merge([
            'company_id' => self::COMPANIE,
            'cif' => $cif,
            'tip' => 'pj',
            'activ' => true,
        ], $peste));
    }

    /** ANAF raspunde cu numele fiecarui cod intrebat, in afara de cele date ca necunoscute. */
    protected function anafRaspunde(array $necunoscute = []): void
    {
        Http::fake(function ($cerere) use ($necunoscute) {
            $gasite = [];

            foreach ($cerere->data() as $intrebat) {
                if (in_array((string) $intrebat['cui'], $necunoscute, true)) {
                    continue;
                }

                $gasite[] = ['date_generale' => [
                    'cui' => $intrebat['cui'],
                    'denumire' => 'FIRMA  ' . $intrebat['cui'] . ' S.R.L.',
                ]];
            }

            return Http::response(['found' => $gasite, 'notFound' => []], 200);
        });
    }

    public function test_o_suta_de_coduri_pleaca_intr_o_singura_cerere(): void
    {
        $this->anafRaspunde();

        $coduri = array_map('strval', range(40000001, 40000250));
        $denumiri = (new DateFirma(15, 0))->denumiri($coduri);

        // 250 de firme: trei cereri, nu 250.
        Http::assertSentCount(3);
        $this->assertCount(250, $denumiri);
        // Spatiile de prisos se strang; majusculele ANAF raman.
        $this->assertSame('FIRMA 40000001 S.R.L.', $denumiri['40000001']);
    }

    public function test_cnp_urile_si_codurile_necunoscute_raman_pe_dinafara(): void
    {
        $this->anafRaspunde(['40000002']);

        $denumiri = (new DateFirma(15, 0))->denumiri(['40000001', '40000002', '1811210134148', 'RO40000003']);

        // PHP preface in numere cheile care arata a numar; se compara ca text.
        $this->assertSame(['40000001', 'RO40000003'], array_map('strval', array_keys($denumiri)));

        Http::assertSent(function ($cerere) {
            // CNP-ul nu se trimite serviciului de firme.
            return count($cerere->data()) === 3;
        });
    }

    public function test_serviciul_care_tace_nu_strica_nimic(): void
    {
        Http::fake(['*' => Http::response('', 503)]);

        $this->assertSame([], (new DateFirma(15, 0))->denumiri(['40000001']));
    }

    public function test_firmele_fara_nume_il_primesc_iar_celelalte_raman_cum_erau(): void
    {
        $this->anafRaspunde();

        $faraNume = $this->societate('40000011');
        $cuNume = $this->societate('40000012', ['denumire' => 'Scrisă De Om SRL', 'denumire_sursa' => 'manual']);
        $persoana = $this->societate('1811210134148', ['tip' => 'pf']);
        $scoasa = $this->societate('40000013', ['scos_din_uz' => true]);

        $rezultat = $this->app->make(SocietatiService::class)->denumiriDinRegistru();

        $this->assertSame(['intrebate' => 1, 'aflate' => 1], $rezultat);

        $faraNume->refresh();
        $this->assertSame('FIRMA 40000011 S.R.L.', $faraNume->denumire);
        $this->assertSame('registru', $faraNume->denumire_sursa);

        $this->assertSame('Scrisă De Om SRL', $cuNume->fresh()->denumire);
        $this->assertNull($persoana->fresh()->denumire);
        $this->assertNull($scoasa->fresh()->denumire);
    }

    /** Documentul cerut anume pentru firmă știe mai bine; vectorul, nu. */
    public function test_documentul_de_identificare_trece_peste_numele_din_registru(): void
    {
        $societate = $this->societate('40000021', ['denumire' => 'FIRMA 40000021 S.R.L.', 'denumire_sursa' => 'registru']);

        $this->assertFalse($societate->seteazaDenumire('SRL', 'vector'));
        $this->assertSame('FIRMA 40000021 S.R.L.', $societate->fresh()->denumire);

        $this->assertTrue($societate->seteazaDenumire('FIRMA 40000021 SRL', 'date_identificare'));
        $this->assertSame('date_identificare', $societate->fresh()->denumire_sursa);
    }

    public function test_cand_toate_au_nume_nu_se_intreaba_nimic(): void
    {
        Http::fake();

        $this->societate('40000031', ['denumire' => 'Are Nume SRL', 'denumire_sursa' => 'vector']);

        $rezultat = $this->app->make(SocietatiService::class)->denumiriDinRegistru();

        $this->assertSame(['intrebate' => 0, 'aflate' => 0], $rezultat);
        Http::assertNothingSent();
    }
}
