<?php

declare(strict_types=1);

namespace Melodic\Http;

class JsonResponse extends Response
{
    /**
     * @param array<string, string> $headers
     * @param int $flags Extra json_encode() flags.
     * @throws \RuntimeException When $data cannot be encoded. Deliberately not a
     *         JsonException, which the ExceptionHandler reports as a client error.
     */
    public function __construct(
        mixed $data,
        int $statusCode = 200,
        array $headers = [],
        int $flags = 0,
    ) {
        $headers['Content-Type'] = 'application/json';

        try {
            $body = json_encode($data, JSON_THROW_ON_ERROR | $flags);
        } catch (\JsonException $e) {
            throw new \RuntimeException('Response data could not be encoded as JSON: ' . $e->getMessage(), 0, $e);
        }

        parent::__construct(
            statusCode: $statusCode,
            body: $body,
            headers: $headers,
        );
    }
}
