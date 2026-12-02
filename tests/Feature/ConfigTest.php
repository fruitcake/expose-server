<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class ConfigTest extends TestCase
{
    protected const VARIABLES = ['ADMIN_USERNAME', 'ADMIN_PASSWORD', 'VALIDATE_AUTH_TOKENS', 'DB_DATABASE'];

    protected $original = [];

    public function setUp(): void
    {
        parent::setUp();

        foreach (self::VARIABLES as $name) {
            $this->original[$name] = $_SERVER[$name] ?? null;
            $this->set($name, null);
        }
    }

    public function tearDown(): void
    {
        foreach ($this->original as $name => $value) {
            $this->set($name, $value);
        }

        parent::tearDown();
    }

    #[Test]
    public function it_has_no_admin_users_without_credentials_in_the_environment()
    {
        $this->assertSame([], $this->config()['users']);

        $this->set('ADMIN_USERNAME', 'admin');
        $this->assertSame([], $this->config()['users']);

        $this->set('ADMIN_USERNAME', null);
        $this->set('ADMIN_PASSWORD', 'secret');
        $this->assertSame([], $this->config()['users']);
    }

    #[Test]
    public function it_takes_the_admin_user_from_the_environment()
    {
        $this->set('ADMIN_USERNAME', 'admin');
        $this->set('ADMIN_PASSWORD', 'secret');

        $this->assertSame(['admin' => 'secret'], $this->config()['users']);
    }

    #[Test]
    #[DataProvider('booleans')]
    public function it_reads_the_auth_token_validation_as_a_boolean(?string $value, bool $expected)
    {
        $this->set('VALIDATE_AUTH_TOKENS', $value);

        $this->assertSame($expected, $this->config()['validate_auth_tokens']);
    }

    public static function booleans(): array
    {
        return [
            'not set' => [null, false],
            'true' => ['true', true],
            '1' => ['1', true],
            'on' => ['on', true],
            'yes' => ['yes', true],
            'false' => ['false', false],
            '0' => ['0', false],
            'off' => ['off', false],
            'empty' => ['', false],
            'nonsense' => ['maybe', false],
        ];
    }

    #[Test]
    public function it_takes_the_database_path_from_the_environment()
    {
        $this->assertStringEndsWith('expose.db', $this->config()['database']);

        $this->set('DB_DATABASE', '/tmp/other.db');

        $this->assertSame('/tmp/other.db', $this->config()['database']);
    }

    protected function config(): array
    {
        return require __DIR__.'/../../config/expose-server.php';
    }

    protected function set(string $name, ?string $value): void
    {
        if (is_null($value)) {
            unset($_SERVER[$name], $_ENV[$name]);
            putenv($name);

            return;
        }

        $_SERVER[$name] = $_ENV[$name] = $value;
        putenv("{$name}={$value}");
    }
}
