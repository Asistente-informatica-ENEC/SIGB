#!/bin/bash

# Script para iniciar el worker de búsquedas asíncronas
# Uso: ./start-search-worker.sh

echo "🚀 Iniciando worker de búsquedas asíncronas..."

# Verificar que Laravel esté configurado
if [ ! -f "artisan" ]; then
    echo "❌ Error: No se encontró el archivo artisan. Ejecuta este script desde la raíz del proyecto Laravel."
    exit 1
fi

# Verificar que las migraciones estén ejecutadas
echo "📋 Verificando migraciones..."
php artisan migrate:status

# Limpiar caché de configuración
echo "🧹 Limpiando caché..."
php artisan config:clear
php artisan cache:clear

# Iniciar el worker
echo "⚡ Iniciando worker de cola 'searches'..."
echo "💡 Para detener el worker, presiona Ctrl+C"
echo "📊 Logs se mostrarán en tiempo real..."
echo ""

# Ejecutar el worker con configuración optimizada para búsquedas
php artisan queue:work \
    --queue=searches \
    --timeout=120 \
    --tries=2 \
    --delay=3 \
    --memory=512 \
    --sleep=3 \
    --max-jobs=100 \
    --max-time=3600 \
    --verbose

echo ""
echo "✅ Worker de búsquedas detenido."