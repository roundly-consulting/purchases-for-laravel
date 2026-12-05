<?php

declare(strict_types=1);

use RoundlyConsulting\Crypto\Codec\Base64Url;
use RoundlyConsulting\Purchases\Exceptions\VerificationException;
use RoundlyConsulting\Purchases\Providers\Apple\Jws\DecodedToken;
use RoundlyConsulting\Purchases\Providers\Apple\Jws\JwsManager;
use RoundlyConsulting\Purchases\Providers\Apple\Jws\JwsVerifier;

/**
 * @param  array<string, mixed>  $header
 * @param  array<string, mixed>  $claims
 */
function makeJws(array $header, array $claims, string $signature = 'sig'): string
{
    return Base64Url::encode((string) json_encode($header))
        .'.'.Base64Url::encode((string) json_encode($claims))
        .'.'.Base64Url::encode($signature);
}

it('parses a well-formed ES256 token into header, claims and the compact token', function (): void {
    $compact = makeJws(
        ['alg' => 'ES256', 'x5c' => ['a', 'b', 'c']],
        ['notificationUUID' => 'uuid-1', 'foo' => 'bar'],
        'raw-signature',
    );

    $token = (new JwsManager)->parse($compact);

    expect($token)->toBeInstanceOf(DecodedToken::class)
        ->and($token->header['alg'])->toBe('ES256')
        ->and($token->claims)->toBe(['notificationUUID' => 'uuid-1', 'foo' => 'bar'])
        ->and($token->compact)->toBe($compact)
        ->and($token->certificateChain())->toBe(['a', 'b', 'c']);
});

it('returns an empty chain when x5c is missing', function (): void {
    $token = (new JwsManager)->parse(makeJws(['alg' => 'ES256'], ['a' => 1]));

    expect($token->certificateChain())->toBe([]);
});

it('rejects a payload that does not have three segments', function (): void {
    (new JwsManager)->parse('only.two');
})->throws(VerificationException::class, 'Malformed JWS payload; expected three segments.');

/*
 * A real notification is about 25 KiB (three certificates per header, two nested tokens), so
 * crypto's 8 KiB bearer-token cap is too tight. The decode effort is still bounded: past
 * 64 KiB nothing is decoded.
 */
it('parses a token up to 64 KiB and refuses a larger one before decoding it', function (): void {
    $sized = fn (int $length): string => makeJws(['alg' => 'ES256'], ['blob' => str_repeat('x', $length)]);
    $fits = $sized(1000);
    $fits = $sized(1000 + intdiv((65536 - strlen($fits)) * 3, 4));

    expect(strlen($fits))->toBeLessThanOrEqual(65536)
        ->and(strlen($fits))->toBeGreaterThan(65536 - 8)
        ->and((new JwsManager)->parse($fits)->claims)->toHaveKey('blob')
        ->and(fn () => (new JwsManager)->parse($sized(65536)))
        ->toThrow(VerificationException::class, 'Malformed JWS payload; it exceeds 65536 bytes.');
});

it('rejects an unsupported algorithm', function (): void {
    (new JwsManager)->parse(makeJws(['alg' => 'RS256'], ['a' => 1]));
})->throws(VerificationException::class, 'Unsupported JWS algorithm; only ES256 is supported.');

it('rejects an alg-none token', function (): void {
    (new JwsManager)->parse(makeJws(['alg' => 'none'], ['a' => 1], ''));
})->throws(VerificationException::class, 'Unsupported JWS algorithm; only ES256 is supported.');

it('rejects a token carrying no alg header at all', function (): void {
    (new JwsManager)->parse(makeJws([], ['a' => 1]));
})->throws(VerificationException::class, 'Unsupported JWS algorithm; only ES256 is supported.');

it('rejects a segment that is not valid base64url', function (): void {
    (new JwsManager)->parse('not base64!.'.Base64Url::encode('{}').'.'.Base64Url::encode('sig'));
})->throws(VerificationException::class, 'Invalid base64url segment.');

it('rejects a segment carrying stray base64 padding', function (): void {
    // The deleted local codec repadded and accepted this; the strict codec rejects it.
    (new JwsManager)->parse('eyJhbGciOiJFUzI1NiJ9=.'.Base64Url::encode('{}').'.'.Base64Url::encode('sig'));
})->throws(VerificationException::class, 'Invalid base64url segment.');

it('rejects a header that is not a json object', function (): void {
    $payload = Base64Url::encode('"a string"')
        .'.'.Base64Url::encode('{}')
        .'.'.Base64Url::encode('sig');

    (new JwsManager)->parse($payload);
})->throws(VerificationException::class, 'Malformed JWS header; expected a JSON object.');

it('rejects a payload body that is not a json object', function (): void {
    $payload = Base64Url::encode('{"alg":"ES256"}')
        .'.'.Base64Url::encode('123')
        .'.'.Base64Url::encode('sig');

    (new JwsManager)->parse($payload);
})->throws(VerificationException::class, 'Malformed JWS payload; expected a JSON object.');

it('throws when verification fails', function (): void {
    $manager = new JwsManager(new class extends JwsVerifier
    {
        public function verify(DecodedToken $token): bool
        {
            return false;
        }
    });

    $manager->verify(makeJws(['alg' => 'ES256'], ['a' => 1]));
})->throws(VerificationException::class, 'Payload verification failed.');

it('passes when the verifier accepts the token', function (): void {
    $manager = new JwsManager(new class extends JwsVerifier
    {
        public function verify(DecodedToken $token): bool
        {
            return true;
        }
    });

    $manager->verify(makeJws(['alg' => 'ES256'], ['a' => 1]));

    expect(true)->toBeTrue();
});
