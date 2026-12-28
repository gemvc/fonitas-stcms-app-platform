<?php

declare(strict_types=1);

namespace Fonitas\Platform\Installation;

/** Serves the first-install wizard until a private .env exists. */
final class InstallController
{
    public static function handle(string $root): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start([
                'cookie_httponly' => true,
                'cookie_samesite' => 'Lax',
                'use_strict_mode' => true,
            ]);
        }
        $finished = ($_SESSION['fonitas_install_done'] ?? false) === true;
        if (!InstallWizard::needed($root) && !$finished) {
            http_response_code(404);
            header('Content-Type: text/plain; charset=utf-8');
            echo 'Not found';
            return;
        }
        $wizard = new InstallWizard($root);
        $saved = $_SESSION['fonitas_install'] ?? null;
        if (is_array($saved) && is_array($saved['data'] ?? null) && is_string($saved['step'] ?? null)) {
            $wizard->restore($saved['data'], $saved['step']);
        }
        $wizard->bindRequestOrigin(self::requestOrigin());
        $lang = (($_GET['lang'] ?? '') === 'de' || (($_POST['lang'] ?? '') === 'de')) ? 'de' : 'en';
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        if ($method === 'POST') {
            $csrf = $_POST['csrf'] ?? null;
            $expected = $_SESSION['fonitas_install_csrf'] ?? '';
            if (!is_string($csrf) || !is_string($expected) || $expected === '' || !hash_equals($expected, $csrf)) {
                http_response_code(403);
                echo 'Invalid CSRF token';
                return;
            }
            $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : 'next';
            if ($action === 'write') {
                if ($wizard->write()) {
                    $_SESSION['fonitas_install_done'] = true;
                }
            } elseif ($action === 'back') {
                $wizard->back();
            } else {
                $wizard->apply($_POST);
            }
            $_SESSION['fonitas_install'] = ['step' => $wizard->step(), 'data' => $wizard->data()];
            header('Location: /install?lang=' . $lang, true, 303);
            return;
        }
        if ($method !== 'GET' && $method !== 'HEAD') {
            header('Allow: GET, HEAD, POST');
            http_response_code(405);
            return;
        }
        if (!isset($_SESSION['fonitas_install_csrf']) || !is_string($_SESSION['fonitas_install_csrf'])) {
            $_SESSION['fonitas_install_csrf'] = bin2hex(random_bytes(32));
        }
        header('Content-Type: text/html; charset=utf-8');
        echo $wizard->render($lang, (string) $_SESSION['fonitas_install_csrf']);
    }

    private static function requestOrigin(): string
    {
        $host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
        if ($host === '' || preg_match('/\A(?:localhost|127\.0\.0\.1)(?::[0-9]{1,5})?\z/', $host) !== 1) {
            $https = (($_SERVER['HTTPS'] ?? '') === 'on');
            return ($https ? 'https://' : 'http://') . $host;
        }
        return 'http://' . $host;
    }
}
