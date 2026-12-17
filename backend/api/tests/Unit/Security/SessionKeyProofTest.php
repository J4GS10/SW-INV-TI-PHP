<?php

declare(strict_types=1);

namespace App\Tests\Unit\Security;

use App\Seguridad\SessionKeyProof;
use App\Tests\Soporte\BrowserKey;
use PHPUnit\Framework\TestCase;

final class SessionKeyProofTest extends TestCase
{
    private const string PATH = '/api/v1/login/refresh';

    public function testAGoodProofGivesAStableThumbprintAndItsNonce(): void
    {
        $key = new BrowserKey();
        // Many signatures: some carry numbers with leading zeros, which DER and JOSE write differently.
        for ($i = 0; $i < 300; ++$i) {
            $proof = SessionKeyProof::verify($key->proof(self::PATH, "n{$i}"), 'POST', self::PATH);
            self::assertNotNull($proof);
            self::assertSame("n{$i}", $proof->nonce);
            self::assertSame($proof->thumbprint, SessionKeyProof::verify($key->proof(self::PATH), 'POST', self::PATH)?->thumbprint);
        }
        self::assertSame(43, \strlen($proof->thumbprint));
        self::assertNotSame($proof->thumbprint, SessionKeyProof::verify((new BrowserKey())->proof(self::PATH), 'POST', self::PATH)?->thumbprint);
    }

    public function testEverythingElseIsNoProof(): void
    {
        $key = new BrowserKey();
        $good = $key->proof(self::PATH, 'n');
        [$header, $claims, $signature] = explode('.', $good);
        $otherClaims = explode('.', $key->proof(self::PATH, 'm'))[1];
        $bad = [
            'none' => null, 'empty' => '', 'text' => 'a.b.c', 'huge' => str_repeat('a', 5000),
            'changed claims' => "{$header}.{$otherClaims}.{$signature}",
            'key of another' => explode('.', (new BrowserKey())->proof(self::PATH))[0].".{$claims}.{$signature}",
            'short signature' => "{$header}.{$claims}.".substr($signature, 0, 40),
            'algorithm none' => $key->proof(self::PATH, 'n', header: ['alg' => 'none']),
            'symmetric algorithm' => $key->proof(self::PATH, 'n', header: ['alg' => 'HS256']),
            'another type' => $key->proof(self::PATH, 'n', header: ['typ' => 'JWT']),
            'point off the curve' => $key->proof(self::PATH, 'n', header: ['jwk' => ['kty' => 'EC', 'crv' => 'P-256',
                'x' => SessionKeyProof::encode(str_repeat("\x01", 32)), 'y' => SessionKeyProof::encode(str_repeat("\x02", 32))]]),
            'jwk of other types' => $key->proof(self::PATH, 'n', header: ['jwk' => ['kty' => 'EC', 'crv' => 'P-256', 'x' => ['a'], 'y' => 1]]),
            'another path' => $key->proof('/api/v1/login/access-token', 'n'),
            'another method' => $key->proof(self::PATH, 'n', 'GET'),
        ];
        foreach ($bad as $case => $proof) {
            self::assertNull(SessionKeyProof::verify($proof, 'POST', self::PATH), $case);
        }
        self::assertNotNull(SessionKeyProof::verify($good, 'POST', self::PATH));
    }
}
