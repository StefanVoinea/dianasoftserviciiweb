<?php

namespace Tests\Unit;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * [2026-12-11] Bifele de imprimare din SPV Curier se tin pe contul omului.
 *
 * „Imprimă declarațiile semnate" si „Imprimare recipise descărcate" porneau
 * bifate la fiecare deschidere, iar „Imprimare răspunsuri preluate" nebifata:
 * cine lucra altfel le punea la loc de fiecare data. Acum ce schimba omul
 * ramane, si ramane numai al lui.
 */
class BifeleDeImprimareSeTinPeOmTest extends TestCase
{
    protected const EMAILURI = ['bife1@example.test', 'bife2@example.test'];

    protected $omul;
    protected $altul;

    protected function setUp(): void
    {
        parent::setUp();

        // Tabelul vine cu migrarea; unde ea n-a rulat inca, se asaza la fel.
        if (!Schema::hasTable('preferinte_utilizatori')) {
            (require database_path('migrations/2026_12_11_120000_preferintele_utilizatorului.php'))->up();
        }

        [$this->omul, $this->altul] = array_map(function ($email) {
            return User::create(['name' => 'Proba bife', 'email' => $email, 'password' => bcrypt('proba')]);
        }, self::EMAILURI);
    }

    protected function tearDown(): void
    {
        $iduri = User::whereIn('email', self::EMAILURI)->pluck('id');

        DB::table('preferinte_utilizatori')->whereIn('user_id', $iduri)->delete();
        User::whereIn('id', $iduri)->delete();

        parent::tearDown();
    }

    public function test_cine_n_a_atins_nimic_nu_are_nimic_scris(): void
    {
        $raspuns = $this->actingAs($this->omul, 'api')->getJson('/api/preferinte');

        $raspuns->assertOk();
        $this->assertSame('{}', json_encode($raspuns->json('data'), JSON_FORCE_OBJECT));
    }

    public function test_bifa_scoasa_ramane_scoasa(): void
    {
        $this->actingAs($this->omul, 'api')
            ->putJson('/api/preferinte', ['cheie' => 'spv.imprima_recipise', 'valoare' => false])
            ->assertOk()
            ->assertJson(['tinuta' => true]);

        $this->actingAs($this->omul, 'api')
            ->getJson('/api/preferinte')
            ->assertJson(['data' => ['spv.imprima_recipise' => false]]);

        // Pusa la loc, se indreapta acelasi rand, nu se adauga altul.
        $this->actingAs($this->omul, 'api')
            ->putJson('/api/preferinte', ['cheie' => 'spv.imprima_recipise', 'valoare' => true])
            ->assertOk();

        $this->actingAs($this->omul, 'api')
            ->getJson('/api/preferinte')
            ->assertJson(['data' => ['spv.imprima_recipise' => true]]);

        $this->assertSame(1, DB::table('preferinte_utilizatori')->where('user_id', $this->omul->id)->count());
    }

    public function test_alegerea_unuia_nu_o_schimba_pe_a_altuia(): void
    {
        $this->actingAs($this->omul, 'api')
            ->putJson('/api/preferinte', ['cheie' => 'spv.imprima_declaratii_semnate', 'valoare' => false])
            ->assertOk();

        $raspuns = $this->actingAs($this->altul, 'api')->getJson('/api/preferinte');

        $this->assertArrayNotHasKey('spv.imprima_declaratii_semnate', (array) $raspuns->json('data'));
    }

    public function test_o_cheie_necunoscuta_nu_se_scrie(): void
    {
        $this->actingAs($this->omul, 'api')
            ->putJson('/api/preferinte', ['cheie' => 'altceva', 'valoare' => true])
            ->assertStatus(422);

        $this->assertSame(0, DB::table('preferinte_utilizatori')->where('user_id', $this->omul->id)->count());
    }
}
