<?php

use App\Domain\Push\Aes128Gcm;
use App\Domain\Push\Base64Url as B64;
use App\Domain\Push\EcKeys;
use Tests\Support\WebPushReceiver;

/*
| Web Push message encryption (RFC 8291) and the ES256 signature VAPID needs, on PHP's own
| OpenSSL. The vector is RFC 8291 Appendix A: given the RFC's sender key and salt, the message
| must come out byte for byte, and the RFC's message must decrypt with the RFC's browser key.
*/

// Test vectors of RFC 8291 Appendix A (https://www.rfc-editor.org/rfc/rfc8291#appendix-A): the
// RFC's published example keys and secret, not credentials (.gitleaksignore lists them).
const RFC8291 = [
    'plaintext' => 'When I grow up, I want to be a watermelon',
    'as_private' => 'yfWPiYE-n46HLnH0KqZOF1fJJU3MYrct3AELtAQ-oRw',
    'as_public' => 'BP4z9KsN6nGRTbVYI_c7VJSPQTBtkgcy27mlmlMoZIIgDll6e3vCYLocInmYWAmS6TlzAC8wEqKK6PBru3jl7A8',
    'ua_private' => 'q1dXpw3UpT5VOmu_cf_v6ih07Aems3njxI-JWgLcM94',
    'ua_public' => 'BCVxsr7N_eNgVRqvHtD0zTZsEc6-VV-JvLexhqUzORcxaOzi6-AYWXvTBHm4bjyPjs7Vd8pZGH6SRpkNtoIAiw4',
    'salt' => 'DGv6ra1nlYgDCS1FRnbzlw',
    'auth' => 'BTBZMqHH6r4Tts7J_aSIgg',
    'message' => 'DGv6ra1nlYgDCS1FRnbzlwAAEABBBP4z9KsN6nGRTbVYI_c7VJSPQTBtkgcy27mlmlMoZIIgDll6e3vCYLocInmYWAmS6TlzAC8wEqKK6PBru3jl7A_yl95bQpu6cVPTpK4Mqgkf1CXztLVBSt2Ks3oZwbuwXPXLWyouBWLVWGNWQexSgSxsj_Qulcy4a-fN',
];

it('derives the RFC 8291 public keys from their private scalars', function () {
    expect(B64::encode(EcKeys::point(WebPushReceiver::privateFromScalar(B64::decode(RFC8291['as_private'])))))->toBe(RFC8291['as_public'])
        ->and(B64::encode(EcKeys::point(WebPushReceiver::privateFromScalar(B64::decode(RFC8291['ua_private'])))))->toBe(RFC8291['ua_public']);
});

it('encrypts the RFC 8291 Appendix A message byte for byte', function () {
    $message = Aes128Gcm::encrypt(
        RFC8291['plaintext'],
        B64::decode(RFC8291['ua_public']),
        B64::decode(RFC8291['auth']),
        WebPushReceiver::privateFromScalar(B64::decode(RFC8291['as_private'])),
        B64::decode(RFC8291['salt']),
    );

    expect(B64::encode($message))->toBe(RFC8291['message']);
});

it('decrypts the RFC 8291 message with the browser key, and refuses a wrong secret or a flipped bit', function () {
    $ua = WebPushReceiver::privateFromScalar(B64::decode(RFC8291['ua_private']));
    $message = B64::decode(RFC8291['message']);

    expect(WebPushReceiver::decrypt($message, $ua, B64::decode(RFC8291['auth'])))->toBe(RFC8291['plaintext']);
    expect(fn () => WebPushReceiver::decrypt($message, $ua, random_bytes(16)))->toThrow(RuntimeException::class);
    $flipped = $message;
    $flipped[-3] = chr(ord($flipped[-3]) ^ 1);
    expect(fn () => WebPushReceiver::decrypt($flipped, $ua, B64::decode(RFC8291['auth'])))->toThrow(RuntimeException::class);
});

it('round-trips a fresh key and salt every time, with a new ciphertext each time', function () {
    $ua = EcKeys::generate();
    $auth = random_bytes(16);
    $payload = json_encode(['web_push' => 8030, 'notification' => ['title' => 'Jutarnji unos', 'body' => 'Za upis: 2 · Danas: lagano 8 km', 'navigate' => 'https://example.test/checkin']]);

    $a = Aes128Gcm::encrypt($payload, EcKeys::point($ua), $auth);
    $b = Aes128Gcm::encrypt($payload, EcKeys::point($ua), $auth);

    expect($a)->not->toBe($b)
        ->and(WebPushReceiver::decrypt($a, $ua, $auth))->toBe($payload)
        ->and(WebPushReceiver::decrypt($b, $ua, $auth))->toBe($payload)
        ->and(unpack('N', substr($a, 16, 4))[1])->toBe(4096)
        ->and(ord($a[20]))->toBe(65);
});

it('refuses a browser key that is not a point on P-256, and an auth secret of the wrong size', function () {
    $bad = "\x04".str_repeat("\x01", 64);
    expect(fn () => Aes128Gcm::encrypt('x', $bad, random_bytes(16)))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Aes128Gcm::encrypt('x', EcKeys::point(EcKeys::generate()), random_bytes(8)))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Aes128Gcm::encrypt(str_repeat('x', 4096), EcKeys::point(EcKeys::generate()), random_bytes(16)))->toThrow(InvalidArgumentException::class);
});

it('signs ES256 as raw r || s that verifies, never DER', function () {
    $key = EcKeys::generate();
    $public = EcKeys::publicFromPoint(EcKeys::point($key));
    foreach (range(1, 20) as $i) { // short r or s (a leading zero byte) happens about one time in 128
        $sig = EcKeys::signEs256("header.claims.{$i}", $key);
        expect(strlen($sig))->toBe(64)
            ->and(WebPushReceiver::verifyEs256("header.claims.{$i}", $sig, $public))->toBeTrue()
            ->and(WebPushReceiver::verifyEs256("header.claims.x{$i}", $sig, $public))->toBeFalse();
    }
});

it('reads and writes unpadded base64url only', function () {
    expect(B64::encode("\xfb\xff"))->toBe('-_8')
        ->and(B64::decode('-_8'))->toBe("\xfb\xff")
        ->and(fn () => B64::decode('a+b/'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => B64::decode(''))->toThrow(InvalidArgumentException::class);
});
