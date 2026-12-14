<?php

namespace Tests\Unit;

use App\Models\AnafCertificat;
use App\Services\Anaf\Spv\CertificatService;
use App\Services\Anaf\Spv\Contracts\SpvTransport;
use App\Services\Anaf\Spv\SpvClient;
use App\Support\ContextCompanie;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Lista de mesaje se ține câteva minute în memorie comună, pe fiecare certificat.
 *
 * ANAF numără interogările /listaMesaje și taie la 100 pe zi per certificat. La
 * un birou cu un singur token, folosit de mai mulți oameni cu preluarea automată
 * pornită, plafonul se atingea în câteva ore. Ținută puțin și împărțită între
 * toți cei care întreabă în același răstimp, lista cere ANAF-ului cel mult un
 * apel la răgazul acela, oricâți ar fi.
 */
class ListaMesajeImpartitaIntreUtilizatoriTest extends TestCase
{
    protected const COMPANIE = 994;

    protected function setUp(): void
    {
        parent::setUp();

        ContextCompanie::fixeaza(self::COMPANIE);
        Cache::flush();
    }

    protected function tearDown(): void
    {
        Cache::flush();
        AnafCertificat::query()->toateCompaniile()->where('company_id', self::COMPANIE)->delete();
        ContextCompanie::elibereaza();

        parent::tearDown();
    }

    protected function certificat(string $nume): AnafCertificat
    {
        return AnafCertificat::create([
            'company_id' => self::COMPANIE,
            'thumbprint' => strtoupper(bin2hex(random_bytes(20))),
            'cn' => $nume,
            'activ' => true,
            'valabil_pana_la' => now()->addYear(),
            'bridge_url' => 'http://10.0.0.1:8099',
        ]);
    }

    /**
     * Un transport care numără de câte ori chiar s-a mers la ANAF.
     *
     * @return array{0: SpvTransport, 1: object}
     */
    protected function transportNumarat(): array
    {
        $contor = (object) ['apeluri' => 0];

        $transport = new class($contor) implements SpvTransport {
            private $contor;

            public function __construct($contor)
            {
                $this->contor = $contor;
            }

            public function get($path, array $query = []): Response
            {
                $this->contor->apeluri++;

                return new Response(new \GuzzleHttp\Psr7\Response(200, [], json_encode(['mesaje' => []])));
            }

            public function descarcaInArhiva(string $id, array $destinatie): array
            {
                return ['cale' => 'x.pdf', 'extensie' => 'pdf', 'marime' => 1, 'hash' => 'x'];
            }

            public function descarcaLotInArhiva(array $documente, int $pauzaMs): array
            {
                return [];
            }
        };

        return [$transport, $contor];
    }

    protected function client(SpvTransport $transport, int $cacheSec): SpvClient
    {
        return new SpvClient(
            $transport,
            [
                'throttle_ms' => 0,
                'zile_max' => 60,
                'lista_cache_sec' => $cacheSec,
            ],
            $this->app->make(CertificatService::class)
        );
    }

    /** Două citiri cu același token, în același răstimp, fac un singur apel la ANAF. */
    public function test_doua_citiri_apropiate_impart_un_apel(): void
    {
        [$transport, $contor] = $this->transportNumarat();

        $certificate = $this->app->make(CertificatService::class);
        $certificate->foloseste($this->certificat('CONTABIL'));

        $client = $this->client($transport, 300);

        $client->listaMesaje(30);
        $client->listaMesaje(30);

        $this->assertSame(1, $contor->apeluri);
    }

    /** Fără memorie (0 secunde), fiecare citire merge iar la ANAF, ca înainte. */
    public function test_fara_memorie_fiecare_citire_merge_la_anaf(): void
    {
        [$transport, $contor] = $this->transportNumarat();

        $certificate = $this->app->make(CertificatService::class);
        $certificate->foloseste($this->certificat('CONTABIL'));

        $client = $this->client($transport, 0);

        $client->listaMesaje(30);
        $client->listaMesaje(30);

        $this->assertSame(2, $contor->apeluri);
    }

    /** Două tokene deosebite nu-și împart lista: fiecare are socoteala lui la ANAF. */
    public function test_doua_tokene_nu_isi_impart_lista(): void
    {
        [$transport, $contor] = $this->transportNumarat();

        $certificate = $this->app->make(CertificatService::class);
        $client = $this->client($transport, 300);

        $certificate->foloseste($this->certificat('UNUL'));
        $client->listaMesaje(30);

        $certificate->foloseste($this->certificat('ALTUL'));
        $client->listaMesaje(30);

        $this->assertSame(2, $contor->apeluri);
    }
}
