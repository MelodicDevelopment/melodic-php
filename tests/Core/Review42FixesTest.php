<?php

declare(strict_types=1);

namespace Tests\Core;

use Melodic\Cache\FileCache;
use Melodic\Console\Command;
use Melodic\Console\Make\Stub;
use Melodic\Controller\ApiController;
use Melodic\Core\Application;
use Melodic\Data\DbContext;
use Melodic\Data\Guarded;
use Melodic\Data\Migration\Migrator;
use Melodic\Data\Model;
use Melodic\DI\CircularDependencyException;
use Melodic\DI\Container;
use Melodic\Http\Exception\MethodNotAllowedException;
use Melodic\Http\Exception\NotFoundException;
use Melodic\Http\HttpMethod;
use Melodic\Http\Middleware\RequestHandlerInterface;
use Melodic\Http\Request;
use Melodic\Http\Response;
use Melodic\Log\ErrorLogLogger;
use Melodic\Log\FileLogger;
use Melodic\Log\LoggerInterface;
use Melodic\Routing\Route;
use Melodic\Security\ApiAuthenticationMiddleware;
use Melodic\Security\AuthCallbackMiddleware;
use Melodic\Security\AuthConfig;
use Melodic\Security\AuthLoginRenderer;
use Melodic\Security\AuthProviderConfig;
use Melodic\Security\AuthProviderRegistry;
use Melodic\Security\JwtValidator;
use Melodic\Security\LocalAuthenticatorInterface;
use Melodic\Security\LocalAuthProvider;
use Melodic\Security\LocalJwtIssuer;
use Melodic\Security\OAuthClient;
use Melodic\Security\OidcAuthProvider;
use Melodic\Security\OidcProvider;
use Melodic\Security\OptionalWebAuthMiddleware;
use Melodic\Security\SecurityException;
use Melodic\Security\SessionManager;
use Melodic\Security\WebAuthenticationMiddleware;
use Melodic\Validation\Rules\Uuid;
use Melodic\View\ViewEngine;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Regression tests for the defects fixed in 4.2.0. */
class Review42FixesTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/melodic42_' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0700);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/{*,*/*}', GLOB_BRACE) ?: [] as $file) {
            is_file($file) && unlink($file);
        }
        array_map('rmdir', glob($this->dir . '/*', GLOB_ONLYDIR) ?: []);
        rmdir($this->dir);
    }

    // --- request handling

    public function testNumericHeaderNameDoesNotCrash(): void
    {
        $response = $this->app()->handle($this->request('GET', '/api/none', server: ['HTTP_123' => 'x']));

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame('x', $this->request('GET', '/', server: ['HTTP_123' => 'x'])->header('123'));
    }

    public function testActionReceivesTheCurrentRequest(): void
    {
        $response = $this->app()->handle($this->request('POST', '/api/req', ['k' => 'v'])->withAttribute('x', 1));

        $this->assertSame('{"body":{"k":"v"},"path":"\/api\/req","x":1}', $response->getBody());
    }

    public function testOverflowingRouteIntegerIs400(): void
    {
        $this->assertSame(400, $this->app()->handle($this->request('GET', '/api/id/99999999999999999999'))->getStatusCode());
        $this->assertSame('7', $this->app()->handle($this->request('GET', '/api/id/007'))->getBody());
    }

    public function testUnresolvableClassParameterUsesItsDefault(): void
    {
        $this->assertSame('"a"', $this->app()->handle($this->request('GET', '/api/enum'))->getBody());
    }

    public function testUnencodableResponseIsAServerError(): void
    {
        $this->assertSame(500, $this->app()->handle($this->request('GET', '/api/unencodable'))->getStatusCode());
    }

    public function testErrorMessageWithInvalidUtf8StillRenders(): void
    {
        $response = $this->app()->handle($this->request('GET', '/api/badmessage'));

        $this->assertSame(404, $response->getStatusCode());
        $this->assertStringContainsString('no ', $response->getBody());
    }

    public function testAuthorizationFromApacheRedirect(): void
    {
        $this->assertSame('abc', $this->request('GET', '/', server: ['REDIRECT_HTTP_AUTHORIZATION' => 'Bearer abc'])->bearerToken());
    }

    public function testStructuredJsonContentTypes(): void
    {
        foreach (['application/json; charset=utf-8' => true, 'application/merge-patch+json' => true, 'text/plain' => false] as $type => $expected) {
            $this->assertSame($expected, $this->request('POST', '/', server: ['CONTENT_TYPE' => $type])->isJson(), $type);
        }
    }

    public function testWithHeaderReplacesCaseInsensitively(): void
    {
        $response = (new Response(200, '', ['Content-Type' => 'a']))->withHeader('content-type', 'b');

        $this->assertSame(['content-type' => 'b'], $response->getHeaders());
    }

    /** @param string[] $proxies */
    #[DataProvider('proxyCases')]
    public function testClientIp(array $proxies, string $peer, ?string $forwarded, string $expected): void
    {
        $server = ['REMOTE_ADDR' => $peer] + ($forwarded !== null ? ['HTTP_X_FORWARDED_FOR' => $forwarded] : []);

        $this->assertSame($expected, $this->request('GET', '/', server: $server)->withTrustedProxies($proxies)->ip());
    }

    /** @return array<string, array{string[], string, ?string, string}> */
    public static function proxyCases(): array
    {
        return [
            'no proxies configured' => [[], '10.0.0.1', '1.2.3.4', '10.0.0.1'],
            'untrusted peer cannot spoof' => [['10.0.0.0/8'], '8.8.8.8', '1.2.3.4', '8.8.8.8'],
            'trusted peer' => [['10.0.0.0/8'], '10.9.9.9', '1.2.3.4', '1.2.3.4'],
            'spoofed left entries ignored' => [['10.0.0.0/8'], '10.0.0.1', '6.6.6.6, 1.2.3.4, 10.0.0.2', '1.2.3.4'],
            'garbage stops the walk' => [['10.0.0.1'], '10.0.0.1', '1.2.3.4, junk', '10.0.0.1'],
            'missing header' => [['10.0.0.1'], '10.0.0.1', null, '10.0.0.1'],
            'port stripped' => [['10.0.0.1'], '10.0.0.1', '1.2.3.4:555', '1.2.3.4'],
            'ipv6 range' => [['fd00::/9'], 'fd12::1', '[2001:db8::1]:443', '2001:db8::1'],
            'outside odd prefix' => [['10.0.0.0/30'], '10.0.0.4', '1.2.3.4', '10.0.0.4'],
            'bad range never matches' => [['10.0.0.0/x', '10.0.0.0/99', ''], '10.0.0.1', '1.2.3.4', '10.0.0.1'],
        ];
    }

    public function testTrustedProxiesFromConfigReachTheApplication(): void
    {
        $app = $this->app();
        $app->getConfiguration()->set('app.trustedProxies', '10.0.0.1, 10.1.0.0/16');
        $server = ['HTTP_X_FORWARDED_FOR' => '1.2.3.4', 'HTTP_X_FORWARDED_PROTO' => 'https'];

        $trusted = $app->handle($this->request('GET', '/api/client', server: ['REMOTE_ADDR' => '10.1.2.3'] + $server));
        $spoofed = $app->handle($this->request('GET', '/api/client', server: ['REMOTE_ADDR' => '9.9.9.9'] + $server));

        $this->assertSame('["1.2.3.4",true]', $trusted->getBody());
        $this->assertSame('["9.9.9.9",false]', $spoofed->getBody());
    }

    public function testRouteLiteralPrefixKeepsMatchingSemantics(): void
    {
        $match = fn(string $pattern, string $path): ?array => (new Route(HttpMethod::GET, $pattern, 'C', 'a'))->matchesPath($path);

        $this->assertSame([], $match('/users', '/users/'));
        $this->assertSame([], $match('/users/', '/users/'));
        $this->assertNull($match('/users/', '/users'));
        $this->assertSame(['id' => '5'], $match('/users/{id}', '/users/5/'));
        $this->assertSame(['x' => 'a'], $match('/{x}', '/a'));
        $this->assertNull($match('/v1.0/x', '/v1a0/x'));
        $this->assertNull($match('/n/{id:[0-9]+}', "/n/5%0A"));
    }

    // --- models and data

    public function testOnlyPublicInstancePropertiesBind(): void
    {
        $model = Review42Dto::fromArray(['name' => 'x', 'isAdmin' => true, 'role' => 'root', 'shared' => 'poison']);

        $this->assertSame([false, 'user', 'orig'], $model->internals());
        $this->assertSame(['Name' => 'x'], $model->toUpdateArray());
        $this->assertSame(['name' => 'x'], $model->toArray());
        $this->assertSame(['Name' => 'x'], $model->toPascalArray());
    }

    public function testDuplicateKeyForReadonlyPropertyIs400(): void
    {
        $this->assertSame(400, $this->app()->handle($this->request('POST', '/api/readonly', ['name' => 'a', 'Name' => 'b']))->getStatusCode());
    }

    public function testFailedRollbackDoesNotReplaceTheOriginalException(): void
    {
        $db = new DbContext('sqlite::memory:');

        foreach ([1, 2] as $depth) {
            $fail = function (DbContext $db): void {
                $db->command('ROLLBACK');
                throw new \LogicException('original');
            };

            try {
                $db->transaction($depth === 1 ? $fail : fn(DbContext $db) => $db->transaction($fail));
                $this->fail('Expected an exception.');
            } catch (\LogicException $e) {
                $this->assertSame('original', $e->getMessage());
            }
        }
    }

    public function testRollbackUndoesTheLatestAppliedMigration(): void
    {
        $db = new DbContext('sqlite::memory:');
        $migrator = new Migrator($db, $this->dir);

        // All-digit names also used to break (PHP turns them into int keys).
        foreach (['20260201' => '2026-02-01 00:00:00', '20260101' => '2026-02-02 00:00:00'] as $name => $appliedAt) {
            file_put_contents("{$this->dir}/{$name}.sql", "CREATE TABLE t{$name} (a int);\n-- @down\nDROP TABLE t{$name};\n");
            $migrator->migrate();
            $db->command('UPDATE melodic_migrations SET applied_at = :at WHERE name = :name', ['at' => $appliedAt, 'name' => (string) $name]);
        }

        $this->assertSame(['20260101'], $migrator->rollback());
        $this->assertSame(['20260201'], $migrator->rollback());
    }

    // --- container

    public function testBindUsesTheConcreteClassesOwnRegistration(): void
    {
        $container = new Container();
        $container->singleton(Review42Impl::class, fn() => new Review42Impl('configured'));
        $container->bind(Review42Interface::class, Review42Impl::class);

        $this->assertSame($container->get(Review42Impl::class), $container->get(Review42Interface::class));
    }

    public function testHandWrittenAliasStillWorks(): void
    {
        foreach ([Review42Interface::class, Review42Plain::class] as $first) {
            $container = new Container();
            $container->singleton(Review42Interface::class, Review42Plain::class);
            $container->singleton(Review42Plain::class, fn(Container $c) => $c->get(Review42Interface::class));

            $container->get($first);
            $this->assertSame($container->get(Review42Interface::class), $container->get(Review42Plain::class));
        }
    }

    public function testCycleThroughFactoriesIsReported(): void
    {
        $container = new Container();
        $container->bind('a', fn(Container $c) => $c->get('b'));
        $container->bind('b', fn(Container $c) => $c->get('a'));

        $this->expectException(CircularDependencyException::class);
        $this->expectExceptionMessage('a -> b -> a');
        $container->get('a');
    }

    // --- security

    /** @param array<string, mixed> $header */
    #[DataProvider('malformedTokens')]
    public function testMalformedTokenIs401(array $header, mixed $issuer): void
    {
        $config = $this->authConfig();
        $middleware = new ApiAuthenticationMiddleware($config, new JwtValidator(new AuthProviderRegistry(), $config->getLocalAuth()));
        $token = self::token($header, ['iss' => $issuer, 'exp' => time() + 60]);
        $response = $middleware->process($this->request('GET', '/', server: ['HTTP_AUTHORIZATION' => "Bearer {$token}"]), $this->handler());

        $this->assertSame(401, $response->getStatusCode());
        $this->assertStringStartsWith('Bearer', (string) $response->getHeader('WWW-Authenticate'));
    }

    /** @return array<string, array{array<string, mixed>, mixed}> */
    public static function malformedTokens(): array
    {
        return [
            'int issuer' => [['alg' => 'HS256'], 123],
            'array issuer' => [['alg' => 'HS256'], ['a']],
            'array algorithm' => [['alg' => ['x']], 'melodic-app'],
        ];
    }

    public function testExternalLoginFailureIsLoggedNotShown(): void
    {
        $provider = $this->oidcProvider();
        $session = new Review42Session([
            'melodic_oauth_state_okta' => 'st', 'melodic_oauth_verifier_okta' => 'v', 'melodic_oauth_nonce_okta' => 'n',
        ]);
        $middleware = $this->callbackMiddleware($provider, $session, new FileLogger($this->dir));

        $middleware->process($this->request('GET', '/auth/callback/okta', query: ['code' => 'c', 'state' => 'st']), $this->handler());

        $this->assertSame('Sign-in failed. Please try again.', $session->get('melodic_login_error'));
        $this->assertStringContainsString('internal.example/token', $this->log());
    }

    public function testLocalLoginAcceptsOnlyPost(): void
    {
        $config = $this->authConfig();
        $authenticator = new class implements LocalAuthenticatorInterface {
            public function authenticate(string $username, string $password): array
            {
                throw new \LogicException('must not be reached');
            }
        };
        $provider = new LocalAuthProvider(AuthProviderConfig::fromArray('password', ['type' => 'local']), $config->getLocalAuth(), $authenticator);
        $middleware = $this->callbackMiddleware($provider, new Review42Session());
        $credentials = ['username' => 'bob', 'password' => 'x'];

        $get = $middleware->process($this->request('GET', '/auth/callback/password')->withAttribute('parsedBody', $credentials), $this->handler());
        $this->assertSame('/auth/login', $get->getHeader('Location'));

        $this->expectException(MethodNotAllowedException::class);
        $middleware->process($this->request('PUT', '/auth/callback/password')->withAttribute('parsedBody', $credentials), $this->handler());
    }

    public function testOnlyPagesAreRememberedAsLoginTarget(): void
    {
        $config = $this->authConfig();
        $session = new Review42Session();
        $middleware = new WebAuthenticationMiddleware($config, new JwtValidator(new AuthProviderRegistry()), $session);

        $middleware->process($this->request('POST', '/orders/5/delete'), $this->handler());
        $this->assertNull($session->get('melodic_redirect_after_login'));

        $middleware->process($this->request('GET', '/orders'), $this->handler());
        $this->assertSame('/orders', $session->get('melodic_redirect_after_login'));
    }

    public function testOptionalWebAuthHonorsTheEnabledFlag(): void
    {
        foreach ([[true, 'bob'], [false, null]] as [$enabled, $expected]) {
            $config = $this->authConfig(['web' => ['enabled' => $enabled]]);
            $token = LocalJwtIssuer::issue($config->getLocalAuth(), ['sub' => '1', 'username' => 'bob'], 'p');
            $handler = $this->handler();

            (new OptionalWebAuthMiddleware($config, new JwtValidator(new AuthProviderRegistry(), $config->getLocalAuth())))
                ->process($this->request('GET', '/', cookies: ['melodic_auth' => $token]), $handler);

            $this->assertSame($expected, $handler->request->getAttribute('userContext')->getUsername());
        }
    }

    public function testForeignTokenDoesNotTriggerAKeyRefresh(): void
    {
        $calls = [];
        $provider = $this->oidcProvider($calls);

        foreach (['https://other.example' => 0, 'https://idp.example' => 1] as $issuer => $refreshes) {
            $provider->getOidcProvider()->getJwks();
            touch($this->dir . '/oidc/oidc_jwks.json', time() - 120);
            $calls = [];

            try {
                $provider->validateToken(self::token(['alg' => 'RS256', 'kid' => 'new'], ['iss' => $issuer, 'exp' => time() + 60]));
                $this->fail('Expected rejection.');
            } catch (SecurityException) {
                $this->assertCount($refreshes, $calls, $issuer);
            }
        }
    }

    public function testStructuredProviderErrorIsReadable(): void
    {
        $this->expectExceptionMessage('failed: bad token');
        OAuthClient::decodeJsonResponse('https://graph.example', 400, '{"error":{"message":"bad token"}}');
    }

    // --- logging, cache, views, console

    public function testExceptionMessageCannotForgeALogEntryAndCauseIsLogged(): void
    {
        (new FileLogger($this->dir))->error('x', [
            'exception' => new \RuntimeException("a\r\n[2026-01-01 00:00:00] ERROR: forged", 0, new \LogicException('root cause')),
        ]);

        $this->assertDoesNotMatchRegularExpression('/^\[2026-01-01 00:00:00\] ERROR: forged/m', $this->log());
        $this->assertStringContainsString('Caused by: LogicException', $this->log());
        $this->assertStringContainsString('root cause', $this->log());
    }

    public function testServerErrorsReachThePhpErrorLogWithoutALogger(): void
    {
        $previous = ini_set('error_log', $this->dir . '/php.log');

        try {
            $this->app()->handle($this->request('GET', '/api/unencodable'));
            $this->app()->handle($this->request('GET', '/api/none'));
            (new ErrorLogLogger())->warning('quiet');
        } finally {
            ini_set('error_log', (string) $previous);
        }

        $this->assertSame(1, substr_count($this->log(), 'Server error'));
        $this->assertStringNotContainsString('Client error', $this->log());
        $this->assertStringNotContainsString('quiet', $this->log());
    }

    public function testPruneDeletesOnlyExpiredEntries(): void
    {
        $cache = new FileCache($this->dir);
        $cache->set('forever', 1);
        $cache->set('live', 2, 100);
        $cache->set('dead', 3, 1);
        $dead = $this->dir . '/' . md5('dead') . '.cache';
        file_put_contents($dead, serialize(['value' => 3, 'expires' => time() - 5]));
        touch($dead, time() - 5);

        $this->assertSame(1, $cache->prune());
        $this->assertSame([1, 2, null], [$cache->get('forever'), $cache->get('live'), $cache->get('dead')]);
    }

    public function testUnclosedSectionIsReportedWithoutLeakingBuffers(): void
    {
        file_put_contents($this->dir . '/bad.phtml', 'BEFORE<?php $this->beginSection("scripts") ?>INSIDE');
        $level = ob_get_level();

        try {
            (new ViewEngine($this->dir))->render('bad');
            $this->fail('Expected an exception.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString("Section 'scripts' was not closed", $e->getMessage());
        }

        $this->assertSame($level, ob_get_level());
    }

    public function testEscapeKeepsTextWithInvalidUtf8(): void
    {
        $this->assertSame("caf\u{FFFD} &lt;b&gt;", (new ViewEngine($this->dir))->e("caf\xe9 <b>"));
    }

    public function testUuidRejectsTrailingNewline(): void
    {
        $this->assertFalse((new Uuid())->validate("123e4567-e89b-12d3-a456-426614174000\n"));
    }

    public function testPluralizeFWords(): void
    {
        $this->assertSame(
            ['Staffs', 'Tariffs', 'Chefs', 'Leaves', 'Knives', 'Shelves', 'Halves'],
            array_map(Stub::pluralize(...), ['Staff', 'Tariff', 'Chef', 'Leaf', 'Knife', 'Shelf', 'Half']),
        );
    }

    public function testTablePadsMultibyteCells(): void
    {
        $command = new class ('t', 't') extends Command {
            public function execute(array $args): int
            {
                $this->table(['n'], [['é'], ['ab']]);

                return 0;
            }
        };

        ob_start();
        $command->execute([]);
        $this->assertStringContainsString('| é  |', (string) ob_get_clean());
    }

    // --- helpers

    private function app(): Application
    {
        $app = new Application($this->dir);
        $app->routes(function ($r): void {
            $r->post('/api/req', Review42Controller::class, 'req');
            $r->get('/api/id/{id}', Review42Controller::class, 'id');
            $r->get('/api/enum', Review42Controller::class, 'enum');
            $r->get('/api/unencodable', Review42Controller::class, 'unencodable');
            $r->get('/api/badmessage', Review42Controller::class, 'badMessage');
            $r->get('/api/client', Review42Controller::class, 'client');
            $r->post('/api/readonly', Review42Controller::class, 'readonlyModel');
        });

        return $app;
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, mixed> $query
     * @param array<string, mixed> $server
     * @param array<string, mixed> $cookies
     */
    private function request(string $method, string $uri, array $body = [], array $query = [], array $server = [], array $cookies = []): Request
    {
        return new Request(
            server: ['REQUEST_METHOD' => $method, 'REQUEST_URI' => $uri] + $server,
            query: $query,
            body: $body,
            cookies: $cookies,
            files: [],
        );
    }

    private function handler(): Review42Handler
    {
        return new Review42Handler();
    }

    /** @param array<string, mixed> $config */
    private function authConfig(array $config = []): AuthConfig
    {
        return AuthConfig::fromArray($config + ['local' => ['signingKey' => str_repeat('k', 40)]]);
    }

    private function callbackMiddleware(
        LocalAuthProvider|OidcAuthProvider $provider,
        SessionManager $session,
        ?LoggerInterface $logger = null,
    ): AuthCallbackMiddleware {
        $config = $this->authConfig();
        $registry = new AuthProviderRegistry();
        $registry->register($provider);

        return new AuthCallbackMiddleware($config, $registry, $session, new AuthLoginRenderer($config, $registry), null, $logger);
    }

    /** @param string[] $calls */
    private function oidcProvider(array &$calls = []): OidcAuthProvider
    {
        $issuer = 'https://idp.example';
        $oidc = new class ($issuer, $this->dir . '/oidc', $calls) extends OidcProvider {
            /** @param string[] $calls */
            public function __construct(private readonly string $issuer, string $dir, private array &$calls)
            {
                parent::__construct($issuer . '/.well-known', $dir);
            }

            protected function fetchJson(string $url): array
            {
                $this->calls[] = $url;

                return str_ends_with($url, 'jwks') ? ['keys' => []] : ['issuer' => $this->issuer, 'jwks_uri' => $this->issuer . '/jwks'];
            }
        };

        return new class (AuthProviderConfig::fromArray('okta', ['type' => 'oidc', 'clientId' => 'c']), $this->dir, $oidc) extends OidcAuthProvider {
            protected function exchangeCode(string $code, string $codeVerifier): array
            {
                throw new SecurityException('HTTP request to https://internal.example/token failed.');
            }
        };
    }

    /**
     * @param array<string, mixed> $header
     * @param array<string, mixed> $payload
     */
    private static function token(array $header, array $payload): string
    {
        $encode = fn(array $data): string => rtrim(strtr(base64_encode((string) json_encode($data)), '+/', '-_'), '=');

        return $encode($header) . '.' . $encode($payload) . '.c2ln';
    }

    private function log(): string
    {
        return implode('', array_map(file_get_contents(...), glob($this->dir . '/*.log') ?: []));
    }
}

class Review42Dto extends Model
{
    public string $Name = '';
    #[Guarded]
    public ?string $Owner;
    protected bool $isAdmin = false;
    private string $role = 'user';
    public static string $shared = 'orig';

    /** @return array{bool, string, string} */
    public function internals(): array
    {
        unset($this->Owner);

        return [$this->isAdmin, $this->role, self::$shared];
    }
}

class Review42Readonly extends Model
{
    public readonly string $Name;
}

enum Review42Enum: string
{
    case A = 'a';
}

interface Review42Interface
{
}

class Review42Impl implements Review42Interface
{
    public function __construct(public readonly string $dsn)
    {
    }
}

class Review42Plain implements Review42Interface
{
}

class Review42Handler implements RequestHandlerInterface
{
    public ?Request $request = null;

    public function handle(Request $request): Response
    {
        $this->request = $request;

        return new Response(200);
    }
}

class Review42Session extends SessionManager
{
    /** @param array<string, mixed> $data */
    public function __construct(private array $data = [])
    {
        parent::__construct();
    }

    public function start(): void
    {
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->data[$key] ?? $default;
    }

    public function set(string $key, mixed $value): void
    {
        $this->data[$key] = $value;
    }

    public function remove(string $key): void
    {
        unset($this->data[$key]);
    }
}

class Review42Controller extends ApiController
{
    public function req(Request $request): Response
    {
        return $this->json(['body' => $request->body(), 'path' => $request->path(), 'x' => $request->getAttribute('x')]);
    }

    public function id(int $id): Response
    {
        return $this->json($id);
    }

    public function enum(Review42Enum $value = Review42Enum::A): Response
    {
        return $this->json($value);
    }

    public function unencodable(): Response
    {
        return $this->json("\xff");
    }

    public function badMessage(): Response
    {
        throw new NotFoundException("no \xff");
    }

    public function client(): Response
    {
        return $this->json([$this->request->ip(), $this->request->isSecure()]);
    }

    public function readonlyModel(Review42Readonly $model): Response
    {
        return $this->json($model);
    }
}
