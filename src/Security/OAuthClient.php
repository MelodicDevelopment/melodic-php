<?php

declare(strict_types=1);

namespace Melodic\Security;

class OAuthClient
{
    public function __construct(
        private readonly OidcProvider $provider,
        private readonly AuthProviderConfig $config,
    ) {
    }

    /**
     * @deprecated since 4.1 — the auth providers build their own authorization
     *             URLs; nothing in the framework calls this. Will be removed in 5.0.
     */
    public function getAuthorizationUrl(string $state, string $codeVerifier): string
    {
        $codeChallenge = self::codeChallenge($codeVerifier);

        $params = http_build_query([
            'response_type' => 'code',
            'client_id' => $this->config->clientId,
            'redirect_uri' => $this->config->redirectUri,
            'scope' => 'openid profile email',
            'state' => $state,
            'code_challenge' => $codeChallenge,
            'code_challenge_method' => 'S256',
        ]);

        return $this->provider->getAuthorizationEndpoint() . '?' . $params;
    }

    /**
     * @deprecated since 4.1 — unused by the framework (see getAuthorizationUrl()).
     *             Will be removed in 5.0.
     * @return array<string, mixed>
     */
    public function exchangeCode(string $code, string $codeVerifier): array
    {
        $postData = http_build_query([
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $this->config->redirectUri,
            'client_id' => $this->config->clientId,
            'code_verifier' => $codeVerifier,
        ]);

        return self::requestJson(
            'POST',
            $this->provider->getTokenEndpoint(),
            ['Content-Type' => 'application/x-www-form-urlencoded'],
            $postData,
        );
    }

    /** PKCE S256 challenge for a code verifier (RFC 7636 §4.2). */
    public static function codeChallenge(string $codeVerifier): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $codeVerifier, true)), '+/', '-_'), '=');
    }

    public static function generateCodeVerifier(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(96)), '+/', '-_'), '=');
    }

    public static function generateState(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    /**
     * Perform a TLS-verified JSON HTTP request and return the decoded body.
     * Throws on transport failure, a non-JSON body, or a non-2xx status — the
     * latter so an error page or partial body is never mistaken for success.
     *
     * @param array<string, string> $headers
     * @return array<string, mixed>
     */
    public static function requestJson(string $method, string $url, array $headers = [], ?string $body = null): array
    {
        // Some providers (GitHub's API) reject requests without a User-Agent.
        if (!array_key_exists('User-Agent', $headers)) {
            $headers['User-Agent'] = 'Melodic-PHP/' . \Melodic\Framework::VERSION;
        }

        $headerLines = "Accept: application/json\r\n";

        foreach ($headers as $name => $value) {
            $headerLines .= "{$name}: {$value}\r\n";
        }

        $http = [
            'method' => $method,
            'header' => $headerLines,
            'timeout' => 10,
            // Capture the body on 4xx/5xx instead of returning false, so we can
            // surface the provider's error description.
            'ignore_errors' => true,
            // Never replay credentials (a client secret, a bearer token) to
            // wherever a redirect points.
            'follow_location' => $body === null && !isset($headers['Authorization']) ? 1 : 0,
        ];

        if ($body !== null) {
            $http['content'] = $body;
        }

        $context = stream_context_create([
            'http' => $http,
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
            ],
        ]);

        $stream = @fopen($url, 'r', false, $context);
        $response = $stream !== false ? stream_get_contents($stream) : false;

        if ($stream === false || $response === false) {
            throw new SecurityException("HTTP request to {$url} failed.");
        }

        // Response headers from the stream itself: $http_response_header is
        // deprecated in PHP 8.5.
        $responseHeaders = stream_get_meta_data($stream)['wrapper_data'] ?? [];
        fclose($stream);
        $status = self::statusFromHeaders(is_array($responseHeaders) ? $responseHeaders : []) ?? 0;

        return self::decodeJsonResponse($url, $status, $response);
    }

    /**
     * Decode and validate an HTTP JSON response body: rejects a non-JSON body, a
     * non-2xx status, or a body carrying an OAuth `error`. Separated from the
     * transport above so the success/failure decision is unit-testable without a
     * network round-trip.
     *
     * @return array<string, mixed>
     */
    public static function decodeJsonResponse(string $url, int $status, string $body): array
    {
        $decoded = json_decode($body, true);

        if (!is_array($decoded)) {
            throw new SecurityException("Invalid JSON response from {$url}.");
        }

        if ($status < 200 || $status >= 400 || isset($decoded['error'])) {
            $reason = $decoded['error_description'] ?? $decoded['error'] ?? null;

            // Facebook (and others) send {"error": {"message": "..."}}.
            if (is_array($reason)) {
                $reason = $reason['message'] ?? null;
            }

            $reason = is_scalar($reason) ? (string) $reason : "HTTP {$status}";
            throw new SecurityException("Request to {$url} failed: {$reason}");
        }

        return $decoded;
    }

    /**
     * Parse the numeric status from a stream wrapper's response header lines.
     * The last status line wins so redirects report the final response.
     *
     * @param string[] $headers
     */
    private static function statusFromHeaders(array $headers): ?int
    {
        $status = null;

        foreach ($headers as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $matches) === 1) {
                $status = (int) $matches[1];
            }
        }

        return $status;
    }

    /**
     * The message shown on the login page when a provider redirects back with
     * `?error=`. That parameter is attacker-controllable (a crafted callback
     * link needs no valid state), so only the standard OAuth 2.0 / OIDC error
     * codes are echoed and `error_description` is never used.
     */
    public static function callbackErrorMessage(string $error): string
    {
        $known = [
            'access_denied', 'invalid_request', 'unauthorized_client', 'unsupported_response_type',
            'invalid_scope', 'server_error', 'temporarily_unavailable', 'login_required',
            'consent_required', 'interaction_required', 'account_selection_required',
        ];

        return in_array($error, $known, true)
            ? "Sign-in failed ({$error}). Please try again."
            : 'Sign-in failed. Please try again.';
    }
}
