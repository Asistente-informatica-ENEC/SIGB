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

// Rutas públicas para consulta de libros
Route::get('/search', [PublicSearchController::class, 'buscar'])->name('search.buscar');
Route::get('/search/results', [PublicSearchController::class, 'resultados'])->name('search.resultados');
Route::get('/public-search/ver/{fuente}/{id}', [PublicSearchController::class, 'ver'])->name('public-search.ver');
Route::post('/public-search/traducir', [PublicSearchController::class, 'traducirAjax'])->name('public-search.traducir');

// Rutas para búsquedas asíncronas
Route::get('/search/async', [PublicSearchController::class, 'buscarAsyncView'])->name('search.async');
Route::post('/search/async', [PublicSearchController::class, 'buscarAsync'])->name('search.async.start');
Route::get('/search/progress/{searchId}', [PublicSearchController::class, 'getSearchProgress'])->name('search.progress');
Route::get('/search/results/{searchId}', [PublicSearchController::class, 'getSearchResults'])->name('search.results');

// Rutas de prueba
Route::get('/test-apis', [PublicSearchController::class, 'testApis'])->name('test.apis');
Route::get('/test-async-search', [PublicSearchController::class, 'testAsyncSearch'])->name('test.async');
