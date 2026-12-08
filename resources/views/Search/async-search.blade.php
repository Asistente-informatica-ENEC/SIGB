<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Búsqueda Avanzada - Recursos Virtuales</title>
    <link rel="icon" href="{{ asset('images/icono.ico') }}" type="image/png">
    <script src="https://cdn.tailwindcss.com"></script>
    <script src="https://js.pusher.com/8.2.0/pusher.min.js"></script>
    <meta name="csrf-token" content="{{ csrf_token() }}">
</head>
<body class="bg-sky-200 min-h-screen flex flex-col" style="background-image: url('{{ asset('images/fondo.jpeg') }}'); background-size: cover; background-position: center; background-repeat: no-repeat; background-attachment: fixed;">
    <div class="container mx-auto px-4 py-8 flex-grow">
        <!-- Header -->
        <div class="text-center mb-8">
            <h1 class="text-4xl font-bold text-gray-800 mb-2">Búsqueda Avanzada de Recursos</h1>
            <p class="text-gray-600">Búsqueda simultánea en múltiples fuentes académicas</p>
        </div>

        <!-- Formulario de búsqueda -->
        <div class="max-w-4xl mx-auto mb-8">
            <div class="bg-white rounded-lg shadow-lg p-6">
                <form id="search-form" class="space-y-4">
                    <div>
                        <label for="search-term" class="block text-sm font-medium text-gray-700 mb-2">
                            Término de búsqueda
                        </label>
                        <input 
                            type="text" 
                            id="search-term" 
                            name="q" 
                            required 
                            minlength="2" 
                            maxlength="500"
                            class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-transparent"
                            placeholder="Ingresa tu término de búsqueda..."
                        >
                    </div>

                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-2">
                            Fuentes de búsqueda
                        </label>
                        <div class="flex flex-wrap gap-4">
                            <label class="flex items-center">
                                <input type="checkbox" name="sources[]" value="gutenberg" checked class="mr-2">
                                <span class="text-sm">Project Gutenberg (Libros)</span>
                            </label>
                            <label class="flex items-center">
                                <input type="checkbox" name="sources[]" value="pubmed" checked class="mr-2">
                                <span class="text-sm">PubMed (Artículos médicos)</span>
                            </label>
                            <label class="flex items-center">
                                <input type="checkbox" name="sources[]" value="pmc" checked class="mr-2">
                                <span class="text-sm">PMC (Artículos científicos)</span>
                            </label>
                        </div>
                    </div>

                    <div>
                        <label for="target-lang" class="block text-sm font-medium text-gray-700 mb-2">
                            Idioma de resultados
                        </label>
                        <select id="target-lang" name="lang" class="px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500">
                            <option value="es">Español</option>
                            <option value="en">English</option>
                            <option value="fr">Français</option>
                            <option value="de">Deutsch</option>
                        </select>
                    </div>

                    <div class="flex space-x-4">
                        <button 
                            type="submit" 
                            id="search-btn"
                            class="flex-1 bg-blue-600 text-white py-3 px-6 rounded-lg hover:bg-blue-700 transition-colors font-medium"
                        >
                            <span id="search-btn-text">Iniciar Búsqueda</span>
                            <span id="search-btn-loading" class="hidden">
                                <svg class="animate-spin -ml-1 mr-3 h-5 w-5 text-white inline" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                                    <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                                    <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
                                </svg>
                                Buscando...
                            </span>
                        </button>
                        
                    </div>
                </form>
            </div>
        </div>

        <!-- Progreso de búsqueda -->
        <div id="search-progress" class="max-w-4xl mx-auto mb-8 hidden">
            <div class="bg-white rounded-lg shadow-lg p-6">
                <div class="flex items-center justify-between mb-4">
                    <h3 class="text-lg font-semibold text-gray-800">Progreso de búsqueda</h3>
                    <button id="cancel-search" class="text-red-600 hover:text-red-800 text-sm">
                        Cancelar
                    </button>
                </div>
                
                <div class="mb-4">
                    <div class="flex items-center justify-between mb-2">
                        <span class="text-sm font-medium text-gray-700">Progreso general</span>
                        <span id="progress-percentage" class="text-sm font-medium text-gray-700">0%</span>
                    </div>
                    <div class="w-full bg-gray-200 rounded-full h-3">
                        <div id="progress-bar" class="bg-blue-600 h-3 rounded-full transition-all duration-500" style="width: 0%"></div>
                    </div>
                </div>
                
                <p id="progress-message" class="text-sm text-gray-600">Iniciando búsqueda...</p>
                
                <!-- Estado por fuente -->
                <div id="sources-status" class="mt-4 space-y-2">
                    <!-- Se llenará dinámicamente -->
                </div>
            </div>
        </div>

        <!-- Resultados -->
        <div id="search-results" class="max-w-6xl mx-auto hidden">
            <div class="bg-white rounded-lg shadow-lg p-6">
                <h3 class="text-xl font-semibold text-gray-800 mb-6">Resultados de búsqueda</h3>
                
                <!-- Tabs para diferentes fuentes -->
                <div class="border-b border-gray-200 mb-6">
                    <nav class="-mb-px flex space-x-8" id="results-tabs">
                        <!-- Se llenará dinámicamente -->
                    </nav>
                </div>
                
                <!-- Contenido de tabs -->
                <div id="results-content">
                    <!-- Se llenará dinámicamente -->
                </div>
            </div>
        </div>

        <!-- Error display -->
        <div id="error-display" class="max-w-4xl mx-auto hidden">
            <div class="bg-red-50 border border-red-200 rounded-lg p-4">
                <div class="flex">
                    <svg class="w-5 h-5 text-red-400 mr-3 mt-0.5" fill="currentColor" viewBox="0 0 20 20">
                        <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zM8.707 7.293a1 1 0 00-1.414 1.414L8.586 10l-1.293 1.293a1 1 0 101.414 1.414L10 11.414l1.293 1.293a1 1 0 001.414-1.414L11.414 10l1.293-1.293a1 1 0 00-1.414-1.414L10 8.586 8.707 7.293z" clip-rule="evenodd"></path>
                    </svg>
                    <div>
                        <h3 class="text-sm font-medium text-red-800">Error en la búsqueda</h3>
                        <p id="error-message" class="text-sm text-red-700 mt-1"></p>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Footer profesional -->
    <footer class="bg-white border-t border-gray-200 py-6 mt-auto">
        <div class="max-w-4xl mx-auto px-6">
            <div class="text-center">
                <div class="flex items-center justify-center space-x-6 mb-3">
                    <div class="flex items-center space-x-2">
                        <svg class="w-5 h-5 text-blue-600" fill="currentColor" viewBox="0 0 20 20">
                            <path d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                        </svg>
                        <span class="text-sm font-medium text-gray-700">Project Gutenberg</span>
                    </div>
                    <div class="flex items-center space-x-2">
                        <svg class="w-5 h-5 text-green-600" fill="currentColor" viewBox="0 0 20 20">
                            <path d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                        </svg>
                        <span class="text-sm font-medium text-gray-700">PMC (PubMed Central)</span>
                    </div>
                    <div class="flex items-center space-x-2">
                        <svg class="w-5 h-5 text-green-600" fill="currentColor" viewBox="0 0 20 20">
                            <path d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                        </svg>
                        <span class="text-sm font-medium text-gray-700">PubMed</span>
                    </div>
                </div>
                <p class="text-gray-600 text-sm">
                     <strong class="text-gray-800">Escuela Nacional de Enfermería de Cobán e INDAPSV</strong>
                </p>
                <p class="text-gray-500 text-xs mt-2">
                    2025 - Biblioteca Virtual ENEC
                </p>
            </div>
        </div>
    </footer>

    <script>
        class AsyncSearch {
            constructor() {
                this.searchId = null;
                this.pusher = null;
                this.channel = null;
                this.results = {};
                this.isSearching = false;
                
                this.initializeElements();
                this.bindEvents();
                this.initializePusher();
            }

            initializeElements() {
                this.form = document.getElementById('search-form');
                this.searchBtn = document.getElementById('search-btn');
                this.searchBtnText = document.getElementById('search-btn-text');
                this.searchBtnLoading = document.getElementById('search-btn-loading');
                this.progressContainer = document.getElementById('search-progress');
                this.progressBar = document.getElementById('progress-bar');
                this.progressPercentage = document.getElementById('progress-percentage');
                this.progressMessage = document.getElementById('progress-message');
                this.sourcesStatus = document.getElementById('sources-status');
                this.resultsContainer = document.getElementById('search-results');
                this.resultsTabs = document.getElementById('results-tabs');
                this.resultsContent = document.getElementById('results-content');
                this.errorDisplay = document.getElementById('error-display');
                this.errorMessage = document.getElementById('error-message');
                this.cancelBtn = document.getElementById('cancel-search');
            }

            bindEvents() {
                this.form.addEventListener('submit', (e) => this.handleSubmit(e));
                this.cancelBtn.addEventListener('click', () => this.cancelSearch());
                
                // Manejar navegación del navegador
                window.addEventListener('pageshow', (e) => {
                    // Si la página se carga desde el cache (botón atrás)
                    if (e.persisted) {
                        this.resetSearchState();
                    }
                });
                
                // Resetear estado al cargar la página
                window.addEventListener('load', () => {
                    this.resetSearchState();
                });
                
                // Limpiar estado antes de salir de la página
                window.addEventListener('beforeunload', () => {
                    this.cleanupBeforeUnload();
                });
                
                // Botón de prueba
                const testBtn = document.getElementById('test-btn');
                if (testBtn) {
                    testBtn.addEventListener('click', () => this.runQuickTest());
                }
            }

            initializePusher() {
                // Configurar Pusher para WebSockets (opcional)
                // this.pusher = new Pusher('your-pusher-key', {
                //     cluster: 'your-cluster'
                // });
            }

            async handleSubmit(e) {
                e.preventDefault();
                
                if (this.isSearching) return;
                
                const formData = new FormData(this.form);
                const searchData = {
                    q: formData.get('q'),
                    sources: formData.getAll('sources[]'),
                    lang: formData.get('lang')
                };

                if (searchData.sources.length === 0) {
                    this.showError('Selecciona al menos una fuente de búsqueda');
                    return;
                }

                try {
                    this.startSearch();
                    const response = await this.initiateSearch(searchData);
                    this.searchId = response.search_id;
                    this.searchStartedAt = Date.now();
                    this.setupSourcesStatus(searchData.sources);
                    this.pollProgress();
                } catch (error) {
                    this.showError(error.message);
                    this.stopSearch();
                }
            }

            async initiateSearch(searchData) {
                const response = await fetch('/search/async', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content
                    },
                    body: JSON.stringify(searchData)
                });

                if (!response.ok) {
                    let error = {};
                    try {
                        error = await response.json();
                    } catch (e) {
                        error = {};
                    }
                    const fallback = response.status === 429
                        ? 'Demasiadas búsquedas seguidas. Espera un momento.'
                        : 'Error al iniciar búsqueda';
                    throw new Error(error.message || fallback);
                }

                return response.json();
            }

            startSearch() {
                this.isSearching = true;
                this.searchBtnText.classList.add('hidden');
                this.searchBtnLoading.classList.remove('hidden');
                this.searchBtn.disabled = true;
                this.progressContainer.classList.remove('hidden');
                this.resultsContainer.classList.add('hidden');
                this.errorDisplay.classList.add('hidden');
            }

            stopSearch() {
                console.log('Stopping search...');
                this.isSearching = false;
                this.searchBtnText.classList.remove('hidden');
                this.searchBtnLoading.classList.add('hidden');
                this.searchBtn.disabled = false;
            }

            setupSourcesStatus(sources) {
                this.sourcesStatus.innerHTML = '';
                sources.forEach(source => {
                    const sourceDiv = document.createElement('div');
                    sourceDiv.className = 'flex items-center justify-between p-2 bg-gray-50 rounded';
                    sourceDiv.innerHTML = `
                        <span class="text-sm font-medium">${this.getSourceName(source)}</span>
                        <span id="status-${source}" class="text-sm text-gray-500">Esperando...</span>
                    `;
                    this.sourcesStatus.appendChild(sourceDiv);
                });
            }

            async pollProgress() {
                if (!this.searchId || !this.isSearching) return;

                // Tiempo máximo de espera: el job tiene 120 s, más margen de cola.
                const elapsed = Date.now() - this.searchStartedAt;
                if (elapsed > 180000) {
                    this.failSearch('La búsqueda está tardando demasiado. Intenta nuevamente en unos minutos.');
                    return;
                }

                let progress = null;
                try {
                    const response = await fetch(`/search/progress/${this.searchId}`, {
                        headers: { 'Accept': 'application/json' }
                    });

                    if (response.ok) {
                        progress = await response.json();
                    } else if (response.status === 404) {
                        this.failSearch('La búsqueda expiró o no existe. Inicia una nueva búsqueda.');
                        return;
                    }
                } catch (error) {
                    console.error('Error polling progress:', error);
                }

                if (!this.isSearching) return;

                if (progress) {
                    this.updateProgress(progress);

                    if (progress.status === 'failed') {
                        this.failSearch(progress.message || 'La búsqueda falló inesperadamente.');
                        return;
                    }

                    if (progress.percentage >= 100) {
                        this.loadResults();
                        return;
                    }

                    // Sigue "en cola" tras 20 s: no hay ningún worker procesando búsquedas.
                    if (progress.status === 'queued' && elapsed > 20000) {
                        this.failSearch('El procesador de búsquedas no está activo. Usa la búsqueda rápida o avisa al administrador.');
                        return;
                    }
                }

                setTimeout(() => this.pollProgress(), progress ? 1000 : 2000);
            }

            failSearch(message) {
                this.showError(message);
                this.stopSearch();
                this.progressContainer.classList.add('hidden');
            }

            // Escapa texto que viene de las APIs externas antes de insertarlo como HTML.
            esc(value) {
                return String(value ?? '').replace(/[&<>"']/g, (c) => ({
                    '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
                }[c]));
            }

            updateProgress(progress) {
                this.progressBar.style.width = progress.percentage + '%';
                this.progressPercentage.textContent = progress.percentage + '%';
                this.progressMessage.textContent = progress.message;

                const labels = {
                    pending: ['Esperando...', 'text-gray-500'],
                    searching: ['Buscando...', 'text-blue-600'],
                    done: ['Listo', 'text-green-600'],
                    error: ['No disponible', 'text-red-600'],
                };
                Object.entries(progress.sources || {}).forEach(([source, state]) => {
                    const el = document.getElementById(`status-${source}`);
                    if (el && labels[state]) {
                        el.textContent = labels[state][0];
                        el.className = `text-sm ${labels[state][1]}`;
                    }
                });
            }

            async loadResults() {
                try {
                    const response = await fetch(`/search/results/${this.searchId}`);
                    
                    if (response.ok) {
                        const results = await response.json();
                        console.log('Results loaded:', results);
                        this.displayResults(results);
                        this.stopSearch();
                        this.progressContainer.classList.add('hidden');
                    } else {
                        throw new Error('Error al cargar resultados');
                    }
                } catch (error) {
                    console.error('Error loading results:', error);
                    this.showError(error.message);
                    this.stopSearch();
                }
            }

            displayResults(results) {
                this.results = results;
                if (results && typeof results.aviso === 'string') {
                    this.showError(results.aviso);
                }
                this.createResultsTabs();
                this.resultsContainer.classList.remove('hidden');
            }

            createResultsTabs() {
                this.resultsTabs.innerHTML = '';
                this.resultsContent.innerHTML = '';
                
                let firstTab = true;
                const sources = Object.keys(this.results).filter(key => {
                    const value = this.results[key];
                    return key !== 'completed' && value !== null && typeof value === 'object';
                });
                
                console.log('Creating tabs for sources:', sources);
                
                sources.forEach(source => {
                    const sourceData = this.results[source];
                    const resultCount = sourceData.results ? sourceData.results.length : 0;
                    
                    console.log(`Creating tab for ${source} with ${resultCount} results`);
                    
                    // Crear tab
                    const tab = document.createElement('button');
                    tab.className = `py-2 px-4 text-sm font-medium border-b-2 ${firstTab ? 'border-blue-500 text-blue-600' : 'border-transparent text-gray-500 hover:text-gray-700'}`;
                    tab.innerHTML = `${this.getSourceName(source)} (${resultCount})`;
                    tab.setAttribute('data-source', source);
                    tab.onclick = () => this.showTabContent(source);
                    this.resultsTabs.appendChild(tab);
                    
                    // Crear contenido
                    const content = document.createElement('div');
                    content.id = `content-${source}`;
                    content.className = firstTab ? 'block' : 'hidden';
                    content.innerHTML = this.renderSourceResults(source, sourceData);
                    this.resultsContent.appendChild(content);
                    
                    console.log(`Created content div with id: content-${source}`);
                    
                    firstTab = false;
                });
                
                console.log('Tabs created. Total tabs:', sources.length);
            }

            showTabContent(activeSource) {
                console.log('Switching to tab:', activeSource);
                
                // Actualizar tabs
                this.resultsTabs.querySelectorAll('button').forEach(tab => {
                    const isActive = tab.getAttribute('data-source') === activeSource;
                    tab.className = `py-2 px-4 text-sm font-medium border-b-2 ${
                        isActive 
                            ? 'border-blue-500 text-blue-600' 
                            : 'border-transparent text-gray-500 hover:text-gray-700'
                    }`;
                });
                
                // Mostrar contenido - ser más específico con el selector
                this.resultsContent.querySelectorAll('[id^="content-"]').forEach(content => {
                    content.classList.add('hidden');
                });
                
                const targetContent = document.getElementById(`content-${activeSource}`);
                if (targetContent) {
                    targetContent.classList.remove('hidden');
                    console.log('Showing content for:', activeSource);
                } else {
                    console.error('Content not found for:', activeSource);
                }
            }

            renderSourceResults(source, data) {
                console.log(`Rendering results for ${source}:`, data);
                
                if (!data || !data.success) {
                    return `
                        <div class="text-center py-8">
                            <div class="text-red-500 mb-2">
                                <svg class="w-12 h-12 mx-auto" fill="currentColor" viewBox="0 0 20 20">
                                    <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zM8.707 7.293a1 1 0 00-1.414 1.414L8.586 10l-1.293 1.293a1 1 0 101.414 1.414L10 11.414l1.293 1.293a1 1 0 001.414-1.414L11.414 10l1.293-1.293a1 1 0 00-1.414-1.414L10 8.586 8.707 7.293z" clip-rule="evenodd"></path>
                                </svg>
                            </div>
                            <p class="text-gray-600">Error al buscar en ${this.getSourceName(source)}</p>
                            <p class="text-sm text-gray-500 mt-1">${this.esc(data?.error || 'Error desconocido')}</p>
                        </div>
                    `;
                }

                if (!data.results || data.results.length === 0) {
                    return `
                        <div class="text-center py-8">
                            <div class="text-gray-400 mb-2">
                                <svg class="w-12 h-12 mx-auto" fill="currentColor" viewBox="0 0 20 20">
                                    <path fill-rule="evenodd" d="M3 4a1 1 0 011-1h12a1 1 0 011 1v2a1 1 0 01-1 1H4a1 1 0 01-1-1V4zm0 4a1 1 0 011-1h6a1 1 0 011 1v6a1 1 0 01-1 1H4a1 1 0 01-1-1V8zm8 0a1 1 0 011-1h6a1 1 0 011 1v6a1 1 0 01-1 1h-6a1 1 0 01-1-1V8z" clip-rule="evenodd"></path>
                                </svg>
                            </div>
                            <p class="text-gray-600">No se encontraron resultados en ${this.getSourceName(source)}</p>
                        </div>
                    `;
                }

                return `
                    <div class="space-y-4">
                        ${data.results.map(result => this.renderResult(source, result)).join('')}
                    </div>
                `;
            }

            renderResult(source, result) {
                const title = result.titulo_traducido || result.titulo_original || result.titulo || 'Sin título';
                const originalTitle = result.titulo_original || result.titulo || '';
                
                // Manejar autores según la estructura de cada fuente
                let authors = '';
                if (Array.isArray(result.autores)) {
                    if (result.autores.length > 0) {
                        // Para PubMed/PMC que tienen objetos con 'name'
                        if (typeof result.autores[0] === 'object' && result.autores[0].name) {
                            authors = result.autores.map(a => a.name).join(', ');
                        } else {
                            // Para Gutenberg que tiene strings directos
                            authors = result.autores.join(', ');
                        }
                    }
                } else if (result.autores) {
                    authors = result.autores;
                }
                
                const esc = (value) => this.esc(value);

                return `
                    <div class="border border-gray-200 rounded-lg p-4 hover:shadow-md transition-shadow">
                        <h4 class="font-semibold text-lg text-gray-800 mb-2">${esc(title)}</h4>
                        ${originalTitle && originalTitle !== title ? `<p class="text-sm text-gray-600 mb-2">Título original: ${esc(originalTitle)}</p>` : ''}
                        ${authors ? `<p class="text-sm text-gray-600 mb-2">Autores: ${esc(authors)}</p>` : ''}
                        ${result.fecha_pub ? `<p class="text-sm text-gray-600 mb-2">Fecha: ${esc(result.fecha_pub)}</p>` : ''}
                        ${result.fuente ? `<p class="text-sm text-gray-600 mb-2">Fuente: ${esc(result.fuente)}</p>` : ''}
                        ${result.idioma ? `<p class="text-sm text-gray-600 mb-2">Idioma: ${esc(String(result.idioma).toUpperCase())}</p>` : ''}
                        <div class="flex justify-between items-center mt-3">
                            <span class="text-xs bg-blue-100 text-blue-800 px-2 py-1 rounded">${esc(this.getSourceName(source))}</span>
                            <a href="/public-search/ver/${encodeURIComponent(source)}/${encodeURIComponent(result.id)}"
                               class="text-blue-600 hover:text-blue-800 text-sm font-medium">
                                Ver detalles →
                            </a>
                        </div>
                    </div>
                `;
            }

            getSourceName(source) {
                const names = {
                    'gutenberg': 'Project Gutenberg',
                    'pubmed': 'PubMed',
                    'pmc': 'PMC'
                };
                return names[source] || this.esc(source);
            }

            cancelSearch() {
                this.isSearching = false;
                this.stopSearch();
                this.progressContainer.classList.add('hidden');
            }

            showError(message) {
                this.errorMessage.textContent = message;
                this.errorDisplay.classList.remove('hidden');
            }

            resetSearchState() {
                console.log('Resetting search state...');
                
                // Resetear variables de estado
                this.isSearching = false;
                this.searchId = null;
                this.results = {};
                
                // Resetear UI
                this.searchBtnText.classList.remove('hidden');
                this.searchBtnLoading.classList.add('hidden');
                this.searchBtn.disabled = false;
                
                // Ocultar elementos de progreso y error
                this.progressContainer.classList.add('hidden');
                this.errorDisplay.classList.add('hidden');
                
                // Resetear progreso
                this.progressBar.style.width = '0%';
                this.progressPercentage.textContent = '0%';
                this.progressMessage.textContent = 'Iniciando búsqueda...';
                this.sourcesStatus.innerHTML = '';
                
                console.log('Search state reset complete');
            }

            cleanupBeforeUnload() {
                // Cancelar cualquier búsqueda en progreso
                if (this.isSearching) {
                    this.isSearching = false;
                    console.log('Search cancelled due to page unload');
                }
            }

            runQuickTest() {
                console.log('Running quick test...');
                
                // Resetear estado primero
                this.resetSearchState();
                
                // Datos de prueba
                const testResults = {
                    "gutenberg": {
                        "success": true,
                        "results": [],
                        "count": 0,
                        "source": "gutenberg"
                    },
                    "pubmed": {
                        "success": true,
                        "results": [
                            {
                                "id": "123",
                                "titulo": "Test Article",
                                "titulo_traducido": "Artículo de Prueba",
                                "autores": [{"name": "Test Author"}],
                                "fuente": "Test Journal",
                                "fecha_pub": "2025",
                                "source": "pubmed"
                            }
                        ],
                        "source": "pubmed"
                    },
                    "pmc": {
                        "success": true,
                        "results": [
                            {
                                "id": "456",
                                "titulo": "PMC Test Article",
                                "titulo_traducido": "Artículo PMC de Prueba",
                                "autores": [{"name": "PMC Author"}],
                                "fuente": "PMC Journal",
                                "fecha_pub": "2025",
                                "source": "pmc"
                            }
                        ],
                        "source": "pmc"
                    }
                };
                
                // Mostrar resultados de prueba
                this.displayResults(testResults);
            }
        }

        // Inicializar cuando el DOM esté listo
        document.addEventListener('DOMContentLoaded', () => {
            new AsyncSearch();
        });
    </script>
</body>
</html>