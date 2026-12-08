<?php


use Illuminate\Support\Facades\Route;
use App\Models\Loan;
use Barryvdh\DomPDF\Facade\Pdf;
use App\Http\Controllers\PublicSearchController;
/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "web" middleware group. Make something great!
|
*/

Route::get('/', function () {
    return view('welcome');

});

Route::get('/admin-redirect', function () {
    return redirect('/admin');

});

// Biblioteca virtual: rutas públicas. Cada una dispara consultas a APIs
// externas o al traductor, así que todas llevan límite de peticiones por IP.
// Los límites son holgados porque un aula entera puede salir por la misma IP.
Route::middleware('throttle:120,1,busqueda')->group(function () {
    Route::get('/search', [PublicSearchController::class, 'buscar'])->name('search.buscar');
    Route::get('/search/results', [PublicSearchController::class, 'resultados'])->name('search.resultados');
    Route::get('/public-search/ver/{fuente}/{id}', [PublicSearchController::class, 'ver'])
        ->whereIn('fuente', ['gutenberg', 'pubmed', 'pmc'])
        ->whereNumber('id')
        ->name('public-search.ver');

    // Búsqueda asíncrona
    Route::get('/search/async', [PublicSearchController::class, 'buscarAsyncView'])->name('search.async');
    Route::post('/search/async', [PublicSearchController::class, 'buscarAsync'])->name('search.async.start');
});

// El lector traduce un texto largo fragmento a fragmento, y la búsqueda
// asíncrona consulta su progreso cada segundo: necesitan un límite más alto.
Route::middleware('throttle:600,1,lector')->group(function () {
    Route::post('/public-search/traducir', [PublicSearchController::class, 'traducirAjax'])->name('public-search.traducir');
    Route::get('/search/progress/{searchId}', [PublicSearchController::class, 'getSearchProgress'])
        ->whereUuid('searchId')
        ->name('search.progress');
    Route::get('/search/results/{searchId}', [PublicSearchController::class, 'getSearchResults'])
        ->whereUuid('searchId')
        ->name('search.results');
});

// Rutas de prueba: solo en el entorno local de desarrollo
if (app()->environment('local')) {
    Route::get('/test-apis', [PublicSearchController::class, 'testApis'])->name('test.apis');
    Route::get('/test-async-search', [PublicSearchController::class, 'testAsyncSearch'])->name('test.async');
}
