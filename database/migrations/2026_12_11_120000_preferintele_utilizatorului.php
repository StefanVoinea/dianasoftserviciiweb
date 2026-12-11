<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Alegerile pe care omul le face in interfata si vrea sa le regaseasca.
 *
 * Bifele de imprimare din SPV Curier porneau la fel la fiecare deschidere:
 * cine nu imprima le debifa de fiecare data. Se tin pe om, nu in browser —
 * localStorage se goleste la deconectare si nu trece de pe un calculator pe
 * altul.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('preferinte_utilizatori')) {
            Schema::create('preferinte_utilizatori', function (Blueprint $tabel) {
                $tabel->id();
                $tabel->unsignedBigInteger('user_id');
                $tabel->string('cheie', 60);
                $tabel->string('valoare', 255)->nullable();
                $tabel->timestamps();

                $tabel->unique(['user_id', 'cheie']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('preferinte_utilizatori');
    }
};
