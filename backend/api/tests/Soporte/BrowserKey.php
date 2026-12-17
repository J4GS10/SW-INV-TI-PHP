<?php

declare(strict_types=1);

namespace App\Tests\Soporte;

use App\Seguridad\SessionKeyProof;

/** The key a browser keeps, signing what frontend/src/api/sessionKey.ts signs. */
final readonly class BrowserKey
{
    private \OpenSSLAsymmetricKey $key;

    public function __construct()
    {
        $key = openssl_pkey_new(['private_key_type' => \OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        \assert(false !== $key);
        $this->key = $key;
    }

    /** @param array<string, mixed> $header changes to the header, to test refused proofs */
    public function proof(string $path, ?string $nonce = null, string $method = 'POST', array $header = []): string
    {
        $details = openssl_pkey_get_details($this->key);
        \assert(false !== $details);
        $coordinate = static fn (string $name): string => SessionKeyProof::encode(str_pad($details['ec'][$name], 32, "\x00", \STR_PAD_LEFT));
        $parts = [
            ['typ' => 'dpop+jwt', 'alg' => 'ES256', 'jwk' => ['kty' => 'EC', 'crv' => 'P-256', 'x' => $coordinate('x'), 'y' => $coordinate('y')], ...$header],
            ['htm' => $method, 'htu' => "https://localhost{$path}", 'iat' => time(), 'jti' => bin2hex(random_bytes(8)), ...(null === $nonce ? [] : ['nonce' => $nonce])],
        ];
        $signed = implode('.', array_map(static fn (array $p): string => SessionKeyProof::encode(json_encode($p, \JSON_THROW_ON_ERROR)), $parts));
        openssl_sign($signed, $der, $this->key, \OPENSSL_ALGO_SHA256);

        return $signed.'.'.SessionKeyProof::encode(self::raw($der));
    }

    /** From the DER of openssl to the two 32-byte numbers of JOSE. */
    private static function raw(string $der): string
    {
        $raw = '';
        for ($i = 0, $at = 2; $i < 2; ++$i) {
            $length = \ord($der[$at + 1]);
            $raw .= str_pad(ltrim(substr($der, $at + 2, $length), "\x00"), 32, "\x00", \STR_PAD_LEFT);
            $at += 2 + $length;
        }

        return $raw;
    }
}
