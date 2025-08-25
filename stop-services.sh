#!/bin/bash

# Script para detener servicios de la biblioteca virtual

echo "🛑 Deteniendo servicios de la Biblioteca Virtual..."

# Detener worker de colas
if [ -f storage/queue-worker.pid ]; then
    QUEUE_PID=$(cat storage/queue-worker.pid)
    if kill -0 $QUEUE_PID 2>/dev/null; then
        echo "⚙️  Deteniendo worker de colas (PID: $QUEUE_PID)..."
        kill $QUEUE_PID
        rm storage/queue-worker.pid
        echo "✅ Worker de colas detenido"
    else
        echo "ℹ️  Worker de colas ya estaba detenido"
        rm storage/queue-worker.pid
    fi
else
    echo "ℹ️  No se encontró PID del worker de colas"
fi

# Limpiar jobs pendientes (opcional)
read -p "¿Limpiar jobs pendientes en la cola? (y/N): " -n 1 -r
echo
if [[ $REPLY =~ ^[Yy]$ ]]; then
    php artisan queue:clear
    echo "✅ Jobs pendientes limpiados"
fi

echo "🎉 Servicios detenidos correctamente!"