<?php

namespace App\Services\Install;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * One-time web installer used on shared hosting where there is no SSH.
 * Kept free of HTTP concerns so it can be swapped in tests.
 */
class Installer
{
    public const REQUIRED_EXTENSIONS = ['pdo_pgsql', 'bcmath', 'mbstring', 'gd', 'intl', 'zip', 'fileinfo', 'openssl'];

    public function lockPath(): string
    {
        return storage_path('app/installed.lock');
    }

    public function isLocked(): bool
    {
        return is_file($this->lockPath());
    }

    /** True when the installer may be used at all. */
    public function enabled(): bool
    {
        return (string) env('INSTALL_TOKEN', '') !== '' && ! $this->isLocked();
    }

    public function tokenValid(?string $given): bool
    {
        $expected = (string) env('INSTALL_TOKEN', '');

        return $expected !== '' && is_string($given) && hash_equals($expected, $given);
    }

    /** @return list<array{name:string,ok:bool,detail:string}> */
    public function checks(): array
    {
        $rows = [];
        $rows[] = ['name' => 'PHP version >= 8.2', 'ok' => version_compare(PHP_VERSION, '8.2.0', '>='), 'detail' => PHP_VERSION];
        foreach (self::REQUIRED_EXTENSIONS as $ext) {
            $ok = extension_loaded($ext);
            $rows[] = ['name' => "PHP extension {$ext}", 'ok' => $ok, 'detail' => $ok ? 'loaded' : 'MISSING (enable in cPanel > Select PHP Version)'];
        }
        try {
            DB::connection()->getPdo();
            $rows[] = ['name' => 'Database connection', 'ok' => true, 'detail' => 'connected to '.config('database.connections.'.config('database.default').'.database')];
        } catch (\Throwable $e) {
            $rows[] = ['name' => 'Database connection', 'ok' => false, 'detail' => 'FAILED: '.$this->scrub($e->getMessage())];
        }
        foreach ([storage_path(), base_path('bootstrap/cache')] as $dir) {
            $ok = is_dir($dir) && is_writable($dir);
            $rows[] = ['name' => 'Writable '.basename(dirname($dir)).'/'.basename($dir), 'ok' => $ok, 'detail' => $ok ? 'writable' : 'NOT writable (set permissions to 755/775 in File Manager)'];
        }
        $hasEnv = is_file(base_path('.env'));
        $rows[] = ['name' => '.env file present', 'ok' => $hasEnv, 'detail' => $hasEnv ? 'found' : 'missing (create from env.production.template)'];

        return $rows;
    }

    /** @param list<array{ok:bool}> $checks */
    public function allOk(array $checks): bool
    {
        foreach ($checks as $c) {
            if (! $c['ok']) {
                return false;
            }
        }

        return true;
    }

    /** @return list<string> log lines. Throws on a failed step. */
    public function run(): array
    {
        $log = [];

        foreach (['app/public', 'app/private', 'framework/cache/data', 'framework/sessions', 'framework/views', 'framework/testing', 'logs'] as $d) {
            if (! is_dir(storage_path($d))) {
                @mkdir(storage_path($d), 0775, true);
            }
        }

        $log[] = $this->ensureAppKey();
        $log[] = 'migrate: '.$this->artisan('migrate', ['--force' => true]);
        $log[] = 'storage:link: '.$this->linkStorage();
        $log[] = 'config:cache: '.$this->artisan('config:cache');
        $log[] = 'route:cache: '.$this->artisan('route:cache');

        file_put_contents($this->lockPath(), 'installed '.gmdate('c')."\n");
        $log[] = 'wrote storage/app/installed.lock';

        return $log;
    }

    private function ensureAppKey(): string
    {
        $envFile = base_path('.env');
        $contents = is_file($envFile) ? (string) file_get_contents($envFile) : '';
        if (preg_match('/^APP_KEY=(.*)$/m', $contents, $m) && trim($m[1], " \t\"'") !== '') {
            return 'APP_KEY already present';
        }
        $key = 'base64:'.base64_encode(random_bytes(32));
        if (preg_match('/^APP_KEY=.*$/m', $contents)) {
            $contents = preg_replace('/^APP_KEY=.*$/m', 'APP_KEY='.$key, $contents);
        } else {
            $contents = rtrim($contents)."\nAPP_KEY={$key}\n";
        }
        if (@file_put_contents($envFile, $contents) === false) {
            throw new \RuntimeException('Cannot write .env to store APP_KEY');
        }
        // Make the new key visible to this process (config:cache re-reads env).
        putenv("APP_KEY={$key}");
        $_ENV['APP_KEY'] = $_SERVER['APP_KEY'] = $key;
        config(['app.key' => $key]);

        return 'generated APP_KEY';
    }

    private function artisan(string $cmd, array $args = []): string
    {
        $code = Artisan::call($cmd, $args);
        $out = trim(Artisan::output());
        if ($code !== 0) {
            throw new \RuntimeException("{$cmd} failed (exit {$code}): ".$this->scrub($out));
        }

        return 'ok';
    }

    private function linkStorage(): string
    {
        $link = public_path('storage');
        if (is_link($link) || is_dir($link)) {
            return 'already present';
        }
        try {
            if (@symlink(storage_path('app/public'), $link)) {
                return 'symlink created';
            }
        } catch (\Throwable) {
            // fall through to copy
        }
        // Symlinks blocked: copy instead (repeat when public files change).
        $this->copyDir(storage_path('app/public'), $link);

        return 'symlinks blocked, copied files to public/storage';
    }

    private function copyDir(string $from, string $to): void
    {
        @mkdir($to, 0755, true);
        foreach (scandir($from) ?: [] as $f) {
            if ($f === '.' || $f === '..' || $f === '.gitignore') {
                continue;
            }
            is_dir("$from/$f") ? $this->copyDir("$from/$f", "$to/$f") : copy("$from/$f", "$to/$f");
        }
    }

    /** Never echo the DB password back to the browser. */
    private function scrub(string $s): string
    {
        $pw = (string) config('database.connections.'.config('database.default').'.password');

        return $pw !== '' ? str_replace($pw, '***', $s) : $s;
    }
}
