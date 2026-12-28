<?php

namespace App\Http\Controllers;

use App\Services\Install\Installer;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** Token-protected one-time installer (no sessions/CSRF; the token IS the credential). */
class InstallController
{
    public function __construct(private Installer $installer) {}

    public function show(Request $request): Response
    {
        if (! $this->installer->enabled()) {
            abort(404);
        }
        $token = $request->query('token');
        if (! is_string($token) || ! $this->installer->tokenValid($token)) {
            return $this->page('Installer', '<p>Open this page as <code>/install?token=YOUR_INSTALL_TOKEN</code> (the value of INSTALL_TOKEN in .env).</p>', 403);
        }

        return $this->checksPage($token);
    }

    public function run(Request $request): Response
    {
        if (! $this->installer->enabled()) {
            abort(404);
        }
        $token = $request->input('token', $request->query('token'));
        if (! is_string($token) || ! $this->installer->tokenValid($token)) {
            return $this->page('Installer', '<p>Invalid or missing token.</p>', 403);
        }
        if (! $this->installer->allOk($this->installer->checks())) {
            return $this->checksPage($token, 'Fix the failing checks first.');
        }
        try {
            $log = $this->installer->run();
        } catch (\Throwable $e) {
            return $this->page('Install failed', '<p class="bad">'.e($e->getMessage()).'</p><p>Fix the problem and reload this page.</p>', 500);
        }
        $li = implode('', array_map(fn ($l) => '<li>'.e($l).'</li>', $log));

        return $this->page('Installed', "<ul>{$li}</ul><p class=\"ok\"><b>Done.</b> The installer is now locked.</p>"
            .'<p><b>Next:</b> open <code>.env</code> in File Manager and delete the INSTALL_TOKEN line (the lock already disables /install). Then check <a href="/api/v1/health">/api/v1/health</a>.</p>');
    }

    private function checksPage(string $token, string $note = ''): Response
    {
        $checks = $this->installer->checks();
        $rows = '';
        foreach ($checks as $c) {
            $rows .= '<tr><td>'.e($c['name']).'</td><td class="'.($c['ok'] ? 'ok' : 'bad').'">'.($c['ok'] ? 'OK' : 'FAIL').'</td><td>'.e($c['detail']).'</td></tr>';
        }
        $form = $this->installer->allOk($checks)
            ? '<form method="post" action="/install"><input type="hidden" name="token" value="'.e($token).'"><button type="submit">Run install</button></form>'
            : '<p class="bad">Resolve the failing checks, then reload this page.</p>';

        return $this->page('EITF HRMS installer', ($note ? '<p class="bad">'.e($note).'</p>' : '')."<table>{$rows}</table>{$form}");
    }

    private function page(string $title, string $body, int $status = 200): Response
    {
        $html = '<!doctype html><html><head><meta charset="utf-8"><meta name="robots" content="noindex">'
            .'<meta name="viewport" content="width=device-width,initial-scale=1"><title>'.e($title).'</title>'
            .'<style>body{font:15px system-ui,sans-serif;max-width:720px;margin:2rem auto;padding:0 1rem}table{border-collapse:collapse;width:100%}'
            .'td{border-bottom:1px solid #ddd;padding:6px}.ok{color:#0a7d27}.bad{color:#b00020}button{padding:.6rem 1.2rem;font-size:1rem}</style></head>'
            .'<body><h1>'.e($title).'</h1>'.$body.'</body></html>';

        return response($html, $status)->header('Content-Type', 'text/html; charset=utf-8')->header('Cache-Control', 'no-store');
    }
}
