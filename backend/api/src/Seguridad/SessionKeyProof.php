<?php

declare(strict_types=1);

namespace App\Seguridad;

/**
 * Proof that a request comes from the browser holding a private key it cannot export (DPoP, RFC 9449, ES256).
 *
 * Opening a session registers the key; renewing it demands a new signature from the same key, so a stolen refresh
 * cookie is worth nothing on another computer. Freshness does not depend on the clock of the client: the proof signs
 * a nonce derived from the very refresh token being used (Tokens::nonceDeRenovacion), which is spent in that renewal.
 */
final readonly class SessionKeyProof
{
    public const string HEADER = 'DPoP';
    public const string NONCE_HEADER = 'DPoP-Nonce';
    private const int MAX_LENGTH = 4096;
    /** Bytes of each half of a P-256 signature and of each coordinate of its public key. */
    private const int P256_BYTES = 32;
    /** Fixed start of the SubjectPublicKeyInfo of an uncompressed P-256 point. */
    private const string P256_SPKI = "\x30\x59\x30\x13\x06\x07\x2a\x86\x48\xce\x3d\x02\x01\x06\x08\x2a\x86\x48\xce\x3d\x03\x01\x07\x03\x42\x00\x04";

    private function __construct(public string $thumbprint, public ?string $nonce)
    {
    }

    /** null when there is no proof, or it is malformed, badly signed or made for another request. */
    public static function verify(?string $proof, string $method, string $path): ?self
    {
        $parts = null === $proof || \strlen($proof) > self::MAX_LENGTH ? [] : explode('.', $proof);
        if (3 !== \count($parts)) {
            return null;
        }
        $header = self::json($parts[0]);
        $claims = self::json($parts[1]);
        $signature = self::decode($parts[2]);
        $jwk = $header['jwk'] ?? null;
        if ('dpop+jwt' !== ($header['typ'] ?? null) || 'ES256' !== ($header['alg'] ?? null) || !\is_array($jwk) || isset($jwk['d'])
            || 'EC' !== ($jwk['kty'] ?? null) || 'P-256' !== ($jwk['crv'] ?? null)
            || null === $signature || 2 * self::P256_BYTES !== \strlen($signature)) {
            return null;
        }
        $x = \is_string($jwk['x'] ?? null) ? self::decode($jwk['x']) : null;
        $y = \is_string($jwk['y'] ?? null) ? self::decode($jwk['y']) : null;
        if (null === $x || null === $y || self::P256_BYTES !== \strlen($x) || self::P256_BYTES !== \strlen($y)) {
            return null;
        }
        $url = \is_string($claims['htu'] ?? null) ? parse_url($claims['htu'], \PHP_URL_PATH) : null;
        if ($method !== ($claims['htm'] ?? null) || $path !== $url) {
            return null;
        }
        $pem = "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode(self::P256_SPKI.$x.$y), 64, "\n")."-----END PUBLIC KEY-----\n";
        // A point off the curve is not a key: openssl says so here.
        $key = @openssl_pkey_get_public($pem);
        if (false === $key || 1 !== @openssl_verify("{$parts[0]}.{$parts[1]}", self::der($signature), $key, \OPENSSL_ALGO_SHA256)) {
            return null;
        }
        // RFC 7638: these members, in this order, without spaces. Encoded again, so one key has a single thumbprint.
        $canonical = json_encode(['crv' => 'P-256', 'kty' => 'EC', 'x' => self::encode($x), 'y' => self::encode($y)], \JSON_THROW_ON_ERROR);
        $nonce = $claims['nonce'] ?? null;

        return new self(self::encode(hash('sha256', $canonical, true)), \is_string($nonce) ? $nonce : null);
    }

    public static function encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private static function decode(string $text): ?string
    {
        $bytes = base64_decode(strtr($text, '-_', '+/'), true);

        return false === $bytes ? null : $bytes;
    }

    /** @return array<string, mixed> */
    private static function json(string $part): array
    {
        $data = json_decode(self::decode($part) ?? '', true, 8);

        return \is_array($data) ? $data : [];
    }

    /** JOSE carries the two numbers of the signature side by side; openssl wants them in DER. */
    private static function der(string $signature): string
    {
        $der = '';
        foreach (str_split($signature, self::P256_BYTES) as $number) {
            $number = ltrim($number, "\x00");
            if ('' === $number || \ord($number[0]) > 0x7F) {
                $number = "\x00".$number;
            }
            $der .= "\x02".pack('C', \strlen($number)).$number;
        }

        return "\x30".pack('C', \strlen($der)).$der;
    }
}
