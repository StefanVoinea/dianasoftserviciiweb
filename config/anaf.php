<?php

return [
    'spv' => [
        'base_url' => env('SPV_BASE_URL', 'https://webserviced.anaf.ro/SPVWS2/rest'),
        'driver' => env('SPV_DRIVER', 'bridge'),

        'cert' => [
            'path' => env('SPV_CERT_PATH'),
            'password' => env('SPV_CERT_PASSWORD'),
            'ca' => env('SPV_CA_BUNDLE'),
        ],

        'bridge' => [
            'url' => env('SPV_BRIDGE_URL', 'http://127.0.0.1:8099'),
            'token' => env('SPV_BRIDGE_TOKEN'),
        ],

        /*
         * Cat se asteapta ca omul sa scrie PIN-ul, cand programul local spune ca
         * fereastra tokenului e deschisa.
         *
         * Apelul cazut se reia singur de indata ce fereastra s-a inchis, deci
         * omul nu mai trebuie sa apese din nou butonul. Peste rabdarea asta se
         * renunta si i se spune limpede la ce token sa se duca: o fereastra
         * ramasa deschisa peste noapte n-are de ce sa tina cererea pe loc.
         */
        'pin_asteptare_secunde' => (int) env('SPV_PIN_ASTEPTARE', 90),
        'pin_pas_secunde' => (int) env('SPV_PIN_PAS', 2),

        'zile_max' => 60,
        'throttle_ms' => 1200,

        /*
         * Cat se tine in memorie comuna lista de mesaje, pe fiecare certificat.
         *
         * ANAF numara interogarile /listaMesaje si taie la 100 pe zi per
         * certificat. La un birou cu un singur token, folosit de mai multi
         * oameni — fiecare cu preluarea automata pornita in browserul lui —,
         * plafonul se atinge in cateva ore: cinci pagini deschise, fiecare
         * intreband din cinci in cinci minute, fac singure un apel pe minut.
         *
         * Tinuta cateva minute si impartita intre toti cei care intreaba in
         * acelasi rastimp, lista cere ANAF-ului cel mult un apel la ragazul
         * acesta, oricati ar fi. Raspunsurile din SPV vin oricum in minute sau
         * ore, deci o lista veche de cateva minute nu pierde nimic. Pus pe 0,
         * memoria se opreste si fiecare citire merge iar de-a dreptul la ANAF.
         *
         * 300 de secunde tin apelurile pe la unul la cinci minute per certificat;
         * daca un birou tot atinge plafonul, se poate mari din `.env`.
         */
        'lista_cache_sec' => (int) env('SPV_LISTA_CACHE_SEC', 300),

        /*
         * Pauza se tine pe fiecare certificat in parte, fiindca si ANAF numara
         * apelurile pe certificatul care le face: doua tokene ale aceluiasi
         * client n-au nicio treaba unul cu altul, iar asteptand pe amandoua
         * laolalta lucrarile mari tineau de doua ori cat trebuia.
         *
         * Se poate pune pe „false" daca vreodata se dovedeste ca ANAF numara
         * altfel — pe adresa, de pilda, si atunci doua tokene de pe acelasi
         * calculator ar trebui sa astepte unul dupa altul.
         */
        'throttle_pe_certificat' => env('SPV_THROTTLE_PE_CERTIFICAT', true),
        'timeout' => 60,

        /*
         * Cat se asteapta raspunsul cand programul local e legat prin tunel.
         *
         * Inauntrul acestui ragaz incap si drumul comenzii pana la calculatorul
         * clientului, si apelul lui catre ANAF — care are singur voie sa tina
         * un minut. Cu aceeasi rabdare ca la legatura directa, cel care intreaba
         * ar renunta chiar inainte sa vina raspunsul.
         */
        'timeout_tunel' => (int) env('SPV_TIMEOUT_TUNEL', 150),
        'storage_disk' => env('SPV_DISK', 'local'),
        'storage_path' => 'spv',

        // La citirea listei de mesaje se descarca automat si fisierele lipsa.
        // ANAF impune o pauza intre apeluri, asa ca numarul e limitat pe cerere;
        // mesajele ramase se preiau la urmatoarea citire.
        'descarcare_automata' => env('SPV_DESCARCARE_AUTOMATA', true),

        /*
         * Cate documente incap intr-o transa ceruta programului local.
         *
         * Pana acum fiecare document insemna un drum intreg pana la
         * calculatorul clientului si inapoi. Pauza ceruta de ANAF nu dispare —
         * o tine programul local —, dar drumurile se fac o data la atatea
         * documente, nu la fiecare.
         *
         * Zece e o masura cuminte: destul cat sa se simta, putin cat mersul
         * lucrarii sa se vada in fila din zece in zece documente, nu la sfarsit.
         */
        'documente_pe_transa' => (int) env('SPV_DOCUMENTE_PE_TRANSA', 10),
        'limita_descarcari' => (int) env('SPV_LIMITA_DESCARCARI', 20),
        'incercari_max' => 3,

        /*
         * Feluri de documente ale caror fisiere se aduc din alta fila, nu de la
         * „Descarcă mesaje".
         *
         * Recipisele se descarca odata cu declaratiile, iar raspunsurile odata
         * cu solicitarile — acolo sunt si legate de documentul lor. Aduse si de
         * aici, ar insemna acelasi fisier cerut de doua ori de la ANAF, adica
         * apeluri consumate degeaba din limita zilnica.
         *
         * Cheia e o bucata din denumire (potrivirea nu tine cont de litere mari
         * sau mici), iar valoarea e fila din care vine documentul.
         */
        'tipuri_din_alte_file' => [
            'RECIPISA' => 'Declarații fiscale',
            'RASPUNS SOLICITARE' => 'Solicitări ANAF',
        ],

        /*
         * Felurile de documente pe care ANAF le pune in SPV, pentru alertele pe
         * email. Lista e un punct de plecare, nu una oficiala: ANAF nu publica
         * un nomenclator al valorilor din campul „tip" al mesajelor.
         *
         * De aceea potrivirea alertelor se face pe bucata de text si fara sa
         * tina cont de litere mari sau mici („somatie" prinde si „SOMATIE", si
         * „Somatie de plata"), iar in interfata campul ramane liber: daca ANAF
         * trimite un fel nou, se poate scrie de mana.
         *
         * Tipurile intalnite chiar in mesajele clientului se adauga automat
         * peste aceasta lista.
         */
        'tipuri_mesaje' => [
            'RECIPISA',
            'RASPUNS SOLICITARE',
            'EXTRAS DE CONT',
            'SOMATIE',
            'DECIZIE',
            'DECIZIE DE IMPUNERE',
            'NOTIFICARE',
            'INSTIINTARE',
            'ADRESA',
            'PROCES VERBAL',
            'TITLU EXECUTORIU',
            'POPRIRE',
            'CERTIFICAT DE ATESTARE FISCALA',
            'FISA ROL',
            'SITUATIE SINTETICA',
            'VECTOR FISCAL',
            'DATE IDENTIFICARE',
        ],

        /*
         * Tipurile de documente care pot fi solicitate prin webserviciul SPV
         * (/cerere) si parametrii suplimentari ceruti de ANAF pentru fiecare.
         * Denumirile trebuie scrise exact asa — ANAF le compara literal.
         * Sursa: https://github.com/MfpAnaf/ClientSPV
         */
        'tipuri_documente' => [
            'DATE IDENTIFICARE' => [],
            'VECTOR FISCAL' => [],
            'Situatie Sintetica' => [],
            'Fisa Rol' => ['cui_pui'],
            'Obligatii de plata' => [],
            'Nota obligatiilor de plata' => [],
            'Istoric Spatiu Virtual' => [],
            'Istoric declaratii' => ['an'],
            'Istoric bilant' => [],
            'Registru intrari-iesiri' => [],
            'InterogariBanci' => [],
            'Bilant anual' => ['an'],
            'Bilant semestrial' => ['an'],
            'Adeverinte Venit' => ['an', 'motiv'],
            'Duplicat Recipisa' => ['numar_inregistrare'],
            'NeconcordanteD112CNP' => [],
            /*
             * [2026-09-14] Singurul raport cerut pe un interval de luni, nu pe
             * una singura: ANAF vrea `lunai` si `lunas`, si raspunde altfel cu
             * „parametrii cui, an, lunai si lunas sunt obligatorii". `luna` e
             * inceputul intervalului, `luna_sfarsit` capatul lui.
             */
            'NeconcordanteD394' => ['an', 'luna', 'luna_sfarsit'],
            'D112Contrib' => [],
            'D100' => ['an', 'luna'],
            'D101' => ['an'],
            'D106' => ['an'],
            'D112' => ['an', 'luna'],
            'D120' => ['an'],
            'D130' => ['an'],
            'D180' => ['an', 'luna'],
            'D205' => ['an'],
            'D208' => ['an', 'luna'],
            'D212' => ['an'],
            'D300' => ['an', 'luna'],
            'D301' => ['an', 'luna'],
            'D311' => ['an', 'luna'],
            'D390' => ['an', 'luna'],
            'D392' => ['an'],
            'D393' => ['an'],
            'D394' => ['an', 'luna'],
        ],
    ],

    /*
     * e-Transport — declararea transporturilor de bunuri cu risc fiscal ridicat.
     * Se folosesc endpoint-urile cu certificat digital (webserviceapl.anaf.ro),
     * apelate prin programul local, nu cele cu OAuth2.
     */
    'etransport' => [
        'base_url' => env('ETRANSPORT_CERT_PROD_BASE_URL', 'https://webserviceapl.anaf.ro/prod/ETRANSPORT/ws/v1'),
        'test_url' => env('ETRANSPORT_CERT_TEST_BASE_URL', 'https://webserviceapl.anaf.ro/test/ETRANSPORT/ws/v1'),

        /*
         * Modul de autentificare:
         *   certificat — apel prin programul local, cu certificatul de pe token
         *   oauth      — apel direct, cu autorizare OAuth2 (api.anaf.ro)
         */
        'mod' => env('ETRANSPORT_MOD', 'certificat'),
        'oauth_url' => env('ETRANSPORT_PROD_BASE_URL', 'https://api.anaf.ro/prod/ETRANSPORT/ws/v1'),
        'oauth_test_url' => env('ETRANSPORT_TEST_BASE_URL', 'https://api.anaf.ro/test/ETRANSPORT/ws/v1'),

        // Mediul folosit implicit: prod sau test
        'mediu' => env('ETRANSPORT_MEDIU', 'prod'),
        'standard' => 'ETRANSP',
        'versiune' => (int) env('ETRANSPORT_VERSIUNE', 2),
        'zile_max' => 60,
        'timeout' => 120,
        'storage_path' => 'etransport',

        /*
         * Cine vede importul de fisiere la declaratiile UIT. Parserele sunt
         * scrise pe formatele furnizorilor acestui client; restul lumii
         * completeaza deocamdata declaratia in formular. Lista se largeste de
         * aici (emailuri despartite prin virgula), fara modificari in cod.
         */
        'import_emails' => env('ETRANSPORT_IMPORT_EMAILS', 'emporiocom@yahoo.com'),
    ],

    /*
     * Autorizarea OAuth2 la ANAF (comuna serviciilor web: e-Transport, e-Factura).
     * Datele de client se obtin din SPV, la inregistrarea aplicatiei.
     */
    'oauth' => [
        'client_id' => env('CLIENT_ANAF_ID'),
        'client_secret' => env('CLIENT_ANAF_SECRET'),

        // Adresa la care ANAF intoarce browserul; trebuie sa coincida cu cea declarata la ANAF.
        'redirect' => env('ANAF_OAUTH_REDIRECT'),

        'url_autorizare' => env('ANAF_OAUTH_AUTHORIZE', 'https://logincert.anaf.ro/anaf-oauth2/v1/authorize'),
        'url_token' => env('ANAF_OAUTH_TOKEN', 'https://logincert.anaf.ro/anaf-oauth2/v1/token'),
    ],

    'certificate' => [
        // Cu cate zile inainte de expirare se trimite avertizarea pe email
        'zile_avertizare' => (int) env('ANAF_CERT_ZILE_AVERTIZARE', 30),
        // Cat de des se repeta avertizarea cat timp certificatul e in fereastra
        'reamintire_zile' => (int) env('ANAF_CERT_REAMINTIRE_ZILE', 7),
    ],

    /*
     * Instiintarea celui care tine aplicatia, cand ceva se strica.
     *
     * Nu opreste nimic: lucrarea merge mai departe, iar eroarea e doar
     * consemnata. Aceeasi eroare nu se trimite de doua ori inainte de racire —
     * o pana care se repeta de o suta de ori ar face cutia postala de necitit.
     */
    'alerte' => [
        'email' => env('ANAF_ALERTE_EMAIL', 'stefan.voinea@gmail.com'),
        'racire_minute' => (int) env('ANAF_ALERTE_RACIRE_MINUTE', 30),
    ],

    /*
     * Arhiva de documente de pe calculatorul clientului.
     *
     * Aplicatia sta in cloud, dar documentele fiscale raman la client: sunt
     * scrise prin programul local, in structura
     *
     *     <radacina>\<Denumire firma (CUI)>\<TIP>\<TIP>_<CUI>_<perioada>_<stare>.pdf
     *
     * Radacina se alege pe calculatorul clientului, in bridge.env (ARHIVA_CALE).
     * Serverul pastreaza doar calea relativa, ca sa stie de unde sa ceara
     * fisierul cand omul apasa pe el.
     */
    'arhiva' => [
        'activa' => (bool) env('ANAF_ARHIVA_ACTIVA', true),

        /*
         * Dupa ce documentul a ajuns in arhiva clientului, copia de lucru de pe
         * server se sterge. Fisierele de lucru (XML-ul de validat, PDF-ul
         * nesemnat) raman pana la semnare, ca sa poata fi validate si semnate.
         */
        'sterge_de_pe_server' => (bool) env('ANAF_ARHIVA_STERGE_SERVER', true),

        // Subdosarul in care intra documentele descarcate din SPV
        'dosar_spv' => 'SPV',
        'timeout' => 120,
    ],

    'declaratii' => [
        // Validare XML si generare PDF cu DUKIntegrator (ANAF)
        'duk' => [
            'java' => env('ANAF_JAVA_BIN', 'java'),
            'jar' => env('ANAF_DUK_JAR', 'C:\\dianasoft_serviciiweb\\anaf-tools\\dist\\DUKIntegrator.jar'),

            /*
             * Lansatorul pentru D406/SAF-T, care cheama validatorul ANAF cu
             * perioada raportata (vezi tools/duk-d406). Gol = se cauta
             * DukD406.jar langa DUKIntegrator.jar.
             */
            'jar_d406' => env('ANAF_DUK_JAR_D406'),
            'timeout' => 180,
        ],

        /*
         * Verificarea de consistenta a D406, cu aplicatia ANAF TestSaftT.jar.
         *
         * Ea trece prin toate liniile din jurnale si le compara intre ele
         * (cont, cod TVA, cota, baza, taxa), acolo unde DUKIntegrator se uita
         * doar la forma declaratiei. Gol = se cauta TestSaftT.jar langa
         * DUKIntegrator.jar.
         */
        'saft' => [
            'java' => env('ANAF_JAVA_BIN', 'java'),
            'jar' => env('ANAF_SAFT_JAR'),

            // SAF-T-urile mari se citesc in flux, dar tot dureaza.
            'timeout' => (int) env('ANAF_SAFT_TIMEOUT', 600),

            // Cate linii gresite ajung in tabel; numarul intreg se scrie oricum.
            'linii_pastrate' => (int) env('ANAF_SAFT_LINII', 1000),

            // Gol = storage/app/declaratii/verificare
            'dosar_lucru' => env('ANAF_SAFT_DOSAR'),
        ],

        /*
         * Caseta vizibila a semnaturii pe PDF-ul declaratiei.
         *
         * Coordonatele sunt in puncte, cu originea in coltul din stanga-jos al
         * paginii (A4 = 595 x 842). Caseta sta pe ultima pagina, jos in dreapta:
         * acolo e locul semnaturii pe orice act, si acolo formularele ANAF au
         * spatiu liber, oricat de lunga ar fi declaratia. Cu y = 45 si inaltime
         * 78, ea tine intre 45 si 123 de puncte de la marginea de jos.
         *
         * Daca pe o anumita declaratie caseta se suprapune peste text, se muta
         * de aici, fara sa fie nevoie de modificari in cod.
         */
        'semnatura' => [
            // Numarul paginii sau "ultima"
            'pagina' => env('ANAF_SEMNATURA_PAGINA', 'ultima'),
            'x' => (float) env('ANAF_SEMNATURA_X', 330),
            'y' => (float) env('ANAF_SEMNATURA_Y', 45),
            'latime' => (float) env('ANAF_SEMNATURA_LATIME', 235),
            'inaltime' => (float) env('ANAF_SEMNATURA_INALTIME', 78),
            'motiv' => env('ANAF_SEMNATURA_MOTIV', 'Semnatura declaratie'),
        ],

        // Depunere prin bridge (mTLS cu certificatul de pe token)
        'url_depunere' => env('ANAF_URL_DEPUNERE', 'https://decl.anaf.mfinante.gov.ro'),

        /*
         * Verificare stare + descarcare recipisa (fara certificat).
         *
         * In august 2026, ANAF a mutat StareD112 de pe „www.anaf.ro” pe gazda
         * ei proprie, „stare.anaf.ro”. Adresa veche nu mai raspunde deloc — nici
         * macar cu o mutare anuntata —, asa ca interogarea cadea in exceptie si
         * declaratia ramanea „In prelucrare” la nesfarsit, fara sa se vada de ce.
         *
         * Formularul a ramas neschimbat: aceleasi campuri (ghis, id, cui) si
         * acelasi fel de raspuns.
         */
        'url_stare' => env('ANAF_URL_STARE', 'https://stare.anaf.ro/StareD112/vizualizareStare.do'),
        'url_recipisa' => env('ANAF_URL_RECIPISA', 'https://stare.anaf.ro/StareD112/ObtineRecipisa?numefisier='),

        /*
         * StareD112 traieste pe mai multe gazde-surori, cu acelasi formular si
         * acelasi raspuns: „stare.anaf.ro” si „epatrim.anaf.ro”. In decembrie
         * 2026, odata cu noul portal ANAF, „stare.anaf.ro” a inceput sa primeasca
         * legatura si s-o reseteze indata (TLS trece, raspunsul nu mai vine), iar
         * toate recipisele firmelor neinrolate in SPV — singurele care depind de
         * pagina publica — ramaneau neaduse. „epatrim.anaf.ro” raspundea normal.
         *
         * De aceea interogarea nu se mai leaga de o singura gazda: le incearca in
         * ordine si o foloseste pe prima care raspunde, pentru tot ce urmeaza in
         * cererea aceea (lista starilor, recipisa). Cand gazda principala revine,
         * se intoarce singura la ea. Lista se poate schimba din `.env`, gazdele
         * despartite prin virgula.
         */
        'gazde_stare' => array_values(array_filter(array_map('trim', explode(',', (string) env(
            'ANAF_GAZDE_STARE',
            'https://stare.anaf.ro/StareD112/vizualizareStare.do,https://epatrim.anaf.ro/StareD112/vizualizareStare.do'
        ))))),

        /*
         * Cate stari publice se intreaba deodata la verificarea recipiselor.
         *
         * StareD112 e o pagina publica, ceruta de pe serverul nostru: n-are
         * nici certificat, nici bridge, nici pauza ceruta de ANAF pentru SPV,
         * deci nimic nu cere ca intrebarile sa stea la rand. Pe rand, ele
         * adaugau o secunda de fiecare declaratie fara recipisa.
         *
         * Opt e o masura cuminte: destul cat sa se simta, putin cat sa nu para
         * navala pentru o pagina care nu e facuta pentru asa ceva.
         */
        'stari_deodata' => (int) env('ANAF_STARI_DEODATA', 8),

        'storage_path' => 'declaratii',
        'timeout' => 120,
    ],
];
