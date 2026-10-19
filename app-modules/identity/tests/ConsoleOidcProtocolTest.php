<?php

declare(strict_types=1);

use Firebase\JWT\JWT;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Konventix\Identity\ConsoleSso\IdTokenVerifier;
use Konventix\Identity\ConsoleSso\OidcClient;
use Konventix\Identity\ConsoleSso\OidcDiscovery;
use Konventix\Identity\ConsoleSso\OidcIdentity;
use Konventix\Identity\ConsoleSso\OidcProviderMetadata;
use Konventix\Identity\ConsoleSso\OidcSignInFailed;
use Konventix\Identity\ConsoleSso\OidcUnavailable;

/**
 * #534 spec §3 and §9: discovery, JWKS, PKCE, the token exchange and every
 * ID-token check, against `IdentityFakeOidcProvider`. `consoleOidcProtocol*`
 * helper names are scoped to this file.
 */
beforeEach(function (): void {
    $this->idp = new IdentityFakeOidcProvider;
    $this->idp->configure();
    $this->idp->fake();
    $this->idp->nonce = 'nonce-1';
});

function consoleOidcProtocolMetadata(): OidcProviderMetadata
{
    return app(OidcDiscovery::class)->metadata(IdentityFakeOidcProvider::ISSUER);
}

/**
 * @return array<string, mixed>
 */
function consoleOidcProtocolVerify(string $token): array
{
    return app(IdTokenVerifier::class)->verify($token, consoleOidcProtocolMetadata(), IdentityFakeOidcProvider::CLIENT_ID, 'nonce-1');
}

function consoleOidcProtocolIdentity(): OidcIdentity
{
    return app(OidcClient::class)->identityFromCallback(
        consoleOidcProtocolMetadata(),
        'code-1',
        'http://admin.oidc.test/auth/oidc/callback',
        'verifier-1',
        'nonce-1',
    );
}

it('reads the discovery document once and then serves it from the cache', function (): void {
    $discovery = app(OidcDiscovery::class);

    $first = $discovery->metadata(IdentityFakeOidcProvider::ISSUER);
    $second = $discovery->metadata(IdentityFakeOidcProvider::ISSUER);

    expect($first->tokenEndpoint)->toBe(IdentityFakeOidcProvider::ISSUER.'token')
        ->and($second->jwksUri)->toBe(IdentityFakeOidcProvider::ISSUER.'jwks')
        ->and($this->idp->discoveryRequests)->toBe(1);
});

it('refuses a discovery document that names another issuer', function (): void {
    $this->idp->documentOverrides = ['issuer' => 'https://evil.test/'];

    app(OidcDiscovery::class)->metadata(IdentityFakeOidcProvider::ISSUER);
})->throws(OidcUnavailable::class);

it('refuses a discovery document without a key set', function (): void {
    $this->idp->documentOverrides = ['jwks_uri' => null];

    app(OidcDiscovery::class)->metadata(IdentityFakeOidcProvider::ISSUER);
})->throws(OidcUnavailable::class);

it('treats an unreachable provider as unavailable', function (): void {
    $this->idp->down = true;

    expect(fn () => app(OidcDiscovery::class)->metadata(IdentityFakeOidcProvider::ISSUER))
        ->toThrow(fn (OidcUnavailable $failure) => expect($failure->reason)->toBe('unreachable'));
});

it('remembers for a minute that the provider is down, for the login page', function (): void {
    $discovery = app(OidcDiscovery::class);
    $this->idp->down = true;

    expect($discovery->reachable(IdentityFakeOidcProvider::ISSUER))->toBeFalse();

    $this->idp->down = false;
    expect($discovery->reachable(IdentityFakeOidcProvider::ISSUER))->toBeFalse();

    $this->travel(61)->seconds();
    expect($discovery->reachable(IdentityFakeOidcProvider::ISSUER))->toBeTrue();
});

it('builds the authorization request with PKCE, state and nonce', function (): void {
    $url = app(OidcClient::class)->authorizationUrl(
        consoleOidcProtocolMetadata(),
        'http://admin.oidc.test/auth/oidc/callback',
        'state-1',
        'nonce-1',
        'verifier-1',
    );

    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

    expect($url)->toStartWith(IdentityFakeOidcProvider::ISSUER.'authorize?')
        ->and($query)->toMatchArray([
            'response_type' => 'code',
            'client_id' => IdentityFakeOidcProvider::CLIENT_ID,
            'redirect_uri' => 'http://admin.oidc.test/auth/oidc/callback',
            'scope' => 'openid profile email groups',
            'state' => 'state-1',
            'nonce' => 'nonce-1',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', 'verifier-1', true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
        ]);
});

it('exchanges the code with the verifier and reads a verified identity', function (): void {
    $identity = consoleOidcProtocolIdentity();

    expect($identity->subjectKey())->toBe(IdentityFakeOidcProvider::ISSUER.'|subject-1')
        ->and($identity->email)->toBe('staff@example.test')
        ->and($identity->emailVerified)->toBeTrue()
        ->and($identity->name)->toBe('Staff Member')
        ->and($identity->groups)->toBe(['konventix-admins']);

    Http::assertSent(fn (Request $request): bool => $request->url() === IdentityFakeOidcProvider::ISSUER.'token'
        && $request['grant_type'] === 'authorization_code'
        && $request['code_verifier'] === 'verifier-1'
        && $request->hasHeader('Authorization', 'Basic '.base64_encode(IdentityFakeOidcProvider::CLIENT_ID.':'.IdentityFakeOidcProvider::CLIENT_SECRET)));
});

it('sends the secret in the form when the provider supports nothing else', function (): void {
    $this->idp->documentOverrides = ['token_endpoint_auth_methods_supported' => ['client_secret_post']];

    consoleOidcProtocolIdentity();

    Http::assertSent(fn (Request $request): bool => $request->url() === IdentityFakeOidcProvider::ISSUER.'token'
        && $request['client_secret'] === IdentityFakeOidcProvider::CLIENT_SECRET
        && ! $request->hasHeader('Authorization'));
});

it('refuses an ID token that fails a check, for the right reason', function (array $overrides, string $reason): void {
    expect(fn () => consoleOidcProtocolVerify($this->idp->idToken($overrides)))
        ->toThrow(fn (OidcSignInFailed $failure) => expect($failure->reason)->toBe($reason));
})->with([
    'wrong audience' => [['aud' => 'someone-else'], 'audience'],
    'two audiences without azp' => [['aud' => [IdentityFakeOidcProvider::CLIENT_ID, 'other-client']], 'authorized_party'],
    'expired' => [['exp' => time() - 120, 'iat' => time() - 600], 'expired'],
    'no issued-at' => [['iat' => null], 'timestamps'],
    'wrong nonce' => [['nonce' => 'nonce-2'], 'nonce'],
    'wrong issuer' => [['iss' => 'https://evil.test/'], 'issuer'],
]);

it('refuses a tampered token after exactly one fresh look at the key set', function (): void {
    [$header, $payload, $signature] = explode('.', $this->idp->idToken());
    $claims = json_decode(JWT::urlsafeB64Decode($payload), true);
    $claims['sub'] = 'subject-2';
    $forged = $header.'.'.JWT::urlsafeB64Encode((string) json_encode($claims)).'.'.$signature;

    expect(fn () => consoleOidcProtocolVerify($forged))->toThrow(OidcSignInFailed::class)
        ->and($this->idp->jwksRequests)->toBe(2);
});

it('follows a key rotation with one refetch', function (): void {
    consoleOidcProtocolVerify($this->idp->idToken());
    $this->idp->rotateKey();

    $claims = consoleOidcProtocolVerify($this->idp->idToken());

    expect($claims['sub'])->toBe('subject-1')
        ->and($this->idp->jwksRequests)->toBe(2);
});

it('refuses a token signed with a shared secret instead of the provider key', function (): void {
    $token = JWT::encode([
        'iss' => IdentityFakeOidcProvider::ISSUER,
        'sub' => 'subject-1',
        'aud' => IdentityFakeOidcProvider::CLIENT_ID,
        'iat' => time(),
        'exp' => time() + 300,
        'nonce' => 'nonce-1',
    ], str_repeat('s', 64), 'HS256', 'k1');

    expect(fn () => consoleOidcProtocolVerify($token))
        ->toThrow(fn (OidcSignInFailed $failure) => expect($failure->reason)->toBe('signature'));
});

it('puts the library clock leeway back after a check', function (): void {
    consoleOidcProtocolVerify($this->idp->idToken());

    expect(JWT::$leeway)->toBe(0);
});

it('reads a single-string groups claim as one group and drops blanks', function (): void {
    $this->idp->claims = ['groups' => 'konventix-admins'];
    expect(consoleOidcProtocolIdentity()->groups)->toBe(['konventix-admins']);

    expect(OidcIdentity::ofClaims(['iss' => 'https://idp.test/', 'sub' => 's', 'groups' => ['a', '', 7, null, 'a']], 'groups')->groups)
        ->toBe(['a', '7']);
});

it('completes missing groups from userinfo and keeps the ID token claims', function (): void {
    $this->idp->claims = ['groups' => null];
    $this->idp->userinfo = ['sub' => 'subject-1', 'groups' => ['crew'], 'email' => 'other@example.test'];

    $identity = consoleOidcProtocolIdentity();

    expect($identity->groups)->toBe(['crew'])
        ->and($identity->email)->toBe('staff@example.test');
});

it('refuses userinfo about somebody else', function (): void {
    $this->idp->claims = ['groups' => null];
    $this->idp->userinfo = ['sub' => 'subject-2', 'groups' => ['crew']];

    consoleOidcProtocolIdentity();
})->throws(OidcSignInFailed::class);

it('accepts email_verified sent as the string "true" and nothing else', function (): void {
    $base = ['iss' => 'https://idp.test/', 'sub' => 's', 'email' => 'a@example.test'];

    expect(OidcIdentity::ofClaims([...$base, 'email_verified' => 'true'], 'groups')->emailVerified)->toBeTrue()
        ->and(OidcIdentity::ofClaims([...$base, 'email_verified' => 'yes'], 'groups')->emailVerified)->toBeFalse()
        ->and(OidcIdentity::ofClaims($base, 'groups')->emailVerified)->toBeFalse();
});

it('refuses a subject key the identity table cannot hold', function (): void {
    OidcIdentity::ofClaims(['iss' => 'https://idp.test/', 'sub' => str_repeat('x', 300)], 'groups');
})->throws(OidcSignInFailed::class);

it('never caches a key set that does not parse', function (): void {
    $metadata = consoleOidcProtocolMetadata();
    $discovery = app(OidcDiscovery::class);

    Http::swap(new HttpFactory);
    Http::fake([IdentityFakeOidcProvider::ISSUER.'jwks' => Http::response(['keys' => 'broken'])]);
    expect(fn () => $discovery->keys($metadata))->toThrow(OidcUnavailable::class);

    Http::swap(new HttpFactory);
    $this->idp->fake();
    $keys = $discovery->keys($metadata);

    expect($keys)->toHaveKey('k1')
        ->and($this->idp->jwksRequests)->toBe(1);
});

it('never caches a discovery document that does not validate', function (): void {
    $this->idp->documentOverrides = ['jwks_uri' => null];
    $discovery = app(OidcDiscovery::class);

    expect(fn () => $discovery->metadata(IdentityFakeOidcProvider::ISSUER))->toThrow(OidcUnavailable::class);

    $this->idp->documentOverrides = [];

    expect($discovery->metadata(IdentityFakeOidcProvider::ISSUER)->jwksUri)->toBe(IdentityFakeOidcProvider::ISSUER.'jwks');
});

it('refuses a token that claims no signature at all', function (): void {
    [$header, $payload] = explode('.', $this->idp->idToken());
    $none = JWT::urlsafeB64Encode((string) json_encode(['alg' => 'none', 'typ' => 'JWT', 'kid' => 'k1'])).'.'.$payload.'.';

    expect(fn () => consoleOidcProtocolVerify($none))
        ->toThrow(fn (OidcSignInFailed $failure) => expect($failure->reason)->toBe('signature'));
});

it('refuses an http issuer and an http endpoint in an otherwise valid document', function (): void {
    expect(fn () => app(OidcDiscovery::class)->metadata('http://idp.test/application/o/konventix/'))
        ->toThrow(OidcUnavailable::class);

    $this->idp->documentOverrides = ['token_endpoint' => 'http://idp.test/application/o/konventix/token'];

    expect(fn () => app(OidcDiscovery::class)->metadata(IdentityFakeOidcProvider::ISSUER))
        ->toThrow(OidcUnavailable::class);
});

it('compares the issuer exactly, trailing slash included', function (): void {
    $this->idp->documentOverrides = ['issuer' => rtrim(IdentityFakeOidcProvider::ISSUER, '/')];

    app(OidcDiscovery::class)->metadata(IdentityFakeOidcProvider::ISSUER);
})->throws(OidcUnavailable::class);

it('refetches the key set at most once a minute whatever the tokens say', function (): void {
    consoleOidcProtocolVerify($this->idp->idToken());

    foreach (range(1, 5) as $n) {
        [, $payload, $signature] = explode('.', $this->idp->idToken());
        $header = JWT::urlsafeB64Encode((string) json_encode(['alg' => 'RS256', 'typ' => 'JWT', 'kid' => 'random-'.$n]));

        expect(fn () => consoleOidcProtocolVerify($header.'.'.$payload.'.'.$signature))->toThrow(OidcSignInFailed::class);
    }

    expect($this->idp->jwksRequests)->toBe(2);
});

it('does not refetch the key set for a malformed token', function (): void {
    consoleOidcProtocolVerify($this->idp->idToken());

    expect(fn () => consoleOidcProtocolVerify('not-a-token'))->toThrow(OidcSignInFailed::class)
        ->and($this->idp->jwksRequests)->toBe(1);
});

it('refuses an issued-at time in the future beyond the leeway', function (): void {
    consoleOidcProtocolVerify($this->idp->idToken(['iat' => time() + 120]));
})->throws(OidcSignInFailed::class);

it('accepts an expiry within the leeway and refuses one beyond it', function (): void {
    $claims = consoleOidcProtocolVerify($this->idp->idToken(['iat' => time() - 600, 'exp' => time() - 30]));

    expect($claims['sub'])->toBe('subject-1')
        ->and(fn () => consoleOidcProtocolVerify($this->idp->idToken(['iat' => time() - 600, 'exp' => time() - 90])))
        ->toThrow(OidcSignInFailed::class);
});

it('accepts several audiences when the authorized party is this client and refuses a foreign one', function (): void {
    $audiences = [IdentityFakeOidcProvider::CLIENT_ID, 'other-client'];

    expect(consoleOidcProtocolVerify($this->idp->idToken(['aud' => $audiences, 'azp' => IdentityFakeOidcProvider::CLIENT_ID]))['sub'])
        ->toBe('subject-1')
        ->and(fn () => consoleOidcProtocolVerify($this->idp->idToken(['azp' => 'other-client'])))
        ->toThrow(OidcSignInFailed::class);
});

it('refuses an HS256 token signed with the public key as the secret', function (): void {
    $key = app(OidcDiscovery::class)->keys(consoleOidcProtocolMetadata())['k1'];
    $pem = openssl_pkey_get_details($key->getKeyMaterial())['key'];

    $token = JWT::encode([
        'iss' => IdentityFakeOidcProvider::ISSUER,
        'sub' => 'subject-1',
        'aud' => IdentityFakeOidcProvider::CLIENT_ID,
        'iat' => time(),
        'exp' => time() + 300,
        'nonce' => 'nonce-1',
    ], $pem, 'HS256', 'k1');

    expect(fn () => consoleOidcProtocolVerify($token))
        ->toThrow(fn (OidcSignInFailed $failure) => expect($failure->reason)->toBe('signature'));
});

it('refuses an empty expected nonce', function (): void {
    app(IdTokenVerifier::class)->verify($this->idp->idToken(), consoleOidcProtocolMetadata(), IdentityFakeOidcProvider::CLIENT_ID, '');
})->throws(InvalidArgumentException::class);

it('takes the address and its verification from one source', function (): void {
    $this->idp->claims = ['groups' => null, 'email_verified' => null];
    $this->idp->userinfo = ['sub' => 'subject-1', 'groups' => ['crew'], 'email' => 'other@example.test', 'email_verified' => true];

    $fromToken = consoleOidcProtocolIdentity();

    expect($fromToken->email)->toBe('staff@example.test')
        ->and($fromToken->emailVerified)->toBeFalse();

    $this->idp->claims = ['groups' => null, 'email' => null, 'email_verified' => null];
    $fromUserinfo = consoleOidcProtocolIdentity();

    expect($fromUserinfo->email)->toBe('other@example.test')
        ->and($fromUserinfo->emailVerified)->toBeTrue();
});

it('blocks a second fresh look at the key set within the minute after a bad signature on a known key', function (): void {
    [$header, $payload, $signature] = explode('.', $this->idp->idToken());
    $claims = json_decode(JWT::urlsafeB64Decode($payload), true);
    $claims['sub'] = 'subject-2';
    $forged = $header.'.'.JWT::urlsafeB64Encode((string) json_encode($claims)).'.'.$signature;

    foreach ([1, 2] as $attempt) {
        expect(fn () => consoleOidcProtocolVerify($forged))
            ->toThrow(fn (OidcSignInFailed $failure) => expect($failure->reason)->toBe('signature'));
    }

    // One fetch for the first look, one refetch for the first failure, none for the second.
    expect($this->idp->jwksRequests)->toBe(2);

    $this->travel(61)->seconds();
    expect(fn () => consoleOidcProtocolVerify($forged))->toThrow(OidcSignInFailed::class)
        ->and($this->idp->jwksRequests)->toBe(3);
});

it('never follows a redirect from the provider on any of its endpoints', function (): void {
    $metadata = consoleOidcProtocolMetadata();
    consoleOidcProtocolVerify($this->idp->idToken());

    $seen = [];
    $redirect = function (string $name) use (&$seen): Closure {
        return function (Request $request, array $options) use ($name, &$seen) {
            $seen[$name] = $options['allow_redirects'] ?? null;

            return Http::response('', 302, ['Location' => 'http://evil.test/x']);
        };
    };

    Http::swap(new HttpFactory);
    Http::fake([
        IdentityFakeOidcProvider::ISSUER.'.well-known/openid-configuration' => $redirect('discovery'),
        IdentityFakeOidcProvider::ISSUER.'jwks' => $redirect('jwks'),
        IdentityFakeOidcProvider::ISSUER.'token' => $redirect('token'),
    ]);

    $discovery = app(OidcDiscovery::class);
    expect(fn () => $discovery->metadata(IdentityFakeOidcProvider::ISSUER, fresh: true))->toThrow(OidcUnavailable::class)
        ->and(fn () => $discovery->keys($metadata, fresh: true))->toThrow(OidcUnavailable::class)
        ->and(fn () => consoleOidcProtocolIdentity())->toThrow(OidcSignInFailed::class);

    // Userinfo: a valid token without groups sends the client there.
    $this->idp->claims = ['groups' => null];
    Http::swap(new HttpFactory);
    Http::fake([
        IdentityFakeOidcProvider::ISSUER.'token' => Http::response(['access_token' => 'access-1', 'id_token' => $this->idp->idToken()]),
        IdentityFakeOidcProvider::ISSUER.'userinfo' => $redirect('userinfo'),
    ]);

    expect(fn () => consoleOidcProtocolIdentity())->toThrow(OidcSignInFailed::class)
        ->and($seen)->toBe(['discovery' => false, 'jwks' => false, 'token' => false, 'userinfo' => false]);
});

it('does not take the address from userinfo when the ID token vouches for it alone', function (): void {
    $this->idp->claims = ['groups' => null, 'email' => null];
    $this->idp->userinfo = ['sub' => 'subject-1', 'groups' => ['crew'], 'email' => 'other@example.test', 'email_verified' => false];

    $identity = consoleOidcProtocolIdentity();

    expect($identity->email)->toBeNull()
        ->and($identity->emailVerified)->toBeTrue();
});
