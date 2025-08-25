<?php

namespace App\Exceptions;

use Exception;

class ExternalApiException extends Exception
{
    protected $service;
    protected $context;

    public function __construct(string $message = "", string $service = "", array $context = [], int $code = 0, Exception $previous = null)
    {
        parent::__construct($message, $code, $previous);
        $this->service = $service;
        $this->context = $context;
    }

    public function getService(): string
    {
        return $this->service;
    }

    public function getContext(): array
    {
        return $this->context;
    }

    /**
     * Crear excepción para timeout de conexión
     */
    public static function connectionTimeout(string $service, array $context = []): self
    {
        return new self("Connection timeout for {$service} service", $service, $context, 408);
    }

    /**
     * Crear excepción para servicio no disponible
     */
    public static function serviceUnavailable(string $service, array $context = []): self
    {
        return new self("Service {$service} is temporarily unavailable", $service, $context, 503);
    }

    /**
     * Crear excepción para respuesta inválida
     */
    public static function invalidResponse(string $service, array $context = []): self
    {
        return new self("Invalid response from {$service} service", $service, $context, 502);
    }

    /**
     * Crear excepción para límite de rate excedido
     */
    public static function rateLimitExceeded(string $service, array $context = []): self
    {
        return new self("Rate limit exceeded for {$service} service", $service, $context, 429);
    }
}