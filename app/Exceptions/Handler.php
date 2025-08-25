<?php

namespace App\Exceptions;

use Illuminate\Foundation\Exceptions\Handler as ExceptionHandler;
use Throwable;

class Handler extends ExceptionHandler
{
    /**
     * The list of the inputs that are never flashed to the session on validation exceptions.
     *
     * @var array<int, string>
     */
    protected $dontFlash = [
        'current_password',
        'password',
        'password_confirmation',
    ];

    /**
     * Register the exception handling callbacks for the application.
     */
    public function register(): void
    {
        $this->reportable(function (Throwable $e) {
            //
        });

        // Manejo específico para ExternalApiException
        $this->renderable(function (ExternalApiException $e, $request) {
            if ($request->expectsJson()) {
                return response()->json([
                    'error' => $e->getMessage(),
                    'service' => $e->getService(),
                    'code' => $e->getCode()
                ], $e->getCode() ?: 500);
            }

            // Para requests web, mostrar mensaje amigable
            $message = match($e->getCode()) {
                408 => 'El servicio externo no responde. Intenta nuevamente.',
                503 => 'El servicio externo no está disponible temporalmente.',
                429 => 'Demasiadas consultas. Espera un momento antes de intentar nuevamente.',
                404 => 'El recurso solicitado no fue encontrado.',
                default => 'Error en el servicio externo. Intenta nuevamente.'
            };

            return back()->with('error', $message);
        });

        // Manejo específico para TranslationServiceException
        $this->renderable(function (TranslationServiceException $e, $request) {
            if ($request->expectsJson()) {
                return response()->json([
                    'error' => $e->getMessage(),
                    'source_language' => $e->getSourceLanguage(),
                    'target_language' => $e->getTargetLanguage(),
                    'text_length' => $e->getTextLength(),
                    'code' => $e->getCode()
                ], $e->getCode() ?: 500);
            }

            // Para requests web, mostrar mensaje amigable
            $message = match($e->getCode()) {
                503 => 'El servicio de traducción no está disponible.',
                408 => 'La traducción está tardando demasiado. Intenta con un texto más corto.',
                413 => 'El texto es demasiado largo para traducir.',
                400 => 'Idioma no soportado para traducción.',
                default => 'Error en el servicio de traducción.'
            };

            return back()->with('warning', $message);
        });
    }
}
