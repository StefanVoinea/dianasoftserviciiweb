<?php

namespace Tests\Unit;

use App\Models\Company;
use App\Models\EtransportDeclaratie;
use App\Models\EtransportGestiune;
use App\Services\Anaf\Etransport\Import\ImportArhiva;
use App\Support\ContextCompanie;
use Tests\TestCase;

/**
 * [2026-12-04] Transferul de marfă între două magazine ale clientului.
 *
 * Furnizorul a trimis pentru prima oară o arhivă „TDNSH": marfă mutată din
 * magazinul din Craiova în cel din Oradea. Înăuntru sunt T05 (recapitulația pe
 * coduri vamale, fără țara de origine) și D04 (detaliul, cu cele două
 * magazine) — niciunul cunoscut, așa că importul se oprea cu „Nu s-a găsit
 * nimic de citit". Marfa nu trece frontiera: iese o singură ciornă de
 * transport național, cu scopul „Transfer între gestiuni".
 */
class EtransportTransferIntreMagazineTest extends TestCase
{
    protected $client;

    protected function setUp(): void
    {
        parent::setUp();

        $this->client = Company::create(['denumire' => 'PROBA TRANSFER SRL', 'cui' => '15196216']);
        ContextCompanie::fixeaza($this->client->id);
    }

    protected function tearDown(): void
    {
        EtransportDeclaratie::query()->toateCompaniile()->where('company_id', $this->client->id)->delete();
        EtransportGestiune::query()->toateCompaniile()->where('company_id', $this->client->id)->delete();
        ContextCompanie::elibereaza();
        $this->client->delete();

        parent::tearDown();
    }

    protected function t05(): string
    {
        return implode("\r\n", [
            '     Sender.............: TEDDY S.P.A.',
            '                          VIA CORIANO, 58',
            '                          47924      RIMINI                              RN',
            '                          Italy',
            '     Receiver...........: S.C. EMPORIO COM SRL',
            '                          905501     CONSTANTA',
            '                          Romania',
            '     Doc number.........:  0150446 of 04.12.2026',
            '     _________ Taric_______________________________________________________________________________________________     Net_weight     Gross_weig     Quantity__     Val.     Price__________',
            '     39262000  Indumenti e accessori di abbigliamento, ottenuti con fogli di materie plastiche, incl. i guanti               1,870          2,056             22     EUR                38,78',
            '     61046200  Pantaloni,tute con bretelle,pantaloni che scendono sino al ginocchio incluso e shorts di cotone per          76,295         83,890            225     EUR             1.107,34',
            '     61091000  Magliette,T-shirt e camiciole, a maglia, di cotone                                                           45,919         50,490            415     EUR             1.000,98',
            '                                                                                                                    -------------- --------------     ----------               --------------',
            '                                       Total...................:                                                           124,084        136,436            662     EUR             2.147,10',
            '     Packaging_____________________ Packages__',
            '     Boxes                                    40',
            '     Total gross weight.:    Kg              136,436',
            '     Taric__________ Document___ Date______',
            '     39262000        0150446     04.12.2026',
            '     61046200        0150446     04.12.2026',
            '     61091000        0150446     04.12.2026',
            '',
        ]);
    }

    protected function d04(): string
    {
        return implode("\r\n", [
            '    Document detail                                                                          SCAN261C2',
            '    Type .......:         01 TDN SH TRANSFER FROM SHOP                  Num.Documento Mitten  023\033     0150446  04.12.2026       Unit ........:   RIMINITRN',
            '    Number ......:            150446    Dt   4/12/2026                  Year ........:  2026                                        Operator ......: QPGMR',
            '    Supplier.....:  0029818 036                                         Currency ......: EUR',
            '    NEG0002450      S.C. EMPORIO COM SRL                                Payment .......: RDY As per affiliation contract            Agent .........:',
            '                    ELECTROPUTERE MALL SHOPPING MALL, CALEA             Date comp......: 04.12.2026      1/01/0001                  Shop assistant.:',
            '                    200000     CRAIOVA     RO                                                            1/01/0001                  Trans. charges:',
            '                                                                                                         1/01/0001                  Packing charges:',
            '    Consignee....:  0029818 034                                                                          1/01/0001                  Various charges:',
            '    NEG0002313      S.C. EMPORIO COM SRL                                Heading disc.1.:        36,36-',
            '                    STR.REPUBLICII NR.3-5,JUD.ORADEA                    Heading disc.2.:                                            Listino vendita: ZZ 450',
            '                    410001     ORADEA     RO                                                                                        Valuta listino.: ROL',
            '  Barcode      Item          Third party ite  Description                      Color           Tg.    Quantity   Unit price    Total price',
            '  100074417263 SAB0066897001                 Pants Cotton                 1   S105 Black      XS    NR        6          4,64         27,84',
            '',
        ]);
    }

    protected function arhiva(): string
    {
        $cale = tempnam(sys_get_temp_dir(), 'tdn');

        $arhiva = new \ZipArchive();
        $arhiva->open($cale, \ZipArchive::OVERWRITE);
        $arhiva->addFromString('T05_2_NEG0002450_2026_023_033_TDNSH.TXT', $this->t05());
        $arhiva->addFromString('D04_2_NEG0002450_2026_023_033_TDNSH.TXT', $this->d04());
        $arhiva->close();

        return $cale;
    }

    public function test_din_arhiva_de_transfer_iese_o_ciorna_de_transport_national(): void
    {
        EtransportGestiune::create(['cod_furnizor' => 'NEG0002450', 'denumire' => '2450 Electroputere Craiova']);
        EtransportGestiune::create(['cod_furnizor' => 'NEG0002313', 'denumire' => '654 Oradea']);

        // Oradea a mai primit marfa: adresa primita de ANAF e mai buna decat cea taiata din fisier.
        EtransportDeclaratie::create([
            'stare' => 'validata', 'tip_operatiune' => 10, 'referinta_interna' => 'Factura 10053419',
            'loc_start' => ['tip' => 'ptf', 'cod_ptf' => 38],
            'loc_final' => ['tip' => 'adresa', 'cod_judet' => 5, 'localitate' => 'ORADEA', 'strada' => 'REPUBLICII',
                'numar' => '3-5', 'magazin_cod' => 'NEG0002313', 'magazin_denumire' => '654 Oradea'],
        ]);

        $cale = $this->arhiva();
        $rezultat = (new ImportArhiva())->importa($cale, '15196216');
        @unlink($cale);

        $this->assertCount(1, $rezultat['ciorne']);
        $this->assertSame([], $rezultat['avertismente']);
        $this->assertSame([], $rezultat['gestiuni_noi']);

        $ciorna = EtransportDeclaratie::find($rezultat['ciorne'][0]['id']);

        $this->assertSame('Transfer 0150446', $ciorna->referinta_interna);
        $this->assertSame(30, $ciorna->tip_operatiune);

        // Marfa ramane a clientului: el e partenerul, nu furnizorul din antetul T05.
        $this->assertSame('RO', $ciorna->partener_tara);
        $this->assertSame('15196216', $ciorna->partener_cod);
        $this->assertSame('PROBA TRANSFER SRL', $ciorna->partener_denumire);

        // Aviz de insotire, nu factura.
        $this->assertSame(30, $ciorna->documente[0]['tip']);
        $this->assertSame('0150446', $ciorna->documente[0]['numar']);
        $this->assertSame('2026-12-04', $ciorna->documente[0]['data']);

        // De la magazinul care trimite la cel care primeste.
        $this->assertSame('NEG0002450', $ciorna->loc_start['magazin_cod']);
        $this->assertSame('2450 Electroputere Craiova', $ciorna->loc_start['magazin_denumire']);
        $this->assertSame('CRAIOVA', $ciorna->loc_start['localitate']);
        $this->assertSame(16, $ciorna->loc_start['cod_judet']);
        $this->assertSame('ELECTROPUTERE MALL SHOPPING MALL, CALEA', $ciorna->loc_start['strada']);

        $this->assertSame('NEG0002313', $ciorna->loc_final['magazin_cod']);
        $this->assertSame('654 Oradea', $ciorna->loc_final['magazin_denumire']);
        $this->assertSame('REPUBLICII', $ciorna->loc_final['strada']);
        $this->assertSame('3-5', $ciorna->loc_final['numar']);

        // Liniile din T05; tabelul de la coada, cu aceleasi coduri, nu le dubleaza.
        $this->assertCount(3, $ciorna->linii);
        $this->assertSame(['39262000', '61046200', '61091000'], array_column($ciorna->linii, 'cod_tarifar'));
        $this->assertEquals(662, array_sum(array_column($ciorna->linii, 'cantitate')));
        $this->assertEqualsWithDelta(2147.10, array_sum(array_column($ciorna->linii, 'valoare')), 0.001);
        $this->assertEqualsWithDelta(136.436, array_sum(array_column($ciorna->linii, 'greutate_bruta')), 0.001);

        foreach ($ciorna->linii as $linie) {
            $this->assertSame(704, $linie['scop_operatiune']);
        }
    }

    public function test_transferul_adus_a_doua_oara_nu_se_dubleaza(): void
    {
        $cale = $this->arhiva();

        (new ImportArhiva())->importa($cale, '15196216');
        $aDoua = (new ImportArhiva())->importa($cale, '15196216');

        @unlink($cale);

        $this->assertSame([], $aDoua['ciorne']);
        $this->assertStringContainsString('era deja adus', $aDoua['avertismente'][0]);
        $this->assertSame(1, EtransportDeclaratie::where('referinta_interna', 'Transfer 0150446')->count());
    }

    /** Lăsate de-a dreptul în dosar, sub alt nume, fișierele se recunosc după conținut. */
    public function test_fisierele_de_transfer_se_recunosc_si_dupa_continut(): void
    {
        $recapitulatie = tempnam(sys_get_temp_dir(), 'tdn');
        $detaliu = tempnam(sys_get_temp_dir(), 'tdn');
        file_put_contents($recapitulatie, $this->t05());
        file_put_contents($detaliu, $this->d04());

        $rezultat = (new ImportArhiva())->importaFisiere([
            ['nume' => 'recapitulatie.txt', 'cale' => $recapitulatie],
            ['nume' => 'detaliu.txt', 'cale' => $detaliu],
        ], '15196216');

        @unlink($recapitulatie);
        @unlink($detaliu);

        $this->assertCount(1, $rezultat['ciorne']);
        $this->assertSame('Transfer 0150446', $rezultat['ciorne'][0]['factura']);
    }
}
