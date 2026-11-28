<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Services\AdminAuthService;
use App\Services\AdminClientService;
use App\Services\ClientConfigurationService;
use Base;
use DomainException;
use PDO;

class AdminController
{
    public function loginForm(Base $f3): void
    {
        $this->protectResponse($f3);
        if ($this->auth($f3)->currentAdmin() !== null) {
            $f3->reroute('/admin/clients');
            return;
        }

        $this->renderLogin($f3);
    }

    public function login(Base $f3): void
    {
        $this->protectResponse($f3);
        if (!$this->hasValidLoginOriginOrCsrf($f3)) {
            $f3->status(403);
            $this->renderLogin($f3, 'This sign-in form is no longer valid. Try signing in again.');
            return;
        }

        $username = $f3->get('POST.username');
        $password = $f3->get('POST.password');
        $otp = $f3->get('POST.otp');
        if (!is_string($username) || !is_string($password) || trim($username) === '' || $password === '') {
            $f3->status(422);
            $this->renderLogin($f3, 'The request is missing your username or password. Enter both and try again.');
            return;
        }

        if (!is_string($otp) || !preg_match('/^[0-9]{6}$/D', $otp)) {
            $f3->status(422);
            $this->renderLogin($f3, 'The one-time password is missing or invalid. Enter all six digits.');
            return;
        }

        if (!$this->auth($f3)->attempt($username, $password, $otp)) {
            $f3->status(401);
            $this->renderLogin($f3, 'Sign-in failed. Check your username, password and one-time password.');
            return;
        }

        if (!session_write_close()) {
            $f3->status(503);
            $this->renderLogin($f3, 'Your login was accepted, but the server could not save the admin session.');
            return;
        }

        header('Location: /admin/clients?login=complete', true, 303);
    }

    public function logout(Base $f3): void
    {
        if ($this->requireAdmin($f3) === null || !$this->verifyCsrf($f3)) {
            return;
        }

        $this->auth($f3)->logout();
        $f3->reroute('/admin/login');
    }

    public function clients(Base $f3): void
    {
        $admin = $this->requireAdmin($f3, $f3->get('GET.login') === 'complete');

        if ($admin === null) {
            return;
        }

        $stmt = $f3->get('DB')->pdo()->query(
            'SELECT c.id, c.client_id, c.name, c.display_name, c.domain, c.enabled_providers, c.is_active, c.updated_at,
                    (SELECT COUNT(DISTINCT connection.user_id)
                     FROM auth_user_client_connections connection
                     WHERE connection.client_id = c.id) AS user_count
             FROM auth_clients c
             ORDER BY c.display_name ASC, c.client_id ASC'
        );

        $f3->set('title', 'Admin Clients');
        $f3->set('html_lang', 'en');
        $f3->set('active_nav', 'admin');
        $f3->set('csrf', $this->csrfToken());
        $f3->set('clients', $stmt->fetchAll(PDO::FETCH_ASSOC));
        echo \Template::instance()->render('admin_clients.html');
    }

    public function clientDetail(Base $f3): void
    {
        if ($this->requireAdmin($f3) === null) {
            return;
        }

        $id = $this->clientId($f3);
        if ($id === null) {
            return;
        }

        $clients = new AdminClientService($f3->get('DB')->pdo());
        $client = $clients->find($id);
        if ($client === null) {
            $f3->error(404);
            return;
        }

        $f3->set('title', 'Admin Client');
        $f3->set('html_lang', 'en');
        $f3->set('active_nav', 'admin');
        $f3->set('has_secret', !empty($client['client_secret_hash']));
        $f3->set('has_signing_key', !empty($client['request_signing_key']));
        unset($client['client_secret_hash'], $client['request_signing_key']);

        $f3->set('client', $client);
        $f3->set('redirect_uris', $clients->redirects($id));
        $f3->set('configuration_groups', (new ClientConfigurationService())->groups($client));
        echo \Template::instance()->render('admin_client_detail.html');
    }

    public function clientEditor(Base $f3, string $mode): void
    {
        $admin = $this->requireAdmin($f3);
        $isPost = $f3->get('VERB') === 'POST';
        if ($admin === null || ($isPost && !$this->verifyCsrf($f3))) {
            return;
        }

        $id = $mode === 'create' ? null : $this->clientId($f3);
        if ($mode !== 'create' && $id === null) {
            return;
        }

        $clients = new AdminClientService($f3->get('DB')->pdo());
        $source = $id === null ? [] : $clients->find($id);
        if ($source === null) {
            $f3->error(404);
            return;
        }

        $post = null;
        $error = '';
        if ($isPost) {
            $post = (array) $f3->get('POST');

            try {
                $savedId = $clients->save($mode, $id, $post, (int) $admin['id']);
                $f3->reroute('/admin/clients/' . $savedId);
                return;
            } catch (DomainException $exception) {
                $error = $exception->getMessage();
                $f3->status(422);
            }
        }

        $fields = [];
        foreach (AdminClientService::FIELDS as $key => [$label, $limit, $default]) {
            $fields[$key] = [
                'label' => $label,
                'limit' => $limit,
                'required' => in_array($key, ['client_id', 'name', 'display_name', 'default_language'], true),
                'value' => $post === null ? ($source[$key] ?? $default) : AdminClientService::input($post, $key),
            ];
        }

        $detailUrl = $id === null ? '/admin/clients' : '/admin/clients/' . $id;
        $title = match ($mode) {
            'edit' => 'Edit client',
            'duplicate' => 'Duplicate client',
            default => 'New client',
        };

        $redirects = $id === null || $post !== null ? [] : $clients->redirects($id);
        $f3->mset([
            'title' => $title,
            'html_lang' => 'en',
            'active_nav' => 'admin',
            'editor_mode' => $mode,
            'source_name' => $source['display_name'] ?? '',
            'back_url' => $detailUrl,
            'save_url' => $detailUrl . '/' . ($mode === 'create' ? 'new' : $mode),
            'csrf' => $this->csrfToken(),
            'form_error' => $error,
            'has_secret' => $mode === 'edit' && !empty($source['client_secret_hash']),
            'client_fields' => array_slice($fields, 0, 4, true),
            'login_fields' => array_slice($fields, 4, null, true),
            'is_active' => $post === null ? ($source['is_active'] ?? true) : AdminClientService::input($post, 'is_active') === '1',
            'is_confidential' => $post === null ? ($source['is_confidential'] ?? true) : AdminClientService::input($post, 'is_confidential') === '1',
            'redirect_text' => $post === null ? implode("\n", array_column($redirects, 'redirect_uri')) : AdminClientService::input($post, 'redirect_uris'),
            'configuration_groups' => (new ClientConfigurationService())->formGroups($source, $post),
        ]);
        echo \Template::instance()->render('admin_client_editor.html');
    }

    private function renderLogin(Base $f3, string $error = ''): void
    {
        $f3->set('title', 'Admin Login');
        $f3->set('html_lang', 'en');
        $f3->set('active_nav', 'admin');
        $f3->set('login_error', $error);
        $f3->set('csrf', $this->csrfToken());
        echo \Template::instance()->render('admin_login.html');
    }

    private function requireAdmin(Base $f3, bool $afterSignIn = false): ?array
    {
        $this->protectResponse($f3);
        $admin = $this->auth($f3)->currentAdmin();

        if ($admin === null) {
            if ($afterSignIn) {
                $f3->status(403);
                $this->renderLogin($f3, 'Your login was accepted, but this request did not have a valid admin session. Allow cookies for this site and try again.');
            } else {
                $f3->reroute('/admin/login');
            }
            return null;
        }

        return $admin;
    }

    private function csrfToken(): string
    {
        return $_SESSION['admin_csrf'] ??= bin2hex(random_bytes(32));
    }

    private function hasValidLoginOriginOrCsrf(Base $f3): bool
    {
        $site = $_SERVER['HTTP_SEC_FETCH_SITE'] ?? null;
        if ($site === 'cross-site' || $site === 'same-site') {
            return false;
        }

        if ($this->hasValidCsrf($f3)) {
            return true;
        }

        // Password managers can submit credentials without preserving hidden fields.
        // Only login may use browser-verified same-origin requests in place of a token.
        $origin = $_SERVER['HTTP_ORIGIN'] ?? null;
        if ($origin === null || $origin === 'null') {
            return $site === 'same-origin';
        }

        $configured = parse_url((string) $f3->get('APP_CONFIG.app.base_url'));
        $scheme = strtolower((string) ($configured['scheme'] ?? ''));
        $host = strtolower((string) ($configured['host'] ?? ''));
        if (!in_array($scheme, ['https', 'http'], true) || $host === '') {
            return false;
        }

        $port = $configured['port'] ?? null;
        $defaultPort = $scheme === 'https' ? 443 : 80;
        $expected = $scheme . '://' . $host;
        if ($port !== null && $port !== $defaultPort) {
            $expected .= ':' . $port;
        }

        return $origin === $expected;
    }

    private function hasValidCsrf(Base $f3): bool
    {
        $expected = $_SESSION['admin_csrf'] ?? null;
        $submitted = $f3->get('POST.csrf');
        return is_string($expected) && is_string($submitted) && hash_equals($expected, $submitted);
    }

    private function verifyCsrf(Base $f3): bool
    {
        if (!$this->hasValidCsrf($f3)) {
            $f3->error(403, 'Your request could not be verified. Reload the admin page and try again.');
            return false;
        }

        return true;
    }

    private function clientId(Base $f3): ?int
    {
        $id = filter_var($f3->get('PARAMS.id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            $f3->error(404);
            return null;
        }

        return $id;
    }

    private function protectResponse(Base $f3): void
    {
        $f3->set('DEBUG', 0);
        $f3->set('XFRAME', 'DENY');
        $f3->expire();
        header("Content-Security-Policy: script-src 'self'; object-src 'none'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'");
        header('Referrer-Policy: no-referrer');

        $f3->set('ONERROR', static function (Base $f3): bool {
            if ((int) $f3->get('ERROR.code') < 500) {
                return false;
            }

            header('Content-Type: text/plain; charset=UTF-8');
            echo 'The admin request could not be completed.';
            return true;
        });
    }

    private function auth(Base $f3): AdminAuthService
    {
        return new AdminAuthService($f3->get('DB'));
    }
}
