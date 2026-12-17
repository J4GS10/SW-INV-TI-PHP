<?php

declare(strict_types=1);

namespace App\Tests\Integracion;

use App\Dominio\Ident;
use App\Repositorio\SesionRepositorio;
use App\Seguridad\Tokens;
use App\Tests\Soporte\BrowserKey;
use App\Tests\Soporte\DatosPrueba as D;
use App\Tests\Soporte\PruebaApi;

/** A session opened by a browser with a key is only renewed by that browser: a copied cookie is worth nothing. */
final class SessionKeyTest extends PruebaApi
{
    private const string LOGIN = '/api/v1/login/access-token';
    private const string REFRESH = '/api/v1/login/refresh';

    public function testOnlyTheBrowserThatOpenedTheSessionRenewsIt(): void
    {
        $user = D::crearUsuario();
        $key = new BrowserKey();
        $first = $this->signIn($user['username'], $key);

        // The thief has the cookie and the same user agent, but not the key. Neither attempt touches the real session.
        self::assertSame([401, 'SESSION_KEY_REQUIRED'], $this->renew($first));
        self::assertSame([401, 'SESSION_KEY_REQUIRED'], $this->renew($first, (new BrowserKey())->proof(self::REFRESH, $this->nonce($first))));
        self::assertSame(2, $this->audited($user['id'], 'SESSION_KEY_REJECTED'));

        // The browser after a reload: it does not know what to sign, the server says it and it repeats.
        self::assertSame([401, 'USE_DPOP_NONCE'], $this->renew($first, $key->proof(self::REFRESH)));
        $nonce = (string) $this->cliente->getResponse()->headers->get('DPoP-Nonce');
        self::assertSame(200, $this->renew($first, $key->proof(self::REFRESH, $nonce))[0]);
        $second = $this->refreshCookie();

        // The answer brings what the next renewal signs; a proof already used does not serve for another token.
        $next = (string) $this->cliente->getResponse()->headers->get('DPoP-Nonce');
        self::assertNotSame($nonce, $next);
        self::assertSame([401, 'USE_DPOP_NONCE'], $this->renew($second, $key->proof(self::REFRESH, $nonce)));
        self::assertSame(200, $this->renew($second, $key->proof(self::REFRESH, $next))[0]);

        // The lost answer can still be repeated, now with the key too; without it, not even within the margin.
        self::assertSame([401, 'SESSION_KEY_REQUIRED'], $this->renew($second));
        self::assertSame(200, $this->renew($second, $key->proof(self::REFRESH, $next))[0]);
        self::assertSame(0, $this->audited($user['id'], 'REFRESH_TOKEN_REUSE'));
    }

    public function testABrowserWithoutKeysKeepsWorking(): void
    {
        $user = D::crearUsuario();
        $first = $this->signIn($user['username'], null);
        self::assertSame(200, $this->renew($first)[0]);
        // A key that shows up later does not take over a session that began without one.
        self::assertSame(200, $this->renew($this->refreshCookie(), (new BrowserKey())->proof(self::REFRESH))[0]);
        self::assertSame(200, $this->renew($this->refreshCookie())[0]);
    }

    public function testASessionOfAnExternalProviderIsTiedInItsFirstRenewal(): void
    {
        $user = D::crearUsuario(['rol' => 'TECNICO']);
        $session = self::servicio(SesionRepositorio::class)->abrir($user['id'], '127.0.0.1', 'Symfony BrowserKit', 'sso');
        $tokens = self::servicio(Tokens::class);
        $refresh = $tokens->crearRefresh($user['username'], 'TECNICO', extra: ['sid' => Ident::aTexto($session['id']), 'amr' => 'sso']);
        $key = new BrowserKey();

        self::assertSame([401, 'USE_DPOP_NONCE'], $this->renew($refresh, $key->proof(self::REFRESH)));
        self::assertSame(200, $this->renew($refresh, $key->proof(self::REFRESH, $this->nonce($refresh)))[0]);
        self::assertSame([401, 'SESSION_KEY_REQUIRED'], $this->renew($this->refreshCookie()));
    }

    /** Signing out while a renewal is under way: both take the session first, so one waits for the other instead of blocking each other. */
    public function testSigningOutDuringARenewalDoesNotDeadlock(): void
    {
        $user = D::crearUsuario(['rol' => 'TECNICO']);
        $session = self::servicio(SesionRepositorio::class)->abrir($user['id'], '127.0.0.1', 'x', 'password');
        $refresh = self::servicio(Tokens::class)->crearRefresh($user['username'], 'TECNICO', extra: ['sid' => Ident::aTexto($session['id'])]);
        $renewal = D::conexion();
        $renewal->beginTransaction();
        try {
            $renewal->fetchOne('SELECT 1 FROM "SYS_SESION" WHERE "SES_Sesion" = :id FOR UPDATE', ['id' => $session['id']]);
            $process = proc_open(['php', 'tests/Soporte/sign_out.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, \dirname(__DIR__, 2),
                [...array_filter(getenv(), 'is_string'), 'APP_ENV' => 'test', 'REFRESH_TOKEN' => $refresh]);
            self::assertIsResource($process);
            sleep(4); // the sign-out is already waiting for the session
            $renewal->executeStatement('INSERT INTO "SYS_TOKEN_REVOCADO" ("TRV_Jti", "TRV_Tipo", "TRV_Fecha_Revocacion", "TRV_Expira", "USU_Usuario") '
                ."VALUES (:jti, 'refresh', SYSTIMESTAMP, SYSTIMESTAMP + INTERVAL '1' DAY, :u)", ['jti' => Tokens::jtiSinVerificar($refresh), 'u' => $user['id']]);
        } finally {
            $renewal->commit();
        }
        self::assertSame('ok', stream_get_contents($pipes[1]), (string) stream_get_contents($pipes[2]));
        proc_close($process);
        self::assertSame(1, D::contar('SELECT COUNT(*) FROM "SYS_SESION" WHERE "SES_Sesion" = :id AND "SES_Cerrada_En" IS NOT NULL', ['id' => $session['id']]));
    }

    private function signIn(string $username, ?BrowserKey $key): string
    {
        $this->cliente->request('POST', self::LOGIN, ['username' => $username, 'password' => D::PASSWORD],
            server: null === $key ? [] : ['HTTP_DPOP' => $key->proof(self::LOGIN)]);
        self::assertResponseIsSuccessful();

        return $this->refreshCookie();
    }

    /** @return array{0: int, 1: ?string} */
    private function renew(string $refresh, ?string $proof = null): array
    {
        [$status, $body] = $this->pedir('POST', self::REFRESH, ['refresh_token' => $refresh], cabeceras: null === $proof ? [] : ['DPoP' => $proof]);

        return [$status, $body['detail'] ?? null];
    }

    private function refreshCookie(): string
    {
        return (string) $this->cliente->getCookieJar()->get('rtk', '/api/v1/login')?->getValue();
    }

    private function nonce(string $refresh): string
    {
        return self::servicio(Tokens::class)->nonceDeRenovacion((string) Tokens::jtiSinVerificar($refresh));
    }

    private function audited(string $user, string $action): int
    {
        return D::contar('SELECT COUNT(*) FROM "INV_AUDITORIA_SISTEMA" WHERE "AUD_Accion" = :a AND "USU_Usuario" = :u', ['a' => $action, 'u' => $user]);
    }
}
