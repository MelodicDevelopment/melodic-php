<?php

declare(strict_types=1);

namespace Melodic\Testing;

use Melodic\Core\Application;
use Melodic\Http\Request;
use Melodic\Http\Response;
use Melodic\Security\AuthConfig;
use Melodic\Security\LocalJwtIssuer;

/**
 * Sends requests to an Application in-process, for tests with any framework:
 *
 *     $client = new TestClient($app);
 *     $response = $client->actingAs(['sub' => '7', 'entitlements' => ['admin']])
 *         ->postJson('/api/products', ['name' => 'Lamp']);
 *
 *     $this->assertSame(201, $response->getStatusCode());
 *     $this->assertSame('Lamp', TestClient::json($response)['name']);
 *
 * Immutable: actingAs(), withHeader() and withCookie() return a new client.
 */
final class TestClient
{
    /** @var array<string, string> */
    private array $headers = [];

    /** @var array<string, string> */
    private array $cookies = [];

    public function __construct(
        private readonly Application $app,
    ) {
    }

    public function withHeader(string $name, string $value): self
    {
        $client = clone $this;
        $client->headers[$name] = $value;

        return $client;
    }

    public function withCookie(string $name, string $value): self
    {
        $client = clone $this;
        $client->cookies[$name] = $value;

        return $client;
    }

    /**
     * Authenticate as a user with these claims (`sub`, `username`, `email`,
     * `entitlements`): a real token signed with the application's `auth.local`
     * key is sent both as a bearer token and as the auth cookie. For CSRF
     * tests use withCookie() instead — CsrfMiddleware skips bearer requests.
     *
     * @param array<string, mixed> $claims
     */
    public function actingAs(array $claims): self
    {
        $this->app->boot();
        /** @var AuthConfig $config */
        $config = $this->app->getContainer()->get(AuthConfig::class);
        $local = $config->getLocalAuth()
            ?? throw new \LogicException('actingAs() needs the "auth.local" config section and SecurityServiceProvider.');
        $token = LocalJwtIssuer::issue($local, $claims, 'test');

        return $this
            ->withHeader('Authorization', "Bearer {$token}")
            ->withCookie($config->cookieName, $token);
    }

    public function get(string $uri): Response
    {
        return $this->request('GET', $uri);
    }

    public function delete(string $uri): Response
    {
        return $this->request('DELETE', $uri);
    }

    /** @param array<string, mixed> $fields Form fields. */
    public function post(string $uri, array $fields = []): Response
    {
        return $this->request('POST', $uri, $fields);
    }

    /** @param array<mixed> $data */
    public function postJson(string $uri, array $data = []): Response
    {
        return $this->sendJson('POST', $uri, $data);
    }

    /** @param array<mixed> $data */
    public function putJson(string $uri, array $data = []): Response
    {
        return $this->sendJson('PUT', $uri, $data);
    }

    /** @param array<mixed> $data */
    public function patchJson(string $uri, array $data = []): Response
    {
        return $this->sendJson('PATCH', $uri, $data);
    }

    /** @param array<string, mixed> $fields */
    public function request(string $method, string $uri, array $fields = [], string $rawBody = ''): Response
    {
        parse_str((string) parse_url($uri, PHP_URL_QUERY), $query);

        return $this->app->handle(new Request(
            server: ['REQUEST_METHOD' => $method, 'REQUEST_URI' => $uri, 'REMOTE_ADDR' => '127.0.0.1'],
            query: $query,
            body: $fields,
            headers: $this->headers,
            rawBody: $rawBody,
            cookies: $this->cookies,
            files: [],
        ));
    }

    /** The decoded JSON body. */
    public static function json(Response $response): mixed
    {
        return json_decode($response->getBody(), true, flags: JSON_THROW_ON_ERROR);
    }

    /** @param array<mixed> $data */
    private function sendJson(string $method, string $uri, array $data): Response
    {
        return $this
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('Accept', 'application/json')
            ->request($method, $uri, rawBody: json_encode($data === [] ? new \stdClass() : $data, JSON_THROW_ON_ERROR));
    }
}
