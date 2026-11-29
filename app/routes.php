<?php

declare(strict_types=1);

$f3 = Base::instance();

$f3->route('GET /', function (Base $f3): void {
    (new App\Controllers\HomeController())->index($f3);
});

$f3->route(['GET /docs', 'GET /docs/'], function (Base $f3): void {
    (new App\Controllers\DocsController())->index($f3);
});

$f3->route(['GET /about', 'GET /about/'], function (Base $f3): void {
    (new App\Controllers\HomeController())->about($f3);
});

$f3->route(['GET /privacy', 'GET /privacy/'], function (Base $f3): void {
    (new App\Controllers\HomeController())->privacy($f3);
});

$f3->route(['GET /account', 'GET /account/'], function (Base $f3): void {
    (new App\Controllers\HomeController())->account($f3);
});

$f3->route('POST /account/avatar', function (Base $f3): void {
    (new App\Controllers\AvatarController())->change($f3, false);
});

$f3->route('POST /account/avatar/delete', function (Base $f3): void {
    (new App\Controllers\AvatarController())->change($f3, true);
});

$f3->route('GET /avatars/@key', function (Base $f3, array $params): void {
    (new App\Controllers\AvatarController())->image($f3, $params);
});

$f3->route('POST /account/display-name', function (Base $f3): void {
    (new App\Controllers\HomeController())->updateDisplayName($f3);
});

$f3->route('GET /account/clients/@id', function (Base $f3, array $params): void {
    (new App\Controllers\HomeController())->clientDetail($f3, $params);
});

$f3->route('POST /account/clients/@id/sessions/@session_id/revoke', function (Base $f3, array $params): void {
    (new App\Controllers\HomeController())->revokeClientSession($f3, $params);
});

$f3->route('POST /account/clients/@id/sessions/revoke-all', function (Base $f3, array $params): void {
    (new App\Controllers\HomeController())->revokeAllClientSessions($f3, $params);
});

$f3->route('POST /account/clients/@id/logout-all', function (Base $f3, array $params): void {
    (new App\Controllers\HomeController())->logoutClientEverywhere($f3, $params);
});

$f3->route(['GET /profile', 'GET /profile/'], function (Base $f3): void {
    $f3->reroute('/account');
});

$f3->route('GET /docs/api', function (Base $f3): void {
    (new App\Controllers\DocsController())->api($f3);
});

$f3->route('GET /docs/openapi.json', function (Base $f3): void {
    (new App\Controllers\DocsController())->openapi($f3);
});

$f3->route('GET /docs/workflow', function (Base $f3): void {
    (new App\Controllers\DocsController())->workflow($f3);
});

$f3->route('GET /docs/client-contract', function (Base $f3): void {
    (new App\Controllers\DocsController())->clientContract($f3);
});

$f3->route(['GET /internal/cleanup', 'POST /internal/cleanup'], function (Base $f3): void {
    (new App\Controllers\TasksController())->housekeeping($f3);
});


$f3->route('GET /login', function (Base $f3): void {
    (new App\Controllers\AuthController())->login($f3);
});

foreach ([
    'GET /login/email' => 'emailForm',
    'POST /login/email' => 'sendEmailCode',
    'GET /login/email/verify' => 'emailCodeForm',
    'POST /login/email/verify' => 'verifyEmailCode',
] as $route => $method) {
    $f3->route($route, function (Base $f3) use ($method): void {
        (new App\Controllers\AuthController())->$method($f3, true);
    });
}

foreach (['/login/passkey' => 'direct', '/authorize/passkey' => 'client', '/account/passkeys' => 'account'] as $path => $purpose) {
    $steps = $purpose === 'account' ? ['options', 'verify', 'delete'] : ['options', 'verify'];
    foreach ($steps as $step) {
        $f3->route('POST ' . $path . '/' . $step, function (Base $f3) use ($purpose, $step): void {
            (new App\Controllers\AuthController())->passkey($f3, $purpose, $step);
        });
    }
}

$f3->route('GET /authorize', function (Base $f3): void {
    (new App\Controllers\AuthController())->authorize($f3);
});

$f3->route('POST /authorize/continue', function (Base $f3): void {
    (new App\Controllers\AuthController())->continueExistingSession($f3);
});

$f3->route('POST /authorize/use-another-account', function (Base $f3): void {
    (new App\Controllers\AuthController())->useAnotherAccount($f3);
});

$f3->route('POST /token', function (Base $f3): void {
    (new App\Controllers\ApiController())->token($f3);
});

$f3->route('POST /client/sessions/introspect', function (Base $f3): void {
    (new App\Controllers\ApiController())->introspectClientSession($f3);
});
$f3->route('POST /client/connections/revoke', function (Base $f3): void {
    (new App\Controllers\ApiController())->revokeClientConnection($f3);
});

$f3->route(['GET /logout', 'POST /logout'], function (Base $f3): void {
    (new App\Controllers\ApiController())->logout($f3);
});

$f3->route('GET /oauth/email', function (Base $f3): void {
    (new App\Controllers\AuthController())->emailForm($f3);
});

$f3->route('POST /oauth/email', function (Base $f3): void {
    (new App\Controllers\AuthController())->sendEmailCode($f3);
});

$f3->route('GET /oauth/email/verify', function (Base $f3): void {
    (new App\Controllers\AuthController())->emailCodeForm($f3);
});

$f3->route('POST /oauth/email/verify', function (Base $f3): void {
    (new App\Controllers\AuthController())->verifyEmailCode($f3);
});

$f3->route('GET /setup', function (Base $f3): void {
    (new App\Controllers\SetupController())->show($f3);
});

$f3->route('POST /setup/verify', function (Base $f3): void {
    (new App\Controllers\SetupController())->verify($f3);
});

$f3->route('GET /admin', function (Base $f3): void {
    $f3->reroute('/admin/clients');
});

$f3->route('GET /admin/login', function (Base $f3): void {
    (new App\Controllers\AdminController())->loginForm($f3);
});

$f3->route('POST /admin/login', function (Base $f3): void {
    (new App\Controllers\AdminController())->login($f3);
});

$f3->route('POST /admin/logout', function (Base $f3): void {
    (new App\Controllers\AdminController())->logout($f3);
});

$f3->route('GET /admin/clients', function (Base $f3): void {
    (new App\Controllers\AdminController())->clients($f3);
});

$f3->route('GET /admin/clients/@id', function (Base $f3): void {
    (new App\Controllers\AdminController())->clientDetail($f3);
});

$f3->route('GET|POST /admin/clients/new', function (Base $f3): void {
    (new App\Controllers\AdminController())->clientEditor($f3, 'create');
});

$f3->route('GET|POST /admin/clients/@id/edit', function (Base $f3): void {
    (new App\Controllers\AdminController())->clientEditor($f3, 'edit');
});

$f3->route('GET|POST /admin/clients/@id/duplicate', function (Base $f3): void {
    (new App\Controllers\AdminController())->clientEditor($f3, 'duplicate');
});
