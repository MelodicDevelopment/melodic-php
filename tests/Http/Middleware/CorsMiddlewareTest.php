<?php

declare(strict_types=1);

namespace Tests\Http\Middleware;

use Melodic\Http\Middleware\CorsMiddleware;
use Melodic\Http\Middleware\RequestHandlerInterface;
use Melodic\Http\Request;
use Melodic\Http\Response;
use PHPUnit\Framework\TestCase;

final class CorsMiddlewareTest extends TestCase
{
    private function makeRequest(string $method = 'GET', string $uri = '/', ?string $origin = null): Request
    {
        $headers = [];
        if ($origin !== null) {
            $headers['Origin'] = $origin;
        }

        return new Request(
            server: ['REQUEST_METHOD' => $method, 'REQUEST_URI' => $uri],
            query: [],
            body: [],
            headers: $headers,
        );
    }

    private function makeHandler(int $statusCode = 200, string $body = 'OK'): RequestHandlerInterface
    {
        return new class($statusCode, $body) implements RequestHandlerInterface {
            public function __construct(
                private readonly int $statusCode,
                private readonly string $body,
            ) {}

            public function handle(Request $request): Response
            {
                return new Response($this->statusCode, $this->body);
            }
        };
    }

    public function testWildcardOriginReturnsStarRegardlessOfRequestOrigin(): void
    {
        $middleware = new CorsMiddleware();
        $request = $this->makeRequest(origin: 'https://example.com');
        $handler = $this->makeHandler();

        $response = $middleware->process($request, $handler);

        $headers = $response->getHeaders();
        $this->assertSame('*', $headers['Access-Control-Allow-Origin']);
        // Preflight-only headers are not emitted on actual (non-OPTIONS) responses.
        $this->assertArrayNotHasKey('Access-Control-Allow-Methods', $headers);
        $this->assertArrayNotHasKey('Access-Control-Allow-Headers', $headers);
        $this->assertArrayNotHasKey('Access-Control-Max-Age', $headers);
        $this->assertArrayNotHasKey('Vary', $headers);
    }

    public function testWildcardOriginReturnsStarWithNoOriginHeader(): void
    {
        $middleware = new CorsMiddleware();
        $request = $this->makeRequest();
        $handler = $this->makeHandler();

        $response = $middleware->process($request, $handler);

        $this->assertSame('*', $response->getHeaders()['Access-Control-Allow-Origin']);
    }

    public function testExactOriginMatchReturnsMatchingOrigin(): void
    {
        $middleware = new CorsMiddleware([
            'allowedOrigins' => ['https://example.com'],
        ]);
        $request = $this->makeRequest(origin: 'https://example.com');
        $handler = $this->makeHandler();

        $response = $middleware->process($request, $handler);

        $headers = $response->getHeaders();
        $this->assertSame('https://example.com', $headers['Access-Control-Allow-Origin']);
        $this->assertSame('Origin', $headers['Vary']);
    }

    public function testNonMatchingOriginOmitsAllowOriginHeader(): void
    {
        $middleware = new CorsMiddleware([
            'allowedOrigins' => ['https://example.com'],
        ]);
        $request = $this->makeRequest(origin: 'https://evil.com');
        $handler = $this->makeHandler();

        $response = $middleware->process($request, $handler);

        $this->assertArrayNotHasKey('Access-Control-Allow-Origin', $response->getHeaders());
    }

    public function testNoOriginHeaderWithSpecificOriginsOmitsAllowOrigin(): void
    {
        $middleware = new CorsMiddleware([
            'allowedOrigins' => ['https://example.com'],
        ]);
        $request = $this->makeRequest();
        $handler = $this->makeHandler();

        $response = $middleware->process($request, $handler);

        $this->assertArrayNotHasKey('Access-Control-Allow-Origin', $response->getHeaders());
    }

    public function testMultipleOriginsReturnsOnlyMatchingOne(): void
    {
        $middleware = new CorsMiddleware([
            'allowedOrigins' => ['https://a.com', 'https://b.com'],
        ]);
        $request = $this->makeRequest(origin: 'https://b.com');
        $handler = $this->makeHandler();

        $response = $middleware->process($request, $handler);

        $this->assertSame('https://b.com', $response->getHeaders()['Access-Control-Allow-Origin']);
        $this->assertSame('Origin', $response->getHeaders()['Vary']);
    }

    public function testMultipleOriginsNoMatchOmitsHeader(): void
    {
        $middleware = new CorsMiddleware([
            'allowedOrigins' => ['https://a.com', 'https://b.com'],
        ]);
        $request = $this->makeRequest(origin: 'https://c.com');
        $handler = $this->makeHandler();

        $response = $middleware->process($request, $handler);

        $this->assertArrayNotHasKey('Access-Control-Allow-Origin', $response->getHeaders());
    }

    public function testWildcardSubdomainPatternMatches(): void
    {
        $middleware = new CorsMiddleware([
            'allowedOrigins' => ['https://*.thekingdomnow.com'],
        ]);
        $request = $this->makeRequest(origin: 'https://app.thekingdomnow.com');
        $handler = $this->makeHandler();

        $response = $middleware->process($request, $handler);

        $this->assertSame('https://app.thekingdomnow.com', $response->getHeaders()['Access-Control-Allow-Origin']);
    }

    public function testWildcardSubdomainPatternRejectsNonMatch(): void
    {
        $middleware = new CorsMiddleware([
            'allowedOrigins' => ['https://*.thekingdomnow.com'],
        ]);
        $request = $this->makeRequest(origin: 'https://evil.com');
        $handler = $this->makeHandler();

        $response = $middleware->process($request, $handler);

        $this->assertArrayNotHasKey('Access-Control-Allow-Origin', $response->getHeaders());
    }

    public function testWildcardMatchesMultiLevelSubdomain(): void
    {
        $middleware = new CorsMiddleware([
            'allowedOrigins' => ['https://*.thekingdomnow.com'],
        ]);
        $request = $this->makeRequest(origin: 'https://a.b.thekingdomnow.com');
        $handler = $this->makeHandler();

        $response = $middleware->process($request, $handler);

        $this->assertSame(
            'https://a.b.thekingdomnow.com',
            $response->getHeaders()['Access-Control-Allow-Origin'],
        );
    }

    public function testOptionsRequestReturnsPreflight204(): void
    {
        $middleware = new CorsMiddleware();
        $request = $this->makeRequest('OPTIONS', '/', 'https://example.com');
        $handler = $this->makeHandler();

        $response = $middleware->process($request, $handler);

        $this->assertSame(204, $response->getStatusCode());
        $this->assertArrayHasKey('Access-Control-Allow-Origin', $response->getHeaders());
        $this->assertArrayHasKey('Access-Control-Allow-Methods', $response->getHeaders());
        $this->assertArrayHasKey('Access-Control-Allow-Headers', $response->getHeaders());
        $this->assertArrayHasKey('Access-Control-Max-Age', $response->getHeaders());
    }

    public function testOptionsRequestDoesNotCallHandler(): void
    {
        $middleware = new CorsMiddleware();
        $request = $this->makeRequest('OPTIONS');

        $called = false;
        $handler = new class($called) implements RequestHandlerInterface {
            public function __construct(private bool &$called) {}

            public function handle(Request $request): Response
            {
                $this->called = true;
                return new Response();
            }
        };

        $middleware->process($request, $handler);

        $this->assertFalse($called);
    }

    public function testRegularRequestPassesThroughToHandler(): void
    {
        $middleware = new CorsMiddleware();
        $request = $this->makeRequest('GET', '/', 'https://example.com');
        $handler = $this->makeHandler(200, 'handler body');

        $response = $middleware->process($request, $handler);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('handler body', $response->getBody());
        $this->assertArrayHasKey('Access-Control-Allow-Origin', $response->getHeaders());
    }

    public function testAllowCredentialsAddedWhenConfigured(): void
    {
        $middleware = new CorsMiddleware([
            'allowedOrigins' => ['https://example.com'],
            'allowCredentials' => true,
        ]);
        $request = $this->makeRequest(origin: 'https://example.com');
        $handler = $this->makeHandler();

        $response = $middleware->process($request, $handler);

        $this->assertSame('true', $response->getHeaders()['Access-Control-Allow-Credentials']);
    }

    public function testAllowCredentialsNotAddedWithWildcardOrigin(): void
    {
        $middleware = new CorsMiddleware([
            'allowCredentials' => true,
        ]);
        $request = $this->makeRequest(origin: 'https://example.com');
        $handler = $this->makeHandler();

        $response = $middleware->process($request, $handler);

        $this->assertSame('*', $response->getHeaders()['Access-Control-Allow-Origin']);
        $this->assertArrayNotHasKey('Access-Control-Allow-Credentials', $response->getHeaders());
    }

    public function testAllowCredentialsNotAddedWhenNotConfigured(): void
    {
        $middleware = new CorsMiddleware([
            'allowedOrigins' => ['https://example.com'],
        ]);
        $request = $this->makeRequest(origin: 'https://example.com');
        $handler = $this->makeHandler();

        $response = $middleware->process($request, $handler);

        $this->assertArrayNotHasKey('Access-Control-Allow-Credentials', $response->getHeaders());
    }

    public function testCustomConfigOverridesDefaults(): void
    {
        $middleware = new CorsMiddleware([
            'allowedOrigins' => ['https://example.com'],
            'allowedMethods' => ['GET', 'POST'],
            'allowedHeaders' => ['X-Custom-Header'],
            'maxAge' => 3600,
        ]);
        // Preflight request: the custom values must all surface there.
        $request = $this->makeRequest('OPTIONS', '/', 'https://example.com');
        $handler = $this->makeHandler();

        $response = $middleware->process($request, $handler);

        $headers = $response->getHeaders();
        $this->assertSame('https://example.com', $headers['Access-Control-Allow-Origin']);
        $this->assertSame('GET, POST', $headers['Access-Control-Allow-Methods']);
        $this->assertSame('X-Custom-Header', $headers['Access-Control-Allow-Headers']);
        $this->assertSame('3600', $headers['Access-Control-Max-Age']);
    }

    public function testPreflightOnlyHeadersAreScopedToOptionsResponses(): void
    {
        $middleware = new CorsMiddleware(['allowedOrigins' => ['https://example.com']]);
        $handler = $this->makeHandler();

        $preflight = $middleware->process($this->makeRequest('OPTIONS', '/', 'https://example.com'), $handler);
        $actual = $middleware->process($this->makeRequest('GET', '/', 'https://example.com'), $handler);

        $this->assertArrayHasKey('Access-Control-Allow-Methods', $preflight->getHeaders());
        $this->assertArrayHasKey('Access-Control-Max-Age', $preflight->getHeaders());

        $this->assertSame('https://example.com', $actual->getHeaders()['Access-Control-Allow-Origin']);
        $this->assertArrayNotHasKey('Access-Control-Allow-Methods', $actual->getHeaders());
        $this->assertArrayNotHasKey('Access-Control-Allow-Headers', $actual->getHeaders());
        $this->assertArrayNotHasKey('Access-Control-Max-Age', $actual->getHeaders());
    }

    public function testExposedHeadersOmittedByDefault(): void
    {
        $middleware = new CorsMiddleware();

        $response = $middleware->process($this->makeRequest(origin: 'https://example.com'), $this->makeHandler());

        $this->assertArrayNotHasKey('Access-Control-Expose-Headers', $response->getHeaders());
    }

    public function testExposedHeadersOmittedWhenEmpty(): void
    {
        $middleware = new CorsMiddleware(['exposedHeaders' => []]);

        $response = $middleware->process($this->makeRequest(origin: 'https://example.com'), $this->makeHandler());

        $this->assertArrayNotHasKey('Access-Control-Expose-Headers', $response->getHeaders());
    }

    public function testExposedHeadersSentOnActualResponse(): void
    {
        $middleware = new CorsMiddleware([
            'allowedOrigins' => ['https://example.com'],
            'exposedHeaders' => ['X-Total-Count', 'Content-Disposition'],
        ]);

        $response = $middleware->process($this->makeRequest(origin: 'https://example.com'), $this->makeHandler());

        $headers = $response->getHeaders();
        $this->assertSame('https://example.com', $headers['Access-Control-Allow-Origin']);
        $this->assertSame('X-Total-Count, Content-Disposition', $headers['Access-Control-Expose-Headers']);
    }

    public function testExposedHeadersNotSentOnPreflight(): void
    {
        $middleware = new CorsMiddleware(['exposedHeaders' => ['X-Total-Count']]);

        $response = $middleware->process($this->makeRequest('OPTIONS', '/', 'https://example.com'), $this->makeHandler());

        $this->assertSame(204, $response->getStatusCode());
        $this->assertArrayNotHasKey('Access-Control-Expose-Headers', $response->getHeaders());
    }

    public function testExposedHeadersNotSentForDisallowedOrigin(): void
    {
        $middleware = new CorsMiddleware([
            'allowedOrigins' => ['https://example.com'],
            'exposedHeaders' => ['X-Total-Count'],
        ]);

        $response = $middleware->process($this->makeRequest(origin: 'https://evil.com'), $this->makeHandler());

        $this->assertArrayNotHasKey('Access-Control-Expose-Headers', $response->getHeaders());
    }

    public function testExposedHeadersAddedWhenDecoratingErrorResponse(): void
    {
        $middleware = new CorsMiddleware(['exposedHeaders' => ['X-Request-Id']]);

        $response = $middleware->decorate($this->makeRequest(origin: 'https://example.com'), new Response(500, 'error'));

        $this->assertSame('X-Request-Id', $response->getHeaders()['Access-Control-Expose-Headers']);
    }
}
