<?php

namespace Tests\Feature;

use App\Exceptions\ExternalApiException;
use App\Jobs\SearchExternalApisJob;
use App\Services\ExternalApiService;
use App\Services\TranslationService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\TestCase;

/**
 * Biblioteca virtual: búsqueda en Gutenberg, PubMed y PMC, y traducción.
 * Ninguna prueba sale a Internet: todas las APIs externas están simuladas.
 */
class BibliotecaVirtualTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.libretranslate.url' => 'http://traductor.test',
            'services.libretranslate.api_key' => null,
            'services.ncbi.api_key' => null,
        ]);

        Cache::flush();
        Sleep::fake();
        Http::preventStrayRequests();
    }

    // ------------------------------------------------------------------
    // Simulaciones
    // ------------------------------------------------------------------

    /** Traductor que antepone el idioma destino: "amor" -> "[en] amor". */
    protected function fakeTranslator(string $detected = 'es'): void
    {
        Http::fake(['traductor.test/*' => function (Request $request) use ($detected) {
            if (str_ends_with($request->url(), '/languages')) {
                return Http::response([['code' => 'en'], ['code' => 'es']]);
            }
            if (str_ends_with($request->url(), '/detect')) {
                return Http::response([['language' => $detected, 'confidence' => 90]]);
            }

            $mark = fn ($text) => '[' . $request['target'] . '] ' . $text;
            $q = $request['q'];

            return Http::response(['translatedText' => is_array($q) ? array_map($mark, $q) : $mark($q)]);
        }]);
    }

    protected function fakeNcbi(): void
    {
        Http::fake([
            'eutils.ncbi.nlm.nih.gov/entrez/eutils/esearch.fcgi*' => Http::response([
                'esearchresult' => ['count' => '2', 'idlist' => ['111', '222']],
            ]),
            'eutils.ncbi.nlm.nih.gov/entrez/eutils/esummary.fcgi*' => Http::response([
                'result' => [
                    'uids' => ['111', '222'],
                    '111' => ['title' => 'Diabetes care in adults', 'authors' => [['name' => 'Smith J']], 'source' => 'Lancet', 'pubdate' => '2024'],
                    '222' => ['title' => 'Insulin therapy &lt;i&gt;in vivo&lt;/i&gt;', 'authors' => [], 'source' => 'BMJ', 'pubdate' => '2023'],
                ],
            ]),
        ]);
    }

    protected function fakeGutendex(): void
    {
        Http::fake(['gutendex.com/books/?*' => function (Request $request) {
            $books = [
                'quijote' => [['id' => 2000, 'title' => 'Don Quijote', 'languages' => ['es'], 'authors' => [['name' => 'Cervantes']]]],
                '[en] quijote' => [
                    ['id' => 996, 'title' => 'Don Quixote', 'languages' => ['en'], 'authors' => [['name' => 'Cervantes']]],
                    ['id' => 2000, 'title' => 'Don Quijote', 'languages' => ['es'], 'authors' => [['name' => 'Cervantes']]],
                ],
            ];
            $results = $books[$request['search']] ?? [];

            return Http::response(['count' => count($results), 'next' => null, 'previous' => null, 'results' => $results]);
        }]);
    }

    // ------------------------------------------------------------------
    // Gutenberg
    // ------------------------------------------------------------------

    public function test_gutenberg_consulta_cada_termino_por_separado_y_une_los_resultados(): void
    {
        $this->fakeGutendex();

        $result = app(ExternalApiService::class)->searchGutenbergTerms(['quijote', '[en] quijote']);

        $this->assertSame([2000, 996], array_column($result['results'], 'id'));

        // Gutendex no entiende "OR": nunca debe enviarse en el parámetro search.
        Http::assertNotSent(fn (Request $request) => str_contains((string) $request['search'], ' OR '));
        Http::assertSentCount(2);
    }

    public function test_con_gutenberg_caido_la_siguiente_busqueda_hace_un_solo_intento(): void
    {
        Http::fake(['gutendex.com/*' => Http::response('Service Unavailable', 503)]);
        $api = app(ExternalApiService::class);

        try {
            $api->searchGutenberg('amor');
            $this->fail('Se esperaba una excepción');
        } catch (ExternalApiException $e) {
            $this->assertSame(503, $e->getCode());
        }

        Http::assertSentCount(2); // intento + reintento

        try {
            $api->searchGutenberg('otro termino');
            $this->fail('Se esperaba una excepción');
        } catch (ExternalApiException $e) {
            $this->assertSame(503, $e->getCode());
        }

        Http::assertSentCount(3); // mientras se recuerda la caída: un único intento
    }

    public function test_un_termino_caido_en_gutenberg_no_impide_usar_los_demas(): void
    {
        Http::fake(['gutendex.com/*' => function (Request $request) {
            return $request['search'] === 'quijote'
                ? Http::response(['count' => 1, 'results' => [['id' => 2000, 'title' => 'Don Quijote']]])
                : Http::response('Service Unavailable', 503);
        }]);

        $result = app(ExternalApiService::class)->searchGutenbergTerms(['quijote', 'quixote']);

        $this->assertSame([2000], array_column($result['results'], 'id'));
    }

    public function test_el_texto_de_un_libro_solo_se_descarga_de_gutenberg(): void
    {
        Http::fake();
        $api = app(ExternalApiService::class);

        foreach ([
            'http://localhost:5001/languages',
            'http://169.254.169.254/latest/meta-data/',
            'https://evil.test/libro.txt',
            'http://www.gutenberg.org/ebooks/1.txt.utf-8',
            'https://www.gutenberg.org.evil.test/1.txt',
            'https://user:pass@www.gutenberg.org/1.txt',
        ] as $url) {
            try {
                $api->getBookContent($url);
                $this->fail("Se aceptó una URL no permitida: {$url}");
            } catch (ExternalApiException $e) {
                $this->assertSame(400, $e->getCode());
            }
        }

        Http::assertNothingSent();
    }

    public function test_el_texto_en_latin1_se_convierte_a_utf8(): void
    {
        Http::fake(['www.gutenberg.org/*' => Http::response("Espa\xF1a y coraz\xF3n")]);

        $content = app(ExternalApiService::class)->getBookContent('https://www.gutenberg.org/ebooks/1.txt.utf-8')['content'];

        $this->assertSame('España y corazón', $content);
    }

    // ------------------------------------------------------------------
    // PubMed y PMC
    // ------------------------------------------------------------------

    public function test_un_fallo_de_ncbi_no_se_guarda_en_cache(): void
    {
        $down = true;
        Http::fake(['eutils.ncbi.nlm.nih.gov/*' => function (Request $request) use (&$down) {
            if ($down) {
                return Http::response('rate limit', 429);
            }

            return str_contains($request->url(), 'esearch')
                ? Http::response(['esearchresult' => ['count' => '1', 'idlist' => ['111']]])
                : Http::response(['result' => ['111' => ['title' => 'Diabetes care']]]);
        }]);

        $api = app(ExternalApiService::class);

        try {
            $api->searchPubMed('diabetes');
            $this->fail('Se esperaba una excepción');
        } catch (ExternalApiException $e) {
            $this->assertSame(429, $e->getCode());
        }

        $down = false;
        $result = $api->searchPubMed('diabetes');

        $this->assertTrue($result['success']);
        $this->assertSame('Diabetes care', $result['results'][0]['title']);
    }

    public function test_la_busqueda_en_ncbi_pide_orden_por_relevancia(): void
    {
        $this->fakeNcbi();

        $result = app(ExternalApiService::class)->searchPMC('(amor) OR (love)');

        $this->assertSame('Insulin therapy in vivo', $result['results'][1]['title']);
        Http::assertSent(fn (Request $request) => str_contains($request->url(), 'esearch')
            && $request['sort'] === 'relevance'
            && $request['term'] === '(amor) OR (love)');
    }

    public function test_el_articulo_pmc_incluye_subsecciones_y_texto_en_linea(): void
    {
        $xml = <<<'XML'
<?xml version="1.0"?>
<pmc-articleset><article>
  <front><article-meta>
    <article-id pub-id-type="doi">10.1000/test</article-id>
    <title-group><article-title>A study of <italic>Escherichia coli</italic></article-title></title-group>
    <contrib-group><contrib contrib-type="author"><name><surname>Lopez</surname><given-names>Ana</given-names></name></contrib></contrib-group>
    <pub-date><year>2024</year></pub-date>
    <abstract><sec><title>Background</title><p>Short background.</p></sec></abstract>
  </article-meta></front>
  <body>
    <sec><title>Introduction</title>
      <p>They belong to the order of <italic>Nidovirales</italic> and were described before [<xref ref-type="bibr" rid="r1">1</xref>, <xref ref-type="bibr" rid="r2">2</xref>].</p>
      <sec><title>Nested section</title><p>Text inside a nested section.</p>
        <table-wrap><table><tr><td>cell value</td></tr></table></table-wrap>
      </sec>
    </sec>
  </body>
</article></pmc-articleset>
XML;
        Http::fake(['eutils.ncbi.nlm.nih.gov/*' => Http::response($xml)]);

        $article = app(ExternalApiService::class)->getPMCArticle('PMC123')['article'];

        $this->assertSame('A study of Escherichia coli', $article['title']);
        $this->assertSame(['Ana Lopez'], $article['authors']);
        $this->assertSame('2024', $article['year']);
        $this->assertSame("Background\n\nShort background.", $article['abstract']);
        $this->assertStringContainsString('the order of Nidovirales and were described before.', $article['content']);
        $this->assertStringContainsString("Nested section\n\nText inside a nested section.", $article['content']);
        $this->assertStringNotContainsString('cell value', $article['content']);
        $this->assertTrue($article['full_text']);
    }

    public function test_el_resumen_de_pubmed_conserva_las_etiquetas_de_seccion(): void
    {
        $xml = <<<'XML'
<?xml version="1.0"?>
<PubmedArticleSet><PubmedArticle>
  <MedlineCitation><Article>
    <Journal><JournalIssue><PubDate><MedlineDate>2019 Jan-Feb</MedlineDate></PubDate></JournalIssue><Title>Test Journal</Title></Journal>
    <ArticleTitle>Effect of <i>H. pylori</i> on outcomes</ArticleTitle>
    <Abstract>
      <AbstractText Label="BACKGROUND">Known since <sup>1</sup>990.</AbstractText>
      <AbstractText Label="RESULTS">It works.</AbstractText>
    </Abstract>
    <AuthorList><Author><LastName>Perez</LastName><ForeName>Luis</ForeName></Author></AuthorList>
  </Article></MedlineCitation>
  <PubmedData><ArticleIdList><ArticleId IdType="doi">10.1000/abc</ArticleId></ArticleIdList></PubmedData>
</PubmedArticle></PubmedArticleSet>
XML;
        Http::fake(['eutils.ncbi.nlm.nih.gov/*' => Http::response($xml)]);

        $article = app(ExternalApiService::class)->getPubMedArticle('123')['article'];

        $this->assertSame('Effect of H. pylori on outcomes', $article['title']);
        $this->assertSame("BACKGROUND: Known since 1990.\n\nRESULTS: It works.", $article['abstract']);
        $this->assertSame('2019', $article['year']);
        $this->assertSame('10.1000/abc', $article['doi']);
        $this->assertSame(['Luis Perez'], $article['authors']);
    }

    // ------------------------------------------------------------------
    // Traducción
    // ------------------------------------------------------------------

    public function test_los_titulos_se_traducen_en_una_sola_peticion(): void
    {
        $this->fakeTranslator();
        $translator = app(TranslationService::class);

        $titles = [5 => 'First title', 9 => 'Second title', 12 => 'First title'];
        $translated = $translator->translateBatch($titles, 'es', 'en');

        $this->assertSame([5 => '[es] First title', 9 => '[es] Second title', 12 => '[es] First title'], $translated);
        Http::assertSentCount(2); // /languages + un único /translate

        // La segunda vez sale todo de la caché.
        $translator->translateBatch($titles, 'es', 'en');
        Http::assertSentCount(2);
    }

    public function test_una_deteccion_fallida_no_queda_en_cache(): void
    {
        $down = true;
        Http::fake(['traductor.test/*' => function (Request $request) use (&$down) {
            if ($down) {
                return Http::response('', 500);
            }

            return str_ends_with($request->url(), '/detect')
                ? Http::response([['language' => 'en', 'confidence' => 95]])
                : Http::response([['code' => 'en']]);
        }]);

        $translator = app(TranslationService::class);

        $this->assertSame('es', $translator->detectLanguage('The heart pumps blood'));

        $down = false;
        $this->travel(1)->minutes(); // caduca el recuerdo de "traductor caído"

        $this->assertSame('en', $translator->detectLanguage('The heart pumps blood'));
    }

    public function test_traducir_ajax_recibe_solo_el_fragmento(): void
    {
        $this->fakeTranslator('en');

        $this->postJson('/public-search/traducir', ['texto' => 'Hello world', 'origen' => 'en'])
            ->assertOk()
            ->assertJson(['traducido' => '[es] Hello world', 'origen' => 'en']);

        // Sin idioma de origen, se detecta y se devuelve para reutilizarlo.
        $this->postJson('/public-search/traducir', ['texto' => 'Another text'])
            ->assertOk()
            ->assertJson(['traducido' => '[es] Another text', 'origen' => 'en']);

        $this->postJson('/public-search/traducir', ['texto' => str_repeat('a', 5001)])->assertStatus(413);
        $this->postJson('/public-search/traducir', [])->assertStatus(400);
    }

    // ------------------------------------------------------------------
    // Páginas
    // ------------------------------------------------------------------

    public function test_buscar_sin_termino_vuelve_al_formulario_con_un_mensaje(): void
    {
        $this->get('/search/results')
            ->assertRedirect('/search')
            ->assertSessionHasErrors('q');

        $this->followingRedirects()->get('/search/results?q=a')
            ->assertOk()
            ->assertSee('al menos 2 caracteres');

        Http::assertNothingSent();
    }

    public function test_la_pagina_de_resultados_muestra_las_tres_fuentes(): void
    {
        $this->fakeTranslator();
        $this->fakeNcbi();
        $this->fakeGutendex();

        $this->get('/search/results?q=quijote')
            ->assertOk()
            ->assertSee('Don Quijote')
            ->assertSee('[es] Don Quixote')            // título inglés traducido
            ->assertSee('[es] Diabetes care in adults')
            ->assertSee('Términos buscados')
            ->assertDontSee('url_texto');

        // PubMed y PMC reciben "(original) OR (inglés)".
        Http::assertSent(fn (Request $request) => str_contains($request->url(), 'esearch')
            && $request['term'] === '(quijote) OR ([en] quijote)');
    }

    public function test_una_fuente_caida_no_impide_ver_las_demas(): void
    {
        $this->fakeTranslator();
        $this->fakeNcbi();
        Http::fake(['gutendex.com/*' => Http::response('Service Unavailable', 503)]);

        $this->get('/search/results?q=diabetes')
            ->assertOk()
            ->assertSee('Project Gutenberg no está disponible temporalmente')
            ->assertSee('[es] Diabetes care in adults');
    }

    public function test_sin_traductor_la_busqueda_funciona_con_el_termino_original(): void
    {
        Http::fake(['traductor.test/*' => Http::response('', 500)]);
        $this->fakeNcbi();
        $this->fakeGutendex();

        $this->get('/search/results?q=quijote')
            ->assertOk()
            ->assertSee('Don Quijote')
            ->assertSee('Diabetes care in adults')
            ->assertSee('El servicio de traducción no está disponible');
    }

    public function test_ver_un_libro_ignora_la_url_que_llega_en_la_peticion(): void
    {
        $this->fakeTranslator();
        Http::fake([
            'gutendex.com/books/1342/' => Http::response([
                'id' => 1342,
                'title' => 'Pride and Prejudice',
                'languages' => ['en'],
                'authors' => [['name' => 'Austen, Jane', 'birth_year' => 1775]],
                'formats' => ['text/plain; charset=utf-8' => 'https://www.gutenberg.org/ebooks/1342.txt.utf-8'],
            ]),
            'www.gutenberg.org/*' => Http::response('It is a truth universally acknowledged'),
        ]);

        $this->get('/public-search/ver/gutenberg/1342?url_texto=' . urlencode('http://localhost:5001/languages'))
            ->assertOk()
            ->assertSee('It is a truth universally acknowledged')
            ->assertSee('[es] Pride and Prejudice')
            ->assertDontSee('1775'); // el año de nacimiento del autor no es el año del libro

        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'localhost:5001'));
    }

    public function test_un_id_no_numerico_o_una_fuente_desconocida_dan_404(): void
    {
        $this->get('/public-search/ver/gutenberg/abc')->assertNotFound();
        $this->get('/public-search/ver/otra/1')->assertNotFound();

        Http::assertNothingSent();
    }

    // ------------------------------------------------------------------
    // Búsqueda asíncrona
    // ------------------------------------------------------------------

    public function test_el_job_guarda_resultados_y_marca_el_progreso_como_completado(): void
    {
        $this->fakeTranslator();
        $this->fakeNcbi();
        $this->fakeGutendex();

        SearchExternalApisJob::dispatchSync('11111111-1111-4111-8111-111111111111', 'quijote', ['gutenberg', 'pubmed'], 'es');

        $this->getJson('/search/progress/11111111-1111-4111-8111-111111111111')
            ->assertOk()
            ->assertJson([
                'percentage' => 100,
                'status' => 'completed',
                'sources' => ['gutenberg' => 'done', 'pubmed' => 'done'],
            ]);

        $results = $this->getJson('/search/results/11111111-1111-4111-8111-111111111111')->assertOk()->json();

        $this->assertSame(['gutenberg', 'pubmed'], array_keys($results));
        $this->assertSame('[es] Don Quixote', $results['gutenberg']['results'][1]['titulo_traducido']);
        $this->assertSame(['Smith J'], $results['pubmed']['results'][0]['autores']);
    }

    public function test_iniciar_una_busqueda_asincrona_valida_la_entrada(): void
    {
        $this->postJson('/search/async', ['q' => ''])->assertStatus(422);
        $this->postJson('/search/async', ['q' => 'amor', 'sources' => ['otra']])->assertStatus(422);
        $this->getJson('/search/progress/no-es-un-uuid')->assertNotFound();
    }
}
