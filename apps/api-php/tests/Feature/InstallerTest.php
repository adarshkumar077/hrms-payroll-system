<?php

namespace Tests\Feature;

use App\Services\Install\Installer;
use Tests\TestCase;

class InstallerTest extends TestCase
{
    private string $lock;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lock = storage_path('app/installed.lock');
        @unlink($this->lock);
        $this->setToken('secret-token');
        // Never run real migrate/config:cache from a test.
        $this->app->bind(Installer::class, fn () => new class extends Installer
        {
            public function allOk(array $checks): bool
            {
                return true; // no .env in the test checkout
            }

            public function run(): array
            {
                return ['fake run'];
            }
        });
    }

    protected function tearDown(): void
    {
        @unlink($this->lock);
        $this->setToken(null);
        parent::tearDown();
    }

    private function setToken(?string $t): void
    {
        if ($t === null) {
            putenv('INSTALL_TOKEN');
            unset($_ENV['INSTALL_TOKEN'], $_SERVER['INSTALL_TOKEN']);
        } else {
            putenv("INSTALL_TOKEN={$t}");
            $_ENV['INSTALL_TOKEN'] = $_SERVER['INSTALL_TOKEN'] = $t;
        }
    }

    public function test_disabled_without_token_env(): void
    {
        $this->setToken(null);
        $this->get('/install?token=secret-token')->assertNotFound();
    }

    public function test_token_required(): void
    {
        $this->get('/install')->assertForbidden();
        $this->get('/install?token=wrong')->assertForbidden();
        $this->post('/install', ['token' => 'wrong'])->assertForbidden();
    }

    public function test_valid_token_shows_checks_and_runs(): void
    {
        $this->get('/install?token=secret-token')->assertOk()
            ->assertSee('PHP extension pdo_pgsql', false)->assertSee('Database connection', false);
        $this->post('/install', ['token' => 'secret-token'])->assertOk()->assertSee('fake run', false);
    }

    public function test_lock_disables_installer(): void
    {
        file_put_contents($this->lock, 'x');
        $this->get('/install?token=secret-token')->assertNotFound();
        $this->post('/install', ['token' => 'secret-token'])->assertNotFound();
    }
}
