#!/bin/bash

# Script para iniciar servicios necesarios para la biblioteca virtual

echo "🚀 Iniciando servicios de la Biblioteca Virtual..."

# Verificar si LibreTranslate está corriendo
echo "📡 Verificando LibreTranslate..."
if curl -s http://localhost:5001/languages > /dev/null; then
    echo "✅ LibreTranslate está funcionando"
else
    echo "❌ LibreTranslate no está disponible"
    echo "   Ejecuta: docker run -ti --rm -p 5001:5000 libretranslate/libretranslate"
fi

# Verificar base de datos
echo "🗄️  Verificando base de datos..."
php artisan migrate:status > /dev/null 2>&1
if [ $? -eq 0 ]; then
    echo "✅ Base de datos conectada"
else
    echo "❌ Problema con la base de datos"
fi

# Limpiar caché
echo "🧹 Limpiando caché..."
php artisan cache:clear
php artisan config:clear

# Iniciar worker de colas en segundo plano
echo "⚙️  Iniciando worker de colas..."
nohup php artisan queue:work --timeout=120 --sleep=3 --tries=3 > storage/logs/queue-worker.log 2>&1 &
QUEUE_PID=$!
echo "✅ Worker de colas iniciado (PID: $QUEUE_PID)"

# Guardar PID para poder detenerlo después
echo $QUEUE_PID > storage/queue-worker.pid

echo ""
echo "🎉 Servicios iniciados correctamente!"
echo ""
echo "📋 Para detener el worker de colas:"
echo "   kill \$(cat storage/queue-worker.pid)"
echo ""
echo "📋 Para ver logs del worker:"
echo "   tail -f storage/logs/queue-worker.log"
echo ""
echo "📋 Para probar LibreTranslate:"
echo "   php artisan libretranslate:test"