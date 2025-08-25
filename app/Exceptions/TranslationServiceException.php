<?php

namespace App\Exceptions;

use Exception;

class TranslationServiceException extends Exception
{
    protected $sourceLanguage;
    protected $targetLanguage;
    protected $textLength;

    public function __construct(
        string $message = "", 
        string $sourceLanguage = "", 
        string $targetLanguage = "", 
        int $textLength = 0, 
        int $code = 0, 
        Exception $previous = null
    ) {
        parent::__construct($message, $code, $previous);
        $this->sourceLanguage = $sourceLanguage;
        $this->targetLanguage = $targetLanguage;
        $this->textLength = $textLength;
    }

    public function getSourceLanguage(): string
    {
        return $this->sourceLanguage;
    }

    public function getTargetLanguage(): string
    {
        return $this->targetLanguage;
    }

    public function getTextLength(): int
    {
        return $this->textLength;
    }

    /**
     * Crear excepción para servicio de traducción no disponible
     */
    public static function serviceUnavailable(): self
    {
        return new self("Translation service is not available", "", "", 0, 503);
    }

    /**
     * Crear excepción para idioma no soportado
     */
    public static function unsupportedLanguage(string $language): self
    {
        return new self("Language '{$language}' is not supported", $language, "", 0, 400);
    }

    /**
     * Crear excepción para texto demasiado largo
     */
    public static function textTooLong(int $length, int $maxLength = 10000): self
    {
        return new self("Text is too long ({$length} chars). Maximum allowed: {$maxLength}", "", "", $length, 413);
    }

    /**
     * Crear excepción para timeout de traducción
     */
    public static function translationTimeout(string $sourceLanguage, string $targetLanguage, int $textLength): self
    {
        return new self(
            "Translation timeout from {$sourceLanguage} to {$targetLanguage}", 
            $sourceLanguage, 
            $targetLanguage, 
            $textLength, 
            408
        );
    }
}