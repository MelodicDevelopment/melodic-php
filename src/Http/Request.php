<?php

declare(strict_types=1);

namespace Melodic\Http;

class Request
{
    private readonly HttpMethod $method;
    private readonly string $path;
    /** @var array<string, mixed> */
    private readonly array $queryParams;
    /** @var array<string, mixed> */
    private readonly array $bodyParams;
    /** @var array<string, string> Lower-cased header name → value. */
    private readonly array $headers;
    /** @var array<string, mixed> Not readonly: withAttribute() clones and sets. */
    private array $attributes;
    /** @var array<string, mixed> */
    private readonly array $server;
    /** @var array<string, mixed> */
    private readonly array $files;
    /** @var array<string, mixed> */
    private readonly array $cookies;
    private readonly string $rawBody;
    /** @var string[] Not readonly: withTrustedProxies() clones and sets. */
    private array $trustedProxies = [];

    /**
     * @param array<string, mixed>|null $server
     * @param array<string, mixed>|null $query
     * @param array<string, mixed>|null $body
     * @param array<string, string>|null $headers
     * @param array<string, mixed> $attributes
     * @param array<string, mixed>|null $cookies
     * @param array<string, mixed>|null $files
     */
    public function __construct(
        ?array $server = null,
        ?array $query = null,
        ?array $body = null,
        ?array $headers = null,
        array $attributes = [],
        ?string $rawBody = null,
        ?array $cookies = null,
        ?array $files = null,
    ) {
        $server = $server ?? $_SERVER;
        $this->server = $server;
        $this->method = HttpMethod::parse((string) ($server['REQUEST_METHOD'] ?? 'GET'));
        $this->path = self::extractPath((string) ($server['REQUEST_URI'] ?? '/'));
        $this->files = $files ?? $_FILES;
        $this->queryParams = $query ?? $_GET;
        $this->bodyParams = $body ?? $_POST;

        $normalized = [];

        foreach ($headers ?? self::extractHeaders($server) as $name => $value) {
            // PHP turns an all-digit array key into an int, so a client
            // sending "123: x" yields an int name here.
            $normalized[strtolower((string) $name)] ??= $value;
        }

        $this->headers = $normalized;
        $this->attributes = $attributes;
        $this->rawBody = $rawBody ?? '';
        $this->cookies = $cookies ?? $_COOKIE;
    }

    public function method(): HttpMethod
    {
        return $this->method;
    }

    public function path(): string
    {
        return $this->path;
    }

    public function query(?string $key = null, mixed $default = null): mixed
    {
        if ($key === null) {
            return $this->queryParams;
        }

        return $this->queryParams[$key] ?? $default;
    }

    public function body(?string $key = null, mixed $default = null): mixed
    {
        $params = $this->bodyParams;

        // Fall back to parsed JSON body from JsonBodyParserMiddleware
        if (empty($params) && isset($this->attributes['parsedBody']) && is_array($this->attributes['parsedBody'])) {
            $params = $this->attributes['parsedBody'];
        }

        if ($key === null) {
            return $params;
        }

        return $params[$key] ?? $default;
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    public function bearerToken(): ?string
    {
        $authorization = $this->header('Authorization');

        // The auth scheme is case-insensitive (RFC 9110 §11.1).
        if ($authorization === null || strncasecmp($authorization, 'Bearer ', 7) !== 0) {
            return null;
        }

        return trim(substr($authorization, 7));
    }

    public function getAttribute(string $name, mixed $default = null): mixed
    {
        return $this->attributes[$name] ?? $default;
    }

    public function withAttribute(string $name, mixed $value): self
    {
        $request = clone $this;
        $request->attributes[$name] = $value;

        return $request;
    }

    /** @return array<string, mixed> */
    public function attributes(): array
    {
        return $this->attributes;
    }

    /**
     * A $_SERVER value (or the whole array when $key is null).
     */
    public function server(?string $key = null, mixed $default = null): mixed
    {
        if ($key === null) {
            return $this->server;
        }

        return $this->server[$key] ?? $default;
    }

    /**
     * A copy that honors X-Forwarded-For and X-Forwarded-Proto when the
     * directly connected peer is one of $proxies (IP addresses or CIDR
     * ranges). Application does this from the `app.trustedProxies` config key.
     * The proxy must set or overwrite both headers itself.
     *
     * @param string[] $proxies
     */
    public function withTrustedProxies(array $proxies): self
    {
        $request = clone $this;
        $request->trustedProxies = $proxies;

        return $request;
    }

    /**
     * The client address. Without trusted proxies this is REMOTE_ADDR:
     * forwarded headers are ignored, because any client can send them. When
     * the peer is a trusted proxy, X-Forwarded-For is read right to left and
     * the first address that is not itself a trusted proxy is returned.
     */
    public function ip(): ?string
    {
        $ip = $this->remoteAddress();

        if ($ip === null || !IpRange::matchesAny($ip, $this->trustedProxies)) {
            return $ip;
        }

        foreach (array_reverse(explode(',', $this->header('X-Forwarded-For') ?? '')) as $hop) {
            $hop = IpRange::stripPort(trim($hop));

            // Nothing to the left of a malformed entry can be trusted.
            if (filter_var($hop, FILTER_VALIDATE_IP) === false) {
                break;
            }

            $ip = $hop;

            if (!IpRange::matchesAny($hop, $this->trustedProxies)) {
                break;
            }
        }

        return $ip;
    }

    private function remoteAddress(): ?string
    {
        $ip = $this->server['REMOTE_ADDR'] ?? null;

        return is_string($ip) && $ip !== '' ? $ip : null;
    }

    public function isSecure(): bool
    {
        $forwarded = $this->header('X-Forwarded-Proto');
        $peer = $forwarded !== null ? $this->remoteAddress() : null;

        if ($forwarded !== null && $peer !== null && IpRange::matchesAny($peer, $this->trustedProxies)) {
            // The last value is the one the nearest proxy added.
            $protocols = explode(',', $forwarded);

            return strtolower(trim((string) end($protocols))) === 'https';
        }

        $https = $this->server['HTTPS'] ?? '';

        return (is_string($https) && $https !== '' && strtolower($https) !== 'off')
            || (string) ($this->server['SERVER_PORT'] ?? '') === '443';
    }

    public function scheme(): string
    {
        return $this->isSecure() ? 'https' : 'http';
    }

    /**
     * Host name as sent by the client (Host header), falling back to the
     * server name. Client-controlled: never use it to build security-sensitive
     * URLs (password-reset links, redirects) without an allow-list.
     */
    public function host(): string
    {
        $host = $this->header('Host') ?? (string) ($this->server['SERVER_NAME'] ?? '');

        return strtolower($host);
    }

    /** The raw query string, without the leading "?". */
    public function queryString(): string
    {
        $uri = (string) ($this->server['REQUEST_URI'] ?? '');
        $position = strpos($uri, '?');

        if ($position !== false) {
            return substr($uri, $position + 1);
        }

        return (string) ($this->server['QUERY_STRING'] ?? '');
    }

    /** Path plus query string, e.g. "/users?page=2". */
    public function uri(): string
    {
        $query = $this->queryString();

        return $query === '' ? $this->path : $this->path . '?' . $query;
    }

    /**
     * An uploaded-file entry in PHP's $_FILES shape (name, type, tmp_name,
     * error, size), or all entries when $key is null.
     */
    public function file(?string $key = null): mixed
    {
        if ($key === null) {
            return $this->files;
        }

        return $this->files[$key] ?? null;
    }

    public function isJson(): bool
    {
        // application/json, or a structured type such as application/merge-patch+json
        return preg_match('#application/(?:[^;,\s]+\+)?json#i', $this->header('Content-Type') ?? '') === 1;
    }

    /** Whether the client asked for JSON via the Accept header. */
    public function wantsJson(): bool
    {
        return str_contains(strtolower($this->header('Accept') ?? ''), 'application/json');
    }

    /**
     * The path component of a request target. Origin-form targets ("/a/b?x")
     * are split by hand: parse_url() would read "//host/path" as a
     * network-path reference and drop the first segment.
     */
    private static function extractPath(string $uri): string
    {
        if ($uri === '' || $uri[0] !== '/') {
            // absolute-form ("http://host/path") or garbage
            $path = parse_url($uri, PHP_URL_PATH);

            return is_string($path) && $path !== '' ? $path : '/';
        }

        $end = strcspn($uri, '?#');

        return substr($uri, 0, $end);
    }

    public static function capture(): self
    {
        return new self(
            rawBody: file_get_contents('php://input') ?: '',
        );
    }

    public function cookie(string $name, mixed $default = null): mixed
    {
        return $this->cookies[$name] ?? $default;
    }

    public function rawBody(): string
    {
        return $this->rawBody;
    }

    /**
     * @param array<string, mixed> $server
     * @return array<string, string>
     */
    private static function extractHeaders(array $server): array
    {
        $headers = [];

        foreach ($server as $key => $value) {
            $key = (string) $key;

            if (str_starts_with($key, 'HTTP_')) {
                $name = str_replace('_', '-', substr($key, 5));
                $name = ucwords(strtolower($name), '-');
                $headers[$name] = $value;
            }
        }

        // Apache hands Authorization over under this name after an internal
        // rewrite (the usual front-controller .htaccess).
        if (!isset($headers['Authorization']) && isset($server['REDIRECT_HTTP_AUTHORIZATION'])) {
            $headers['Authorization'] = $server['REDIRECT_HTTP_AUTHORIZATION'];
        }

        if (isset($server['CONTENT_TYPE'])) {
            $headers['Content-Type'] = $server['CONTENT_TYPE'];
        }

        if (isset($server['CONTENT_LENGTH'])) {
            $headers['Content-Length'] = $server['CONTENT_LENGTH'];
        }

        return $headers;
    }
}
