<?php

namespace Tests\Unit;

use App\Models\AnafCertificat;
use App\Models\CertificatUtilizator;
use App\Models\Company;
use App\Models\User;
use App\Services\Anaf\Spv\CertificatService;
use App\Support\ContextCompanie;
use App\Support\ContextUtilizator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Tokenul reinnoit merge de indata ce a fost inrolat.
 *
 * La reinnoire, vechiul certificat expira, iar cel nou e inrolat cu alta
 * amprenta, dar nu si marcat implicit. Alegand mereu certificatul implicit,
 * aplicatia trimitea bridge-ului amprenta tokenului vechi — cel care nu mai e
 * conectat —, iar programul local raspundea „Certificatul cu amprenta ... nu
 * este disponibil (tokenul nu este conectat)", desi tokenul cel nou era chiar
 * acolo. Se alege de aceea certificatul inca valabil inaintea celui expirat.
 */
class CertificatulReinnoitTest extends TestCase
{
    protected $client;
    protected $om;
    protected $vechi;
    protected $nou;

    protected function setUp(): void
    {
        parent::setUp();

        $this->client = Company::create(['denumire' => 'CABINET REINNOIT SRL', 'cui' => '99000777']);

        $this->om = User::create([
            'name' => 'Contabil Reinnoit',
            'email' => 'contabil.reinnoit@example.com',
            'password' => Hash::make('parola-de-proba'),
            'user_type' => 'user',
            'blocat' => 'Nu',
        ]);

        $this->client->users()->attach($this->om->id, [
            'administrator' => false,
            'poate_semna' => false,
            'poate_depune' => false,
        ]);

        ContextCompanie::fixeaza($this->client->id);

        // Vechiul token: implicit, dar expirat de cateva zile.
        $this->vechi = $this->certificat('D091AD7C0E26A34CCEBB19BF96D2EC70AC7799DA', [
            'implicit' => true,
            'valabil_de_la' => now()->subYears(2),
            'valabil_pana_la' => now()->subDays(3),
        ]);

        // Tokenul reinnoit: inca valabil, dar nu e marcat implicit.
        $this->nou = $this->certificat('48C580D09CD21372F6C7F917A59969B2F9F0B44F', [
            'implicit' => false,
            'valabil_de_la' => now()->subDays(6),
            'valabil_pana_la' => now()->addYears(3),
        ]);
    }

    protected function tearDown(): void
    {
        CertificatUtilizator::query()->toateCompaniile()->where('company_id', $this->client->id)->delete();
        AnafCertificat::query()->toateCompaniile()->where('company_id', $this->client->id)->delete();
        $this->client->users()->detach();
        $this->om->delete();
        $this->client->delete();

        Auth::forgetGuards();
        ContextCompanie::elibereaza();

        parent::tearDown();
    }

    protected function certificat(string $amprenta, array $peste): AnafCertificat
    {
        return AnafCertificat::create(array_merge([
            'company_id' => $this->client->id,
            'thumbprint' => $amprenta,
            'cn' => 'Contabil Reinnoit',
            'activ' => true,
            'mod_legatura' => 'tunel',
        ], $peste));
    }

    protected function atribuie(AnafCertificat $certificat): void
    {
        CertificatUtilizator::create([
            'company_id' => $this->client->id,
            'certificat_id' => $certificat->id,
            'user_id' => $this->om->id,
            'email' => $this->om->email,
            'nume' => $this->om->name,
            'activ' => true,
        ]);
    }

    /** Omul are amandoua certificatele; se alege cel inca valabil. */
    public function test_utilizatorul_primeste_certificatul_valabil_nu_pe_cel_expirat(): void
    {
        $this->atribuie($this->vechi);
        $this->atribuie($this->nou);

        Auth::guard('api')->setUser($this->om);

        $ales = $this->app->make(CertificatService::class)->activ();

        $this->assertSame($this->nou->id, optional($ales)->id, 'tokenul reinnoit, nu cel expirat');
        $this->assertSame($this->nou->thumbprint, $this->app->make(CertificatService::class)->bridge()['thumbprint']);
    }

    /** Sarcina fara om (folder urmarit, depunere automata) alege tot cel valabil. */
    public function test_fara_utilizator_se_alege_tot_certificatul_valabil(): void
    {
        $ales = $this->app->make(CertificatService::class)->activ();

        $this->assertSame($this->nou->id, optional($ales)->id);
    }

    /** Cat timp certificatul implicit e valabil, el ramane cel ales. */
    public function test_implicitul_valabil_ramane_cel_ales(): void
    {
        $this->vechi->update(['valabil_pana_la' => now()->addYear()]);

        $ales = $this->app->make(CertificatService::class)->activ();

        $this->assertSame($this->vechi->id, optional($ales)->id, 'implicitul valabil nu se schimbă');
    }
}
