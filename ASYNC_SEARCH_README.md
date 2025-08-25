# Búsquedas Asíncronas - Documentación

## 🚀 Características Implementadas

### ✅ **Búsquedas Verdaderamente Asíncronas**
- **Jobs en cola**: Las búsquedas se ejecutan en segundo plano
- **Progreso en tiempo real**: Actualización visual del progreso
- **Búsqueda paralela**: Múltiples APIs consultadas simultáneamente
- **Resilencia**: Continúa funcionando aunque fallen algunas APIs

### ✅ **Interfaz de Usuario Mejorada**
- **Progreso visual**: Barras de progreso y estado por fuente
- **Resultados en tabs**: Organización clara por fuente de datos
- **Búsqueda cancelable**: Posibilidad de cancelar búsquedas en progreso
- **Manejo de errores**: Mensajes claros para diferentes tipos de error

### ✅ **Optimizaciones de Rendimiento**
- **Cache inteligente**: Resultados cacheados por 1 hora
- **Timeouts configurables**: Evita bloqueos prolongados
- **Reintentos automáticos**: 2 intentos por job fallido
- **Cola dedicada**: Cola 'searches' específica para búsquedas

## 🛠️ Configuración y Uso

### **1. Iniciar Servicios**

```bash
# Opción 1: Comando todo-en-uno (recomendado)
php artisan biblioteca:start

# Opción 2: Script automático
./start-services.sh

# Opción 3: Worker manual
php artisan queue:work --timeout=120

# Opción 4: Solo verificar servicios
php artisan biblioteca:start --check-only
```

### **1.1. Detener Servicios**

```bash
# Detener servicios automáticamente
./stop-services.sh

# O detener worker manualmente con Ctrl+C
```

### **2. Acceder a la Búsqueda Asíncrona**

- **URL**: `/search/async`
- **Desde búsqueda principal**: Botón "Búsqueda Avanzada"

### **3. Configurar Broadcasting (Opcional)**

Para actualizaciones en tiempo real vía WebSockets:

```bash
# Instalar Pusher (si no está instalado)
composer require pusher/pusher-php-server

# Configurar en .env
BROADCAST_DRIVER=pusher
PUSHER_APP_ID=your_app_id
PUSHER_APP_KEY=your_key
PUSHER_APP_SECRET=your_secret
PUSHER_APP_CLUSTER=your_cluster
```

## 📊 Flujo de Búsqueda Asíncrona

### **1. Inicio de Búsqueda**
```
Usuario → Formulario → Controller → Job → Cola
```

### **2. Procesamiento**
```
Worker → Job → APIs Externas → Resultados → Cache
```

### **3. Monitoreo**
```
Frontend → Polling → Progress API → Actualización UI
```

### **4. Finalización**
```
Resultados → Cache → Frontend → Visualización
```

## 🔧 APIs y Endpoints

### **Endpoints de Búsqueda Asíncrona**

| Método | Endpoint | Descripción |
|--------|----------|-------------|
| GET | `/search/async` | Vista de búsqueda asíncrona |
| POST | `/search/async` | Iniciar búsqueda asíncrona |
| GET | `/search/progress/{id}` | Obtener progreso de búsqueda |
| GET | `/search/results/{id}` | Obtener resultados finales |

### **Estructura de Respuesta**

**Inicio de búsqueda:**
```json
{
    "search_id": "uuid-string",
    "message": "Búsqueda iniciada",
    "sources": ["gutenberg", "pubmed", "pmc"]
}
```

**Progreso:**
```json
{
    "percentage": 66.67,
    "message": "Completado: pubmed",
    "timestamp": "2025-08-14T11:52:40.000000Z"
}
```

**Resultados:**
```json
{
    "gutenberg": {
        "success": true,
        "results": [...],
        "count": 150
    },
    "pubmed": {
        "success": true,
        "results": [...]
    },
    "pmc": {
        "success": false,
        "error": "Service timeout"
    }
}
```

## 🎯 Ventajas vs Búsqueda Síncrona

### **Búsqueda Síncrona (Original)**
- ✅ Respuesta inmediata
- ✅ Implementación simple
- ❌ Bloquea el navegador
- ❌ Timeout en APIs lentas
- ❌ Búsquedas secuenciales

### **Búsqueda Asíncrona (Nueva)**
- ✅ No bloquea el navegador
- ✅ Búsquedas paralelas
- ✅ Progreso visual
- ✅ Resilente a fallos
- ✅ Mejor experiencia de usuario
- ❌ Configuración más compleja

## 🐛 Troubleshooting

### **Worker no procesa jobs**
```bash
# Verificar que la tabla jobs existe
php artisan migrate:status

# Limpiar caché
php artisan config:clear
php artisan cache:clear

# Verificar jobs en cola
php artisan queue:monitor searches
```

### **Búsquedas no aparecen**
```bash
# Verificar logs
tail -f storage/logs/laravel.log

# Verificar jobs fallidos
php artisan queue:failed
```

### **Progreso no se actualiza**
- Verificar que el worker esté corriendo
- Comprobar conectividad a APIs externas
- Revisar logs de errores

## 📈 Monitoreo y Métricas

### **Comandos Útiles**
```bash
# Ver jobs en cola
php artisan queue:monitor searches

# Ver jobs fallidos
php artisan queue:failed

# Reintentar jobs fallidos
php artisan queue:retry all

# Limpiar jobs fallidos
php artisan queue:flush
```

### **Logs Importantes**
- `storage/logs/laravel.log`: Logs generales
- Buscar por: `search_id`, `async search`, `SearchExternalApisJob`

## 🔮 Futuras Mejoras

### **Posibles Extensiones**
1. **WebSockets reales**: Pusher/Socket.io para updates instantáneos
2. **Cache distribuido**: Redis para múltiples workers
3. **Métricas avanzadas**: Dashboard de rendimiento
4. **Búsqueda por lotes**: Múltiples términos simultáneos
5. **Filtros avanzados**: Por fecha, tipo, idioma
6. **Exportación**: PDF/Excel de resultados
7. **Historial**: Búsquedas guardadas por usuario

### **Optimizaciones Técnicas**
1. **Circuit breaker**: Para APIs que fallan frecuentemente
2. **Rate limiting**: Control de frecuencia por usuario
3. **Compresión**: Resultados comprimidos en cache
4. **CDN**: Assets estáticos optimizados
5. **Database indexing**: Índices para búsquedas rápidas

## 📝 Notas de Desarrollo

- **Timeout de jobs**: 120 segundos (configurable)
- **Reintentos**: 2 intentos por job
- **Cache TTL**: 1 hora para resultados
- **Cola dedicada**: 'searches' para separar del tráfico general
- **Memoria límite**: 512MB por worker (configurable)

## 🤝 Contribución

Para agregar nuevas fuentes de datos:

1. Extender `SearchExternalApisJob`
2. Agregar método `searchNewSource()`
3. Actualizar frontend para mostrar nueva fuente
4. Agregar tests correspondientes