<?php

it('renders the admin login with a progressively enhanced OTP step', function (): void {
    $html = $this->renderView('admin_login.html', [
        'title' => 'Admin Login',
        'html_lang' => 'en',
        'active_nav' => 'admin',
        'login_error' => '',
        'csrf' => 'test-login-token',
    ]);

    expect($html)->toContain('data-admin-login-form')
        ->and($html)->toContain('name="csrf" value="test-login-token"')
        ->and($html)->toContain('autocomplete="username"')
        ->and($html)->toContain('autocomplete="current-password"')
        ->and($html)->toContain('autocomplete="one-time-code"')
        ->and($html)->toContain('data-admin-login-credentials')
        ->and($html)->toContain('data-admin-login-otp')
        ->and($html)->toContain('data-continue-label="Continue"')
        ->and($html)->toContain('data-submit-label="Sign In"');
});

it('renders the sign-in error and the current CSRF token on the same login form', function (): void {
    $html = $this->renderView('admin_login.html', [
        'title' => 'Admin Login',
        'html_lang' => 'en',
        'active_nav' => 'admin',
        'login_error' => 'This sign-in form is no longer valid. Try signing in again.',
        'csrf' => 'fresh-token',
    ]);

    expect($html)->toContain('role="alert">This sign-in form is no longer valid.')
        ->and($html)->toContain('action="/admin/login"')
        ->and($html)->toContain('name="csrf" value="fresh-token"')
        ->and($html)->toContain('autocomplete="one-time-code"');
});

it('renders enabled email login as a link and unavailable providers as disabled buttons', function (): void {
    $html = $this->renderView('login.html', [
        'title' => 'Example Login with Sorkos',
        'html_lang' => 'en',
        'active_nav' => '',
        'layout_variant' => 'split',
        'hide_split_header' => true,
        'client' => [
            'display_name' => 'Example App',
        ],
        'client_logo' => '',
        'providers' => [
            [
                'name' => 'email',
                'label' => 'Continue with E-Mail',
                'href' => '/oauth/email',
                'enabled' => true,
                'icon' => '',
            ],
            [
                'name' => 'google',
                'label' => 'Continue with Google',
                'href' => '',
                'enabled' => false,
                'icon' => '',
            ],
        ],
    ]);

    expect($html)->toContain('Example App')
        ->and($html)->toContain('href="/oauth/email"')
        ->and($html)->toContain('Continue with E-Mail')
        ->and($html)->toContain('Continue with Google')
        ->and($html)->toContain('aria-disabled="true" disabled')
        ->and($html)->toContain('What is Sorkos Login?')
        ->and($html)->not->toContain('Google and Discord are visible only as configured placeholders for now.');
});

it('renders the email address form with validation hooks and back navigation', function (): void {
    $html = $this->renderView('email_login.html', [
        'title' => 'Email Login',
        'html_lang' => 'en',
        'active_nav' => '',
        'layout_variant' => 'split',
        'hide_split_header' => true,
        'client' => ['display_name' => 'Example App'],
        'email_value' => 'user@example.com',
        'email_error_key' => 'email.invalid',
        'back_url' => '/authorize?client_id=example',
    ]);

    expect($html)->toContain('Sign in with E-Mail')
        ->and($html)->toContain('method="post" action="/oauth/email"')
        ->and($html)->toContain('name="email" type="email"')
        ->and($html)->toContain('value="user@example.com"')
        ->and($html)->toContain('Enter a valid email address.')
        ->and($html)->toContain('href="/authorize?client_id=example"');
});

it('renders six one-time-code inputs and preserves signed email flow parameters', function (): void {
    $html = $this->renderView('email_code.html', [
        'title' => 'Verify Email Login',
        'html_lang' => 'en',
        'active_nav' => '',
        'layout_variant' => 'split',
        'hide_split_header' => true,
        'client' => ['display_name' => 'Example App'],
        'code_sent_email' => 'user@example.com',
        'code_error_key' => 'email.code_invalid',
        'prefill_code' => '123456',
        'mail_sent' => false,
        'email_flow' => [
            'flow' => 'signed-flow',
            'sig' => 'signed-sig',
        ],
        'back_url' => '/oauth/email',
    ]);

    expect(substr_count($html, 'name="email_code_digit[]"'))->toBe(6)
        ->and($html)->toContain('data-code-form')
        ->and($html)->toContain('name="email_code_full" value="123456"')
        ->and($html)->toContain('name="flow" value="signed-flow"')
        ->and($html)->toContain('name="sig" value="signed-sig"')
        ->and($html)->toContain('The email could not be sent.')
        ->and($html)->toContain('The code is invalid, expired, or used too often.');
});

it('renders a logged-out account page without destructive account actions enabled', function (): void {
    $html = $this->renderView('account.html', [
        'title' => 'Account',
        'html_lang' => 'en',
        'active_nav' => '',
        'account_user' => null,
    ]);

    expect($html)->toContain('No active Sorkos session')
        ->and($html)->toContain('Back to landing page')
        ->and($html)->not->toContain('Delete Sorkos account');
});

it('renders connection timestamps, shared data, and the configured project deletion link', function (): void {
    $html = $this->renderView('account.html', [
        'title' => 'Account',
        'html_lang' => 'en',
        'active_nav' => '',
        'account_user' => [
            'display_name' => 'Matt',
            'email' => 'matt@example.test',
        ],
        'account_user_label' => 'Matt',
        'account_user_initial' => 'M',
        'account_avatar_url' => '',
        'account_provider_label' => 'E-Mail',
        'account_show_identity_details' => false,
        'account_can_edit_display_name' => true,
        'account_display_name_updated' => false,
        'account_has_clients' => true,
        'account_display_name_action' => '/account/display-name?return_to=%2Fauthorize%3Fclient_id%3Dpulse',
        'account_return_url' => '/authorize?client_id=pulse',
        'account_return_label' => 'Back to sign in',
        'account_clients' => [[
            'id' => 7,
            'detail_url' => '/account/clients/7',
            'display_name' => 'Local Pulse',
            'icon' => 'https://pulse.test/icon.svg',
            'initial' => 'L',
            'connected_label' => 'Connected since Jul 3, 2026',
            'last_used_label' => 'Last used Jul 28, 2026',
            'shared_data' => ['Sorkos account ID', 'Email address'],
            'deletion_url' => 'https://pulse.test/account/delete',
            'deletion_label' => 'Open account deletion in Local Pulse',
        ]],
    ]);

    expect($html)->toContain('Connected since Jul 3, 2026')
        ->and($html)->toContain('Last used Jul 28, 2026')
        ->and($html)->toContain('src="https://pulse.test/icon.svg"')
        ->and($html)->toContain('class="account-client-row"')
        ->and($html)->toContain('href="/account/clients/7"')
        ->and($html)->not->toContain('<details')
        ->and($html)->not->toContain('account-client-access')
        ->and($html)->not->toContain('verification status')
        ->and($html)->not->toContain('This action is disabled.')
        ->and($html)->not->toContain('href="https://pulse.test/account/delete"')
        ->and($html)->not->toContain('Open account deletion in Local Pulse')
        ->and($html)->toContain('href="/authorize?client_id=pulse"')
        ->and($html)->toContain('Back to sign in')
        ->and($html)->toContain('action="/account/display-name?return_to=%2Fauthorize%3Fclient_id%3Dpulse"')
        ->and($html)->not->toContain('href="https://pulse.test"');
});

it('renders client details with shared data and individually revocable sessions', function (): void {
    $html = $this->renderView('account_client.html', [
        'title' => 'Local Pulse - Account',
        'html_lang' => 'en',
        'active_nav' => '',
        'account_client_status_key' => 'account.session_invalidated',
        'account_client' => [
            'id' => 7,
            'display_name' => 'Local Pulse',
            'domain' => 'pulse.test',
            'icon' => '',
            'initial' => 'L',
            'connected_label' => 'Connected since Jul 3, 2026',
            'last_used_label' => 'Last used Jul 28, 2026',
            'shared_data' => ['Sorkos account ID', 'Email address'],
            'deletion_url' => 'https://pulse.test/account/delete',
            'deletion_label' => 'Open account deletion in Local Pulse',
            'has_remote_logout' => true,
        ],
        'account_client_sessions' => [[
            'id' => 41,
            'description' => 'Chrome on Windows',
            'created_label' => 'Started Jul 3, 2026, 10:00',
            'last_used_label' => 'Last used Jul 28, 2026, 12:00',
            'is_current' => true,
        ]],
    ]);

    expect($html)->toContain('Chrome on Windows')
        ->and($html)->toContain('This browser')
        ->and($html)->toContain('Email address')
        ->and($html)->toContain('action="/account/clients/7/sessions/41/revoke"')
        ->and($html)->toContain('action="/account/clients/7/sessions/revoke-all"')
        ->and($html)->toContain('action="/account/clients/7/logout-all"')
        ->and($html)->toContain('Log out on all devices')
        ->and($html)->toContain('The session was invalidated.');
});

it('renders account actions and shared interaction feedback hooks', function (): void {
    $html = $this->renderView('home.html', [
        'title' => 'Sorkos Login',
        'html_lang' => 'en',
        'active_nav' => 'home',
        'layout_variant' => 'split',
        'hide_split_header' => false,
        'current_user' => ['id' => 1],
        'current_user_label' => 'Matt Manage',
    ]);

    expect($html)->toContain('data-transition-to-standard')
        ->and($html)->toContain('method="post" action="/logout"')
        ->and($html)->toContain('Log out')
        ->and($html)->toContain('/js/app.js?v=admin-single-form');
});

it('documents local product logout as the default and central logout as a special case', function (): void {
    $html = $this->renderView('docs_workflow.html', [
        'title' => 'Workflow - Sorkos Login',
        'html_lang' => 'en',
        'active_nav' => 'docs',
        'request_origin' => 'https://auth.example.test',
    ]);

    expect($html)->toContain('Default product logout:')
        ->and($html)->toContain('destroys only its own local product session')
        ->and($html)->toContain('must not call or redirect to the Sorkos Login')
        ->and($html)->toContain('Special case — explicit Sorkos logout:')
        ->and($html)->toContain('Do not use this endpoint for a normal product logout.')
        ->and($html)->toContain('Optional all-device revocation:')
        ->and($html)->toContain('implement the signed endpoint')
        ->and($html)->toContain('client endpoint contract')
        ->and($html)->not->toContain('settings_json');
});

it('renders client details with links to edit or duplicate', function (): void {
    $service = new App\Services\ClientConfigurationService();
    $client = [
        'id' => 7,
        'display_name' => 'Local Pulse',
        'branding_json' => json_encode(['icon' => '/img/pulse.svg']),
        'settings_json' => json_encode(['response_types' => ['code']]),
    ];
    $html = $this->renderView('admin_client_detail.html', [
        'title' => 'Admin Client',
        'html_lang' => 'en',
        'active_nav' => 'admin',
        'client' => $client + [
            'name' => 'local-pulse',
            'client_id' => 'local-pulse',
            'domain' => 'pulse.test',
            'is_active' => 1,
            'is_confidential' => 1,
            'created_at' => '2026-07-01 12:00:00',
            'updated_at' => '2026-07-28 12:00:00',
            'default_language' => 'en',
            'allowed_languages' => 'en,de',
            'enabled_providers' => 'email',
        ],
        'redirect_uris' => [],
        'has_secret' => true,
        'has_signing_key' => true,
        'configuration_groups' => $service->groups($client),
    ]);

    expect($html)->toContain('Icon URL')
        ->and($html)->toContain('/img/pulse.svg')
        ->and($html)->not->toContain('Response types')
        ->and($html)->toContain('Signed Auth Requests')
        ->and($html)->toContain('Ready')
        ->and($html)->toContain('/admin/clients/7/edit')
        ->and($html)->toContain('/admin/clients/7/duplicate')
        ->and($html)->not->toContain('<form');
});

it('renders the duplicate editor with redirects and editable client configuration', function (): void {
    $html = $this->renderView('admin_client_editor.html', [
        'title' => 'Duplicate client',
        'html_lang' => 'en',
        'active_nav' => 'admin',
        'editor_mode' => 'duplicate',
        'source_name' => 'Local Pulse',
        'back_url' => '/admin/clients/7',
        'save_url' => '/admin/clients/7/duplicate',
        'csrf' => 'form-token',
        'form_error' => '',
        'has_secret' => false,
        'client_fields' => ['client_id' => ['label' => 'Client ID', 'limit' => 128, 'required' => true, 'value' => 'pulse']],
        'login_fields' => [],
        'is_active' => true,
        'is_confidential' => true,
        'redirect_text' => "https://pulse.test/callback?a=1&b=2\npulse://callback",
        'configuration_groups' => (new App\Services\ClientConfigurationService())->formGroups([
            'branding_json' => '{"icon":"/img/pulse.svg"}',
            'settings_json' => '{"account_deletion_url":"https://pulse.test/delete","response_types":["code"]}',
        ], null),
    ]);

    expect($html)->toContain('action="/admin/clients/7/duplicate"')
        ->and($html)->toContain('name="client_id" value="pulse"')
        ->and($html)->toContain('name="client_secret" type="password" autocomplete="new-password" aria-describedby="secret-help">')
        ->and($html)->toContain('Enter a secret unique to this client.')
        ->and($html)->toContain('https://pulse.test/callback?a=1&amp;b=2')
        ->and($html)->toContain('pulse://callback')
        ->and($html)->toContain('name="config[branding][icon]"')
        ->and($html)->toContain('value="/img/pulse.svg"')
        ->and($html)->toContain('value="https://pulse.test/delete"')
        ->and($html)->not->toContain('response_types');
});



it('renders the signed client endpoint contract as the third documentation section', function (): void {
    $index = $this->renderView('docs.html', [
        'title' => 'Documentation',
        'html_lang' => 'en',
        'active_nav' => 'docs',
    ]);
    $contract = $this->renderView('docs_client_contract.html', [
        'title' => 'Client Contract',
        'html_lang' => 'en',
        'active_nav' => 'docs',
    ]);

    expect($index)->toContain('href="/docs/client-contract"')
        ->and($index)->toContain('Client endpoint contract')
        ->and($contract)->toContain('No handshake is required.')
        ->and($contract)->toContain('X-Sorkos-Signature')
        ->and($contract)->toContain('SHA-256(client_secret)')
        ->and($contract)->toContain('Implement the login callback')
        ->and($contract)->toContain('client_session_token')
        ->and($contract)->toContain('POST /client/sessions/introspect')
        ->and($contract)->toContain('Optionally implement session revocation')
        ->and($contract)->toContain('Implement user deletion when supported')
        ->and($contract)->not->toContain('session_revocation_url')
        ->and($contract)->not->toContain('user_deletion_url')
        ->and($contract)->not->toContain('settings_json');
});

it('renders the connected user count in the admin clients table', function (): void {
    $html = $this->renderView('admin_clients.html', [
        'title' => 'Admin Clients',
        'html_lang' => 'en',
        'active_nav' => 'admin',
        'csrf' => 'test-logout-token',
        'clients' => [[
            'id' => 7,
            'display_name' => 'Local Pulse',
            'client_id' => 'local-pulse',
            'domain' => 'pulse.test',
            'enabled_providers' => 'email',
            'user_count' => 3,
            'is_active' => 1,
        ]],
    ]);

    expect($html)->toContain('<th>Users</th>')
        ->and($html)->toContain('<td>3</td>')
        ->and($html)->toContain('/admin/clients/new')
        ->and($html)->toContain('name="csrf" value="test-logout-token"')
        ->and($html)->not->toContain('<th>Redirects</th>');
});

it('renders a safe return to the authorization flow on static information pages', function (): void {
    $f3 = $this->app();
    $f3->set('HOST', 'auth.test');
    $f3->set('SERVER.HTTP_REFERER', 'https://auth.test/authorize?client_id=pulse&state=state-123');

    ob_start();
    (new App\Controllers\HomeController())->privacy($f3);
    $html = (string) ob_get_clean();

    expect($html)->toContain('href="https://sorkos.net"')
        ->and($html)->toContain('Back to sign in')
        ->and($html)->toContain('href="/authorize?client_id=pulse&amp;state=state-123"');
});

it('does not render a return button for an external referrer', function (): void {
    $f3 = $this->app();
    $f3->set('HOST', 'auth.test');
    $f3->set('SERVER.HTTP_REFERER', 'https://example.com/authorize?client_id=pulse');

    ob_start();
    (new App\Controllers\HomeController())->about($f3);
    $html = (string) ob_get_clean();

    expect($html)->toContain('href="https://sorkos.net"')
        ->and($html)->toContain('Minimal data')
        ->and($html)->toContain('See the data privacy section for details.')
        ->and($html)->not->toContain('Back to sign in');
});

it('uses the preserved login language for About and Privacy pages', function (): void {
    $f3 = $this->app();
    $f3->set('GET.return_to', '/authorize?client_id=pulse&state=state-123&lang=de');

    ob_start();
    (new App\Controllers\HomeController())->about($f3);
    $aboutHtml = (string) ob_get_clean();

    expect($aboutHtml)->toContain('<html lang="de">')
        ->and($aboutHtml)->toContain('Über Sorkos Login')
        ->and($aboutHtml)->toContain('Minimale Daten')
        ->and($aboutHtml)->toContain('Details findest du im Datenschutzbereich.')
        ->and($aboutHtml)->toContain('Zurück zur Anmeldung');

    ob_start();
    (new App\Controllers\HomeController())->privacy($f3);
    $privacyHtml = (string) ob_get_clean();

    expect($privacyHtml)->toContain('<html lang="de">')
        ->and($privacyHtml)->toContain('<h1>Datenschutz</h1>')
        ->and($privacyHtml)->toContain('Wir speichern so wenige Daten wie möglich')
        ->and($privacyHtml)->toContain('Deine Daten löschen');
});

it('suppresses debug output on admin pages and throughout an authenticated admin session', function (): void {
    $f3 = $this->app();
    $f3->set('APP_CONFIG.app.debug_footer', true);
    $f3->set('active_nav', 'admin');
    expect(App\Services\DebugFooterService::html($f3))->toBe('');

    $f3->set('active_nav', 'home');
    $_SESSION['admin_user_id'] = 7;
    $_SESSION['admin_csrf'] = 'test-admin-token';
    expect(App\Services\DebugFooterService::html($f3))->toBe('');

    unset($_SESSION['admin_user_id']);
    expect(App\Services\DebugFooterService::html($f3))
        ->toContain('Debug footer')
        ->not->toContain('test-admin-token');
});
