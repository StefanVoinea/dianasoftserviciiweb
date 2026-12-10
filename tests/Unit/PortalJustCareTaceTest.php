<?php

namespace Tests\Unit;

use App\Models\PortalJustDosar;
use App\Models\PortalJustModificare;
use App\Models\PortalJustMonitorizare;
use App\Services\Just\MonitorizarePortalJust;
use App\Services\Just\PortalJustClient;
use App\Services\Just\PortalJustFaraRaspunsException;
use App\Support\ContextCompanie;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * [2026-12-08] Portal Just care nu răspunde nu strică verificarea din oră în oră.
 *
 * Pe 07.12.2026, la 22:01, o căutare a așteptat 90 de secunde fără niciun
 * răspuns. Expirarea a ieșit ca excepție de rețea, pe care comanda nu o
 * prindea: s-a oprit la jumătate, înștiințările n-au mai plecat, iar pe email
 * a sosit o alarmă care trimitea la calculatorul clientului.
 */
class PortalJustCareTaceTest extends TestCase
{
    protected const COMPANIE = 993;

    /** Câte cereri au plecat spre portal: cea care expiră nu apare în evidența Http::fake. */
    protected $cereri = 0;

    protected function tearDown(): void
    {
        $monitorizari = PortalJustMonitorizare::query()->toateCompaniile()
            ->where('company_id', self::COMPANIE)->pluck('id');

        PortalJustModificare::query()->toateCompaniile()->whereIn('monitorizare_id', $monitorizari)->delete();
        PortalJustDosar::query()->toateCompaniile()->whereIn('monitorizare_id', $monitorizari)->delete();
        PortalJustMonitorizare::query()->toateCompaniile()->whereIn('id', $monitorizari)->delete();

        ContextCompanie::elibereaza();

        parent::tearDown();
    }

    protected function portalulTace(): void
    {
        $this->cereri = 0;

        Http::fake(function () {
            $this->cereri++;

            throw new ConnectionException('cURL error 28: Operation timed out after 90002 milliseconds with 0 bytes received');
        });
    }

    protected function monitorizare(string $dosar): PortalJustMonitorizare
    {
        return ContextCompanie::pentru(self::COMPANIE, function () use ($dosar) {
            return PortalJustMonitorizare::create([
                'company_id' => self::COMPANIE,
                'user_id' => 8802,
                'tip' => PortalJustMonitorizare::TIP_DOSAR,
                'valoare' => $dosar,
                'email' => 'avocat@exemplu.ro',
                'activ' => true,
                'ultima_verificare' => now()->subHour(),
            ]);
        });
    }

    public function test_expirarea_cererii_iese_ca_eroare_de_portal(): void
    {
        $this->portalulTace();

        $this->expectException(PortalJustFaraRaspunsException::class);
        $this->expectExceptionMessage('Portal Just nu a răspuns');

        (new PortalJustClient())->cautaDosare(['numar_dosar' => '1234/3/2024']);
    }

    public function test_comanda_se_incheie_curat_si_nu_mai_intreaba_restul_dosarelor(): void
    {
        Mail::fake();
        $this->portalulTace();

        $this->monitorizare('1234/3/2024');
        $this->monitorizare('5678/3/2024');

        $cod = Artisan::call('portaljust:monitorizeaza');

        $this->assertSame(0, $cod);
        // O singura asteptare in toata rularea, nu cate una pentru fiecare dosar urmarit.
        $this->assertSame(1, $this->cereri);
    }

    /** Omul vede în listă de ce dosarul n-a fost verificat. */
    public function test_motivul_ramane_scris_la_dosarul_urmarit(): void
    {
        $this->portalulTace();

        $monitorizare = $this->monitorizare('1234/3/2024');

        ContextCompanie::pentru(self::COMPANIE, function () use ($monitorizare) {
            try {
                app(MonitorizarePortalJust::class)->verifica($monitorizare);
                $this->fail('Verificarea ar fi trebuit sa esueze.');
            } catch (PortalJustFaraRaspunsException $e) {
                // asteptat
            }
        });

        $this->assertStringContainsString('nu a răspuns', $monitorizare->fresh()->ultima_eroare);
    }

    public function test_instiintarile_deja_gasite_pleaca_si_cand_portalul_tace(): void
    {
        Mail::fake();
        $this->portalulTace();

        $monitorizare = $this->monitorizare('1234/3/2024');

        ContextCompanie::pentru(self::COMPANIE, function () use ($monitorizare) {
            PortalJustModificare::create([
                'company_id' => self::COMPANIE,
                'monitorizare_id' => $monitorizare->id,
                'dosar_numar' => '1234/3/2024',
                'institutie' => 'Curtea de Apel BUCURESTI',
                'tip' => 'termen_nou',
                'descriere' => 'Termen nou: 10.02.2027, ora 09:00',
            ]);
        });

        Artisan::call('portaljust:monitorizeaza');

        $ramase = PortalJustModificare::query()->toateCompaniile()
            ->where('monitorizare_id', $monitorizare->id)
            ->whereNull('notificat_la')
            ->count();

        $this->assertSame(0, $ramase);
    }
}
