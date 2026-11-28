<?php

use App\Services\Db;
use App\Services\PasskeyService;

it('uses the exact configured web origin and allows HTTP on localhost for development', function (): void {
    expect(PasskeyService::origin(['app' => ['base_url' => 'https://auth.example.test:443/']]))
        ->toBe('https://auth.example.test')
        ->and(PasskeyService::origin(['app' => ['base_url' => 'http://localhost:8765']]))
        ->toBe('http://localhost:8765')
        ->and(PasskeyService::origin(['app' => ['base_url' => 'http://auth.example.test']]))
        ->toBeNull();
});

it('consumes a passkey challenge when the login context has changed', function (): void {
    $_SESSION = [];
    $passkeys = new PasskeyService(new Db([]), 'https://auth.example.test');
    $options = $passkeys->authenticationOptions('client', 'original-flow');

    expect($options->publicKey->userVerification)->toBe('required')
        ->and($options->publicKey->rpId)->toBe('auth.example.test')
        ->and(isset($options->publicKey->allowCredentials))->toBeFalse()
        ->and(fn () => $passkeys->authenticate('client', 'different-flow', [], null))
        ->toThrow(InvalidArgumentException::class, 'Passkey challenge has expired.')
        ->and(fn () => $passkeys->authenticate('client', 'original-flow', [], null))
        ->toThrow(InvalidArgumentException::class, 'Passkey challenge has expired.');
});

it('rejects an assertion from another origin before looking up credentials', function (): void {
    $_SESSION = [];
    $passkeys = new PasskeyService(new Db([]), 'https://auth.example.test');
    $options = $passkeys->authenticationOptions('direct', '');
    $clientData = json_encode([
        'type' => 'webauthn.get',
        'challenge' => $options->publicKey->challenge,
        'origin' => 'https://other.auth.example.test',
    ], JSON_THROW_ON_ERROR);

    expect(fn () => $passkeys->authenticate('direct', '', [
        'type' => 'public-key',
        'rawId' => 'AQ',
        'response' => [
            'clientDataJSON' => rtrim(strtr(base64_encode($clientData), '+/', '-_'), '='),
        ],
    ], null))->toThrow(InvalidArgumentException::class, 'Invalid passkey origin or client data.');
});
