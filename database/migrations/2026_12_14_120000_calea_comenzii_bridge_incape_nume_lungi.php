<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Calea comenzii prin punte nu incape in 500 de caractere.
 *
 * `cale` tine metoda si tot sirul de interogare al cererii dusa programului
 * local. La descarcarea unui document in arhiva, acel sir poarta numele firmei
 * de mai multe ori (firma, nume, si inca o data in calea veche din
 * `inlocuieste`), iar un nume de PFA — „ATUDOSIEI GHEORGHE PERSOANA FIZICA
 * AUTORIZATA (47152757)" — umflat de codarea URL (fiecare diacritica devine
 * %C4%82, fiecare spatiu %20) trece lejer de 700 de caractere.
 *
 * Insertul cadea atunci cu „Data too long for column 'cale'". Si fiindca e o
 * eroare de baza de date, nu una de SPV, nu era prinsa in bucla de descarcare:
 * se oprea toata citirea mesajelor firmei, nu doar documentul acela. Un singur
 * client cu nume lung in lista oprea descarcarea tuturor — mesaje si raspunsuri
 * la solicitari deopotriva.
 *
 * TEXT tine 65.535 de octeti, cat pentru orice cale, oricat de lung ar fi numele.
 *
 * Se face cu SQL direct: schimbarea tipului unei coloane prin Schema cere
 * doctrine/dbal, care nu e de bizuit aici.
 */
class CaleaComenziiBridgeIncapeNumeLungi extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('bridge_comenzi')) {
            return;
        }

        DB::statement('ALTER TABLE `bridge_comenzi` MODIFY `cale` TEXT NOT NULL');
    }

    public function down(): void
    {
        if (!Schema::hasTable('bridge_comenzi')) {
            return;
        }

        DB::statement('ALTER TABLE `bridge_comenzi` MODIFY `cale` VARCHAR(500) NOT NULL');
    }
}
