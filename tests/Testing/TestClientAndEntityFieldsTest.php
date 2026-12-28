<?php

declare(strict_types=1);

namespace Tests\Testing;

use Melodic\Console\Make\MakeEntityCommand;
use Melodic\Core\Application;
use Melodic\Data\DbContext;
use Melodic\Data\DbContextInterface;
use Melodic\Http\Middleware\JsonBodyParserMiddleware;
use Melodic\Security\ApiAuthenticationMiddleware;
use Melodic\Security\AuthorizationMiddleware;
use Melodic\Security\SecurityServiceProvider;
use Melodic\Testing\TestClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Generates an entity with fields, then drives the generated code over HTTP. */
class TestClientAndEntityFieldsTest extends TestCase
{
    private string $dir;
    private string $cwd;

    protected function setUp(): void
    {
        $this->cwd = (string) getcwd();
        $this->dir = sys_get_temp_dir() . '/melodic_fields_' . bin2hex(random_bytes(6));
        mkdir($this->dir);
        chdir($this->dir);
    }

    protected function tearDown(): void
    {
        chdir($this->cwd);
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }

        rmdir($this->dir);
    }

    public function testGeneratedResourceWorksEndToEnd(): void
    {
        $namespace = 'Gen' . bin2hex(random_bytes(4));
        // A list of directories is valid PSR-4 configuration too.
        file_put_contents('composer.json', json_encode(['autoload' => ['psr-4' => [$namespace . '\\' => ['src/']]]]));

        $this->assertSame(0, $this->make('Gadget', 'name:string', 'price:float', 'active:bool', 'soldAt:datetime?'));

        $autoload = function (string $class) use ($namespace): void {
            if (str_starts_with($class, $namespace . '\\')) {
                require $this->dir . '/src/' . str_replace('\\', '/', substr($class, strlen($namespace) + 1)) . '.php';
            }
        };
        spl_autoload_register($autoload);

        try {
            $this->exerciseResource($namespace . '\Controllers\GadgetController');
        } finally {
            spl_autoload_unregister($autoload);
        }
    }

    private function exerciseResource(string $controller): void
    {
        $db = new DbContext('sqlite::memory:');
        $db->command('CREATE TABLE gadgets (id INTEGER PRIMARY KEY, name TEXT NOT NULL, price REAL NOT NULL, active INT NOT NULL, soldAt TEXT)');

        $app = new Application($this->dir);
        $app->getConfiguration()->set('auth.local.signingKey', str_repeat('k', 40));
        $app->register(new SecurityServiceProvider());
        $app->services(fn($c) => $c->instance(DbContextInterface::class, $db));
        $app->addMiddleware(new JsonBodyParserMiddleware());
        $app->routes(fn($r) => $r->group(
            '/api',
            fn($r) => $r->apiResource('/gadgets', $controller),
            middleware: [ApiAuthenticationMiddleware::class, AuthorizationMiddleware::class],
            attributes: ['entitlements' => ['admin']],
        ));

        $anonymous = new TestClient($app);
        $client = $anonymous->actingAs(['sub' => '7', 'entitlements' => ['admin']]);

        $this->assertSame(401, $anonymous->get('/api/gadgets')->getStatusCode());
        $this->assertSame(403, $anonymous->actingAs(['sub' => '8'])->get('/api/gadgets')->getStatusCode());

        $invalid = $client->postJson('/api/gadgets', ['price' => 1]);
        $this->assertSame(400, $invalid->getStatusCode());
        $this->assertSame(['name', 'active'], array_keys(TestClient::json($invalid)));

        $created = $client->postJson('/api/gadgets', ['name' => 'Lamp', 'price' => '9.5', 'active' => false, 'soldAt' => '2026-01-02T03:04:05+00:00']);
        $this->assertSame(201, $created->getStatusCode());
        $this->assertSame('Lamp', TestClient::json($created)['name']);

        $patched = TestClient::json($client->patchJson('/api/gadgets/1', ['active' => true, 'soldAt' => null]));
        $this->assertSame(['id' => 1, 'name' => 'Lamp', 'price' => 9.5, 'active' => true, 'soldAt' => null], $patched);

        $this->assertSame(200, $client->patchJson('/api/gadgets/1')->getStatusCode());
        $this->assertCount(1, TestClient::json($client->get('/api/gadgets?page=1')));
        $this->assertSame(204, $client->delete('/api/gadgets/1')->getStatusCode());
        $this->assertSame(404, $client->delete('/api/gadgets/1')->getStatusCode());
    }

    #[DataProvider('invalidFields')]
    public function testInvalidFieldsAreRejectedBeforeWriting(string ...$fields): void
    {
        file_put_contents('composer.json', '{"autoload":{"psr-4":{"App\\\\":"src/"}}}');

        $this->assertSame(1, $this->make('Gadget', ...$fields));
        $this->assertDirectoryDoesNotExist($this->dir . '/src');
    }

    /** @return array<string, string[]> */
    public static function invalidFields(): array
    {
        return [
            'no type' => ['name'],
            'unknown type' => ['name:money'],
            'injection' => ['name;drop:string'],
            'reserved' => ['id:int'],
            'duplicate' => ['name:string', 'Name:int'],
        ];
    }

    private function make(string ...$args): int
    {
        ob_start();

        try {
            return (new MakeEntityCommand())->execute($args);
        } finally {
            ob_end_clean();
        }
    }
}
