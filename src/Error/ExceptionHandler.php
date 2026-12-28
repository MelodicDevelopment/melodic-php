<?php

declare(strict_types=1);

namespace Melodic\Error;

use Melodic\Http\Exception\HttpException;
use Melodic\Http\Exception\MethodNotAllowedException;
use Melodic\Http\JsonResponse;
use Melodic\Http\Request;
use Melodic\Http\Response;
use Melodic\Log\LoggerInterface;
use Melodic\Security\SecurityException;
use Melodic\Data\ModelBindingException;
use Melodic\Validation\ValidationException;

class ExceptionHandler
{
    private bool $debug = false;

    /** @var array<class-string<\Throwable>, callable(\Throwable, Request): Response> */
    private array $mappers = [];

    public function __construct(
        private readonly LoggerInterface $logger,
    ) {}

    public function setDebug(bool $debug): void
    {
        $this->debug = $debug;
    }

    /**
     * Register a closure that maps a specific exception class (or its subclasses)
     * to a custom Response. First registered match wins; subclass dispatch via is_a.
     *
     * @param class-string<\Throwable> $exceptionClass
     * @param callable(\Throwable, Request): Response $mapper
     */
    public function registerMapper(string $exceptionClass, callable $mapper): void
    {
        $this->mappers[$exceptionClass] = $mapper;
    }

    public function handle(\Throwable $exception, Request $request): Response
    {
        foreach ($this->mappers as $class => $mapper) {
            if (is_a($exception, $class)) {
                $response = $mapper($exception, $request);

                // Log with the status the mapper chose — a domain exception
                // mapped to 409 is a client error, not a "Server error" 500.
                $this->logException($exception, $response->getStatusCode(), $request);

                return $response;
            }
        }

        $statusCode = $this->resolveStatusCode($exception);

        $this->logException($exception, $statusCode, $request);

        // A ValidationException thrown by application code gets the same
        // body shape as automatic model-binding validation failures.
        if ($exception instanceof ValidationException) {
            return new JsonResponse($exception->result->errors, $statusCode, flags: JSON_INVALID_UTF8_SUBSTITUTE);
        }

        $message = $this->resolveMessage($exception, $statusCode);

        $response = $this->isJsonRequest($request)
            ? $this->buildJsonResponse($exception, $statusCode, $message)
            : $this->buildHtmlResponse($exception, $statusCode, $message);

        // RFC 9110 §15.5.6: a 405 response must advertise the supported methods.
        if ($exception instanceof MethodNotAllowedException && $exception->getAllowedMethods() !== []) {
            $response = $response->withHeader('Allow', implode(', ', $exception->getAllowedMethods()));
        }

        return $response;
    }

    private function resolveStatusCode(\Throwable $e): int
    {
        return match (true) {
            $e instanceof HttpException => $e->getStatusCode(),
            $e instanceof SecurityException => 401,
            $e instanceof \JsonException => 400,
            $e instanceof ValidationException, $e instanceof ModelBindingException => 400,
            default => 500,
        };
    }

    private function resolveMessage(\Throwable $e, int $statusCode): string
    {
        if (!$this->debug) {
            if ($statusCode >= 500) {
                return 'An internal server error occurred.';
            }

            // SecurityException messages describe *why* auth failed (bad
            // audience, expired token, reuse detected, ...) — internal detail
            // a client must not see. HttpException messages are author-written
            // and client-safe, so those pass through.
            if ($e instanceof SecurityException) {
                return 'Authentication failed.';
            }
        }

        return $e->getMessage() ?: $this->defaultStatusMessage($statusCode);
    }

    private function defaultStatusMessage(int $statusCode): string
    {
        return match ($statusCode) {
            400 => 'Bad Request',
            401 => 'Unauthorized',
            403 => 'Forbidden',
            404 => 'Not Found',
            405 => 'Method Not Allowed',
            409 => 'Conflict',
            419 => 'Page Expired',
            422 => 'Unprocessable Entity',
            429 => 'Too Many Requests',
            500 => 'Internal Server Error',
            501 => 'Not Implemented',
            503 => 'Service Unavailable',
            default => 'Error',
        };
    }

    private function logException(\Throwable $e, int $statusCode, Request $request): void
    {
        $context = [
            'status' => $statusCode,
            'method' => $request->method()->value,
            'path' => $request->path(),
        ];

        if ($statusCode >= 500 || $this->debug) {
            // Full exception (stack trace) for server errors.
            $context['exception'] = $e;
        }

        if ($statusCode >= 500) {
            $this->logger->error('Server error: {method} {path} [{status}]', $context);
        } else {
            // Client errors (404s from crawlers, validation failures, ...) are
            // routine: one line with the reason, no stack trace, so they
            // cannot flood the log.
            $context['reason'] = get_class($e) . ': ' . $e->getMessage();
            $this->logger->warning('Client error: {method} {path} [{status}] {reason}', $context);
        }
    }

    private function isJsonRequest(Request $request): bool
    {
        $path = $request->path();

        // Segment-boundary match: /api and /api/... are API paths, /apiary is not.
        return $request->wantsJson()
            || $request->isJson()
            || $path === '/api'
            || str_starts_with($path, '/api/');
    }

    private function buildJsonResponse(\Throwable $e, int $statusCode, string $message): JsonResponse
    {
        $data = ['error' => $message];

        if ($this->debug) {
            $data['exception'] = get_class($e);
            $data['file'] = $e->getFile();
            $data['line'] = $e->getLine();
            $data['trace'] = explode("\n", $e->getTraceAsString());
        }

        // Messages can quote user input; bad UTF-8 must not make the handler throw.
        return new JsonResponse($data, $statusCode, flags: JSON_INVALID_UTF8_SUBSTITUTE);
    }

    private function buildHtmlResponse(\Throwable $e, int $statusCode, string $message): Response
    {
        $title = htmlspecialchars("{$statusCode} — {$this->defaultStatusMessage($statusCode)}", ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $safeMessage = htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        $debugHtml = '';
        if ($this->debug) {
            $exceptionClass = htmlspecialchars(get_class($e), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $file = htmlspecialchars("{$e->getFile()}:{$e->getLine()}", ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $trace = htmlspecialchars($e->getTraceAsString(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

            $debugHtml = <<<HTML
                <div style="margin-top: 2rem; padding: 1.5rem; background: #1e1e2e; border-radius: 8px; text-align: left;">
                    <p style="margin: 0 0 0.5rem; color: #f38ba8; font-weight: 600;">{$exceptionClass}</p>
                    <p style="margin: 0 0 1rem; color: #a6adc8; font-size: 0.85rem;">{$file}</p>
                    <pre style="margin: 0; padding: 1rem; background: #11111b; border-radius: 4px; color: #cdd6f4; font-size: 0.8rem; overflow-x: auto; white-space: pre-wrap;">{$trace}</pre>
                </div>
            HTML;
        }

        $html = <<<HTML
        <!DOCTYPE html>
        <html lang="en">
        <head>
            <meta charset="UTF-8">
            <meta name="viewport" content="width=device-width, initial-scale=1.0">
            <title>{$title}</title>
        </head>
        <body style="margin: 0; min-height: 100vh; display: flex; align-items: center; justify-content: center; background: #181825; color: #cdd6f4; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;">
            <div style="text-align: center; max-width: 600px; padding: 2rem;">
                <h1 style="font-size: 4rem; margin: 0; color: #f38ba8;">{$statusCode}</h1>
                <p style="font-size: 1.25rem; margin: 1rem 0; color: #a6adc8;">{$safeMessage}</p>
                {$debugHtml}
            </div>
        </body>
        </html>
        HTML;

        return new Response(
            statusCode: $statusCode,
            body: $html,
            headers: ['Content-Type' => 'text/html; charset=UTF-8'],
        );
    }
}
