<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use App\Services\TranslationService;
use App\Services\ExternalApiService;
use App\Services\LibrarySearchService;
use App\Exceptions\ExternalApiException;
use App\Exceptions\TranslationServiceException;
use App\Jobs\SearchExternalApisJob;

class PublicSearchController extends Controller
{
    /** Resultados por página en la búsqueda normal. */
    protected const PER_PAGE = 10;

    /** Longitud máxima (caracteres) de un fragmento a traducir por AJAX. */
    protected const MAX_FRAGMENT_LENGTH = 5000;

    protected $translationService;
    protected $apiService;
    protected $searchService;

    public function __construct(
        TranslationService $translationService,
        ExternalApiService $apiService,
        LibrarySearchService $searchService
    ) {
        $this->translationService = $translationService;
        $this->apiService = $apiService;
        $this->searchService = $searchService;
    }

    public function buscar()
    {
        return view('Search.search');
    }

    /**
     * Iniciar búsqueda asíncrona
     */
    public function buscarAsync(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'q' => 'required|string|min:2|max:200',
            'sources' => 'sometimes|array|min:1',
            'sources.*' => 'in:gutenberg,pubmed,pmc',
            'lang' => 'sometimes|nullable|string|in:es,en,fr,de',
        ], $this->validationMessages());

        if ($validator->fails()) {
            return response()->json(['message' => $validator->errors()->first()], 422);
        }

        $searchId = Str::uuid()->toString();
        $searchTerm = trim($request->input('q'));
        $sources = array_values(array_unique($request->input('sources', LibrarySearchService::SOURCES)));
        $targetLanguage = $request->input('lang') ?: 'es';

        // El progreso existe desde el primer momento: así la página distingue
        // "en cola" de "búsqueda inexistente o expirada".
        Cache::put("search_progress_{$searchId}", [
            'percentage' => 0,
            'message' => 'En cola...',
            'status' => 'queued',
            'timestamp' => now()->toISOString(),
        ], 3600);

        SearchExternalApisJob::dispatch($searchId, $searchTerm, $sources, $targetLanguage);

        return response()->json([
            'search_id' => $searchId,
            'message' => 'Búsqueda iniciada',
            'sources' => $sources
        ]);
    }

    /**
     * Obtener progreso de búsqueda asíncrona
     */
    public function getSearchProgress(string $searchId)
    {
        $progress = Cache::get("search_progress_{$searchId}");

        if (!$progress) {
            return response()->json([
                'error' => 'Búsqueda no encontrada o expirada'
            ], 404);
        }

        return response()->json($progress);
    }

    /**
     * Obtener resultados de búsqueda asíncrona
     */
    public function getSearchResults(string $searchId)
    {
        $results = Cache::get("search_results_{$searchId}");

        if (!is_array($results)) {
            return response()->json([
                'error' => 'Resultados no encontrados o expirados'
            ], 404);
        }

        return response()->json($results);
    }

    /**
     * Vista para búsquedas asíncronas
     */
    public function buscarAsyncView()
    {
        return view('Search.async-search');
    }

    /**
     * Método de prueba para verificar APIs (ruta disponible solo en entorno local)
     */
    public function testApis()
    {
        $results = [];

        foreach (['gutenberg' => 'shakespeare', 'pubmed' => 'cancer', 'pmc' => 'medicine'] as $source => $term) {
            $result = $this->searchService->search($source, $term);
            $results[$source] = [
                'success' => $result['success'],
                'count' => count($result['results']),
                'error' => $result['error'] ?? null,
                'sample' => array_slice($result['results'], 0, 2),
            ];
        }

        return response()->json($results);
    }

    /**
     * Método de prueba para búsqueda asíncrona (ruta disponible solo en entorno local)
     */
    public function testAsyncSearch(Request $request)
    {
        $searchId = Str::uuid()->toString();
        $searchTerm = (string) $request->query('q', 'shakespeare');
        $sources = array_values(array_intersect(
            (array) $request->query('sources', ['gutenberg']),
            LibrarySearchService::SOURCES
        )) ?: ['gutenberg'];

        SearchExternalApisJob::dispatch($searchId, $searchTerm, $sources, 'es');

        return response()->json([
            'search_id' => $searchId,
            'message' => 'Búsqueda de prueba iniciada',
            'sources' => $sources,
            'check_progress' => "/search/progress/{$searchId}",
            'check_results' => "/search/results/{$searchId}"
        ]);
    }

    /**
     * Búsqueda normal: consulta las tres fuentes y muestra los resultados paginados.
     */
    public function resultados(Request $request)
    {
        $validator = Validator::make($request->query(), [
            'q' => 'required|string|min:2|max:200',
        ], $this->validationMessages());

        if ($validator->fails()) {
            return redirect()->route('search.buscar')->withErrors($validator)->withInput();
        }

        $query = trim($request->query('q'));

        $pageNames = ['gutenberg' => 'page', 'pmc' => 'pmc_page', 'pubmed' => 'pubmed_page'];
        $paginators = [];
        $errors = [];
        $terms = [];

        foreach ($pageNames as $source => $pageName) {
            $result = $this->searchService->search($source, $query);

            if (!$result['success']) {
                $errors[$source] = $result['error'];
            }
            foreach ($result['terms'] ?? [] as $term) {
                $terms[mb_strtolower($term)] = $term;
            }

            $paginator = $this->paginate($result['results'], $pageName, $request);

            // Solo se traducen los títulos de la página que se muestra.
            $paginator->setCollection(collect(
                $this->searchService->translateTitles($paginator->items(), $source)
            ));

            $paginators[$source] = $paginator;
        }

        return view('Search.results', [
            'query' => $query,
            'gutenberg' => $paginators['gutenberg'],
            'pubmedResults' => $paginators['pubmed'],
            'pmcResults' => $paginators['pmc'],
            'errores' => $errors,
            'terminos' => array_values($terms),
            'traduccionFallida' => $this->searchService->translationFailed(),
        ]);
    }

    /**
     * Ver un recurso (libro o artículo) con su contenido.
     */
    public function ver(string $fuente, string $id)
    {
        try {
            return match ($fuente) {
                'gutenberg' => $this->verGutenberg((int) $id),
                'pubmed' => $this->verPubMed($id),
                'pmc' => $this->verPMC($id),
                default => abort(404),
            };
        } catch (ExternalApiException $e) {
            if ($e->getCode() === 404) {
                abort(404, 'Recurso no encontrado');
            }

            Log::warning('Resource view failed', [
                'fuente' => $fuente,
                'id' => $id,
                'error' => $e->getMessage(),
            ]);

            return response()->view('Search.view', [
                'contenido' => '',
                'mensaje' => 'La fuente del recurso no está disponible en este momento. Intenta nuevamente en unos minutos.',
            ], 503);
        }
    }

    protected function verGutenberg(int $id)
    {
        $book = $this->apiService->getGutenbergBook($id)['book'];

        $titulo = $book['title'] ?? '';
        $idioma = $book['languages'][0] ?? '';
        $contenido = '';
        $mensaje = null;

        // La URL del texto sale de los datos del libro, nunca de la petición.
        $textUrl = $this->apiService->gutenbergTextUrl($book);

        if (!$textUrl) {
            $mensaje = 'Este libro no tiene versión en texto plano en Project Gutenberg.';
        } else {
            try {
                $contenido = $this->apiService->getBookContent($textUrl)['content'];
            } catch (ExternalApiException $e) {
                $mensaje = 'No se pudo descargar el texto del libro en este momento. Intenta nuevamente en unos minutos.';
            }
        }

        return view('Search.view', [
            'contenido' => $contenido,
            'mensaje' => $mensaje,
            'titulo' => $titulo,
            'titulo_traducido' => $this->traducirTitulo($titulo, $idioma ?: null),
            'autores' => array_values(array_filter(array_column($book['authors'] ?? [], 'name'))),
            'temas' => $book['subjects'] ?? [],
            'idioma' => $idioma,
            'descargas' => $book['download_count'] ?? 0,
            'enlace_original' => "https://www.gutenberg.org/ebooks/{$id}",
        ]);
    }

    protected function verPubMed(string $id)
    {
        $response = $this->apiService->getPubMedArticle($id);

        if (!$response['success']) {
            abort(404, 'Artículo no encontrado');
        }

        $article = $response['article'];

        return view('Search.view', [
            'contenido' => $article['abstract'],
            'mensaje' => $article['abstract'] === '' ? 'No hay resumen disponible para este artículo.' : null,
            'titulo' => $article['title'],
            'titulo_traducido' => $this->traducirTitulo($article['title'], 'en'),
            'autores' => $article['authors'],
            'year' => $article['year'],
            'doi' => $article['doi'],
            'institucion' => $article['institution'],
            'idioma_contenido' => 'en',
            'enlace_original' => "https://pubmed.ncbi.nlm.nih.gov/{$id}/",
        ]);
    }

    protected function verPMC(string $id)
    {
        $response = $this->apiService->getPMCArticle($id);

        if (!$response['success']) {
            abort(404, 'Artículo no encontrado');
        }

        $article = $response['article'];
        $contenido = trim($article['abstract'] . "\n\n" . $article['content']);

        $aviso = null;
        if ($contenido !== '' && $article['content'] === '') {
            $aviso = 'PMC no ofrece el texto completo de este artículo a través de su API; se muestra solo el resumen.';
        }

        return view('Search.view', [
            'contenido' => $contenido,
            'mensaje' => $contenido === '' ? 'No se pudo obtener el contenido de este artículo.' : null,
            'aviso' => $aviso,
            'titulo' => $article['title'],
            'titulo_traducido' => $this->traducirTitulo($article['title'], null),
            'autores' => $article['authors'],
            'year' => $article['year'],
            'doi' => $article['doi'],
            'enlace_original' => 'https://pmc.ncbi.nlm.nih.gov/articles/PMC' . preg_replace('/^PMC/i', '', $id) . '/',
        ]);
    }

    /**
     * Traduce un fragmento de texto al español (lo llama el lector por AJAX).
     *
     * Recibe solo el fragmento en "texto" y, opcionalmente, el idioma de
     * origen en "origen". Si no se indica, se detecta y se devuelve para que
     * el lector lo reutilice en los fragmentos siguientes.
     */
    public function traducirAjax(Request $request)
    {
        $texto = $request->input('texto');
        $origen = $request->input('origen');

        if (!is_string($texto) || trim($texto) === '') {
            return response()->json(['error' => 'No se proporcionó texto para traducir'], 400);
        }

        // Compatibilidad con el formato anterior (texto completo + rango).
        if ($request->has('inicio') || $request->has('fin')) {
            $inicio = max(0, (int) $request->input('inicio', 0));
            $longitud = (int) $request->input('fin', $inicio + 2000) - $inicio;

            if ($longitud <= 0) {
                return response()->json(['error' => 'Parámetros de rango inválidos'], 400);
            }

            $texto = mb_substr($texto, $inicio, $longitud);
        }

        if (mb_strlen($texto) > self::MAX_FRAGMENT_LENGTH) {
            return response()->json(['error' => 'Texto demasiado largo para traducir'], 413);
        }

        if (!is_string($origen) || !preg_match('/^[a-z]{2,3}(-[A-Za-z]{2,4})?$/', $origen)) {
            $origen = null;
        }

        try {
            $origen = $origen ?: $this->translationService->detectLanguage(mb_substr($texto, 0, 1000));

            return response()->json([
                'traducido' => $this->translationService->translate($texto, 'es', $origen),
                'origen' => $origen,
            ]);

        } catch (TranslationServiceException $e) {
            Log::warning('AJAX translation failed', [
                'error' => $e->getMessage(),
                'source_language' => $e->getSourceLanguage(),
                'target_language' => $e->getTargetLanguage(),
                'text_length' => $e->getTextLength()
            ]);

            $errorMessage = match($e->getCode()) {
                503 => 'Servicio de traducción no disponible temporalmente',
                408 => 'Tiempo de espera agotado para la traducción',
                413 => 'Texto demasiado largo para traducir',
                400 => 'Idioma no soportado',
                default => 'Error en el servicio de traducción'
            };

            $status = in_array($e->getCode(), [400, 408, 413, 422, 503], true) ? $e->getCode() : 500;

            return response()->json(['error' => $errorMessage], $status);

        } catch (\Exception $e) {
            Log::error('AJAX translation unexpected error', [
                'error' => $e->getMessage(),
                'text_length' => mb_strlen($texto),
            ]);

            return response()->json(['error' => 'Error inesperado en la traducción'], 500);
        }
    }

    /**
     * Traduce un título al español. Devuelve '' si no hace falta o no se puede.
     */
    protected function traducirTitulo(string $titulo, ?string $idioma): string
    {
        if (trim($titulo) === '' || $idioma === 'es') {
            return '';
        }

        try {
            $traducido = $this->translationService->translate($titulo, 'es', $idioma);
        } catch (TranslationServiceException $e) {
            return '';
        }

        return $traducido === $titulo ? '' : $traducido;
    }

    /**
     * Pagina una lista de resultados conservando el resto de parámetros de la URL.
     */
    protected function paginate(array $items, string $pageName, Request $request): LengthAwarePaginator
    {
        $total = count($items);
        $lastPage = max(1, (int) ceil($total / self::PER_PAGE));
        $page = min(max(1, (int) $request->query($pageName, 1)), $lastPage);

        return new LengthAwarePaginator(
            array_slice($items, ($page - 1) * self::PER_PAGE, self::PER_PAGE),
            $total,
            self::PER_PAGE,
            $page,
            [
                'path' => url()->current(),
                'query' => $request->except($pageName),
                'pageName' => $pageName,
            ]
        );
    }

    protected function validationMessages(): array
    {
        return [
            'q.required' => 'Escribe un término de búsqueda.',
            'q.string' => 'El término de búsqueda no es válido.',
            'q.min' => 'El término de búsqueda debe tener al menos 2 caracteres.',
            'q.max' => 'El término de búsqueda no puede superar los 200 caracteres.',
            'sources.min' => 'Selecciona al menos una fuente de búsqueda.',
            'sources.*.in' => 'La fuente de búsqueda seleccionada no es válida.',
            'lang.in' => 'El idioma seleccionado no es válido.',
        ];
    }
}
