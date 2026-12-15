<?php

namespace NativePdf\Exceptions;

/**
 * The native renderer reported a failure. `errorCode` is the renderer's stable
 * machine-readable code (render_failed, invalid_input, ...).
 */
class RenderException extends NativePdfException
{
    public function __construct(
        string $message,
        public readonly string $errorCode = 'render_failed',
        public readonly ?int $exitCode = null,
        public readonly string $stderr = '',
    ) {
        parent::__construct($message);
    }

    /** Map the renderer's error code to the most specific exception class. */
    public static function fromNative(string $code, string $message, ?int $exitCode, string $stderr): self
    {
        $class = match ($code) {
            'input_too_large' => InputTooLargeException::class,
            'invalid_input', 'usage' => InvalidInputException::class,
            'limit_exceeded' => LimitExceededException::class,
            'asset_denied' => AssetDeniedException::class,
            'timeout' => RenderTimeoutException::class,
            default => self::class,
        };

        return new $class("native-pdf: {$message}", $code, $exitCode, $stderr);
    }
}
