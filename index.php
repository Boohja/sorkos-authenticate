<?php

declare(strict_types=1);

require __DIR__ . '/lib/f3/base.php';
require __DIR__ . '/app/services/Db.php';

spl_autoload_register(static function (string $class): void {
    $prefix = 'App\\';

    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }

    $parts = explode('\\', substr($class, strlen($prefix)));

    if (isset($parts[0])) {
        $parts[0] = strtolower($parts[0]);
    }

    $path = __DIR__ . '/app/' . implode('/', $parts) . '.php';

    if (is_file($path)) {
        require $path;
    }
});

$requestPath = rawurldecode((string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH));

$config ??= require __DIR__ . '/app/config/config.php';
$isAdminRequest = preg_match('~^/+(?:public/+)?(?:index\.php/+)?admin(?:/|$)~i', $requestPath) === 1;

if ($isAdminRequest) {
    $baseUrl = (string) ($config['app']['base_url'] ?? '');
    $baseUsesHttps = parse_url($baseUrl, PHP_URL_SCHEME) === 'https';
    $production = ($config['app']['env'] ?? '') === 'production';
    $https = !in_array(strtolower((string) ($_SERVER['HTTPS'] ?? '')), ['', 'off', '0'], true);
    $proxyIps = (array) ($config['app']['https_proxy_ips'] ?? []);
    if (!$https && ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? null) === 'https'
        && in_array($_SERVER['REMOTE_ADDR'] ?? null, $proxyIps, true)) {
        $https = true;
    }

    if ($https) {
        $_SERVER['HTTPS'] = 'on';
    }

    $secureCookie = $https || $production || $baseUsesHttps;
    if (!$https && $secureCookie) {
        header('Cache-Control: no-store');
        if ($baseUsesHttps) {
            // Use the configured origin. A 303 never forwards the password POST.
            header('Location: ' . rtrim($baseUrl, '/') . '/admin/login', true, 303);
        } else {
            http_response_code(403);
            header('Content-Type: text/plain; charset=UTF-8');
            echo 'Admin sign-in requires a configured HTTPS base URL.';
        }
        return;
    }

    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_name($https ? '__Host-sorkos-admin' : 'sorkos-admin-local');

        $sessionStarted = session_start([
            'use_strict_mode' => 1,
            'use_only_cookies' => 1,
            'use_trans_sid' => 0,
            'cookie_secure' => $secureCookie,
            'cookie_httponly' => true,
            'cookie_samesite' => 'Lax',
            'cookie_domain' => '',
            'cookie_path' => '/',
        ]);

        if (!$sessionStarted) {
            http_response_code(503);
            header('Cache-Control: no-store');
            header('Content-Type: text/plain; charset=UTF-8');
            echo 'The admin session could not be started.';
            return;
        }
    }
} elseif (session_status() !== PHP_SESSION_ACTIVE) {
    $secureCookie = parse_url((string) ($config['app']['base_url'] ?? ''), PHP_URL_SCHEME) === 'https'
        || !in_array(strtolower((string) ($_SERVER['HTTPS'] ?? '')), ['', 'off', '0'], true);
    session_start([
        'use_strict_mode' => 1,
        'use_only_cookies' => 1,
        'use_trans_sid' => 0,
        'cookie_secure' => $secureCookie,
        'cookie_httponly' => true,
        'cookie_samesite' => 'Lax',
    ]);
}

$f3 = Base::instance();

$f3->set('TEMP', __DIR__ . '/tmp/');
$f3->set('AUTOLOAD', __DIR__ . '/app/controllers/|' . __DIR__ . '/app/models/|' . __DIR__ . '/app/services/');
$f3->set('DEBUG', (int) ($config['app']['debug'] ?? 0));
$f3->set('APP_CONFIG', $config);
$f3->set('UI', __DIR__ . '/app/views/');
$f3->set('LOCALES', __DIR__ . '/app/lang/');
$f3->set('LANGUAGE', 'en');
$f3->set('REROUTE_TRAILING_SLASH', false);
$f3->set('layout_variant', '');
$f3->set('client_back_url', '');
$f3->set('client_back_label', '');
$f3->set('about_url', '/about/');
$f3->set('privacy_url', '/privacy/');
$f3->set('return_to', '');

if (!empty($config['app']['timezone'])) {
    date_default_timezone_set($config['app']['timezone']);
}

$f3->set('DB', new App\Services\Db($config['db'] ?? []));

require __DIR__ . '/app/routes.php';

$f3->run();
