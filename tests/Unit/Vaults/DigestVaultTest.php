<?php

declare(strict_types=1);

namespace Intervention\HttpAuth\Tests\Unit\Vaults;

use Intervention\HttpAuth\Directive;
use Intervention\HttpAuth\Exceptions\AuthentificationException;
use Intervention\HttpAuth\Tokens\HttpAuthentification;
use Intervention\HttpAuth\Tokens\HttpAuthorization;
use Intervention\HttpAuth\Tokens\PhpAuthDigest;
use Intervention\HttpAuth\Tokens\PhpAuthUser;
use Intervention\HttpAuth\Tokens\RedirectHttpAuthorization;
use Intervention\HttpAuth\Vaults\DigestVault;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class DigestVaultTest extends TestCase
{
    /**
     * Fetch a freshly issued, validly signed nonce from the given vault
     */
    private function issueNonce(DigestVault $vault): string
    {
        preg_match('/nonce="([^"]+)"/', (string) $vault->directive(), $matches);

        return $matches[1];
    }

    /**
     * Build a nonce for the given vault that is signed correctly but was
     * issued at the given point in time (e.g. in the past, to simulate an
     * expired nonce)
     */
    private function issueNonceAt(DigestVault $vault, int $timestamp): string
    {
        $method = (new ReflectionClass($vault))->getMethod('nonceSignature');

        return $timestamp . ':' . $method->invoke($vault, $timestamp);
    }

    /**
     * Compute the expected "response" value for a digest request made by
     * user "test" with password "secret" in realm "Secured Area"
     */
    private function response(string $nonce, string $nc, string $cnonce, string $uri): string
    {
        $ha1 = md5('test:Secured Area:secret');
        $ha2 = md5(sprintf('GET:%s', $uri));

        return md5(implode(':', [$ha1, $nonce, $nc, $cnonce, 'auth', $ha2]));
    }

    public function testDirective(): void
    {
        $vault = new DigestVault('myRealm', 'myUsername', 'myPassword');
        $this->assertInstanceOf(Directive::class, $vault->directive());
    }

    public function testVerifyPhpAuthUserNegative(): void
    {
        $_SERVER['PHP_AUTH_USER'] = 'myUsername';
        $_SERVER['PHP_AUTH_PW'] = 'myPassword';

        $vault = new DigestVault('myUsername', 'myPassword');
        $token = new PhpAuthUser();

        $this->expectException(AuthentificationException::class);
        $vault->verify($token);
    }

    public function testVerifyHttpAuthentificationNegative(): void
    {
        $_SERVER['HTTP_AUTHENTICATION'] = implode(' ', [
            'basic',
            base64_encode('myUsername:myPassword'),
        ]);

        $vault = new DigestVault('myUsername', 'myPassword');
        $token = new HttpAuthentification();

        $this->expectException(AuthentificationException::class);
        $vault->verify($token);
    }

    public function testVerifyRedirectHttpAuthorizationNegative(): void
    {
        $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] = implode(' ', [
            'basic',
            base64_encode('myUsername:myPassword'),
        ]);

        $vault = new DigestVault('myUsername', 'myPassword');
        $token = new RedirectHttpAuthorization();

        $this->expectException(AuthentificationException::class);
        $vault->verify($token);
    }

    public function testVerifyPhpAuthDigestPositive(): void
    {
        $vault = new DigestVault('test', 'secret');
        $nonce = $this->issueNonce($vault);

        $_SERVER['REQUEST_URI'] = '/';
        $response = $this->response($nonce, '00000009', '734e3162a84e4ff5', '/');

        $_SERVER['PHP_AUTH_DIGEST'] = sprintf(
            'username="test", realm="Secured Area", nonce="%s", uri="/", ' .
            'response="%s", opaque="6e2e6cb06b9aadaae7a38209f54bb531", ' .
            'qop=auth, nc=00000009, cnonce="734e3162a84e4ff5"',
            $nonce,
            $response,
        );

        $token = new PhpAuthDigest();

        $this->expectNotToPerformAssertions();
        $vault->verify($token);
    }

    public function testVerifyPhpAuthDigestNegative(): void
    {
        $vault = new DigestVault('test', 'secret');
        $nonce = $this->issueNonce($vault);

        $_SERVER['REQUEST_URI'] = '/';
        $response = $this->response($nonce, '00000009', '734e3162a84e4ff5', '/');

        $_SERVER['PHP_AUTH_DIGEST'] = sprintf(
            'username="test", realm="Secured Area", nonce="%s", uri="/", ' .
            'response="%s", opaque="6e2e6cb06b9aadaae7a38209f54bb531", ' .
            'qop=auth, nc=00000009, cnonce="734e3162a84e4ff5"',
            $nonce,
            $response,
        );

        $vault = new DigestVault('foo', 'bar');
        $token = new PhpAuthDigest();

        $this->expectException(AuthentificationException::class);
        $vault->verify($token);
    }

    public function testVerifyHttpAuthorizationPositive(): void
    {
        $vault = new DigestVault('test', 'secret');
        $nonce = $this->issueNonce($vault);

        $_SERVER['REQUEST_URI'] = '/';
        $response = $this->response($nonce, '00000004', 'cfcfec29a4eb6299', '/');

        $_SERVER['HTTP_AUTHORIZATION'] = sprintf(
            'Digest username="test", realm="Secured Area", nonce="%s", ' .
            'uri="/", response="%s", opaque="6e2e6cb06b9aadaae7a38209f54bb531", ' .
            'qop=auth, nc=00000004, cnonce="cfcfec29a4eb6299"',
            $nonce,
            $response,
        );

        $token = new HttpAuthorization();

        $this->expectNotToPerformAssertions();
        $vault->verify($token);
    }

    public function testVerifyHttpAuthorizationNegative(): void
    {
        $vault = new DigestVault('test', 'secret');
        $nonce = $this->issueNonce($vault);

        $_SERVER['REQUEST_URI'] = '/';
        $response = $this->response($nonce, '00000004', 'cfcfec29a4eb6299', '/');

        $_SERVER['HTTP_AUTHORIZATION'] = sprintf(
            'Digest username="test", realm="Secured Area", nonce="%s", ' .
            'uri="/", response="%s", opaque="6e2e6cb06b9aadaae7a38209f54bb531", ' .
            'qop=auth, nc=00000004, cnonce="cfcfec29a4eb6299"',
            $nonce,
            $response,
        );

        $vault = new DigestVault('foo', 'bar');
        $token = new HttpAuthorization();

        $this->expectException(AuthentificationException::class);
        $vault->verify($token);
    }

    public function testVerifyFailsWhenUriDoesNotMatchRequestedResource(): void
    {
        $vault = new DigestVault('test', 'secret');
        $nonce = $this->issueNonce($vault);

        // header was captured for "/file.php" but is replayed against "/other.php"
        $_SERVER['REQUEST_URI'] = '/other.php';
        $response = $this->response($nonce, '00000009', '734e3162a84e4ff5', '/file.php');

        $_SERVER['PHP_AUTH_DIGEST'] = sprintf(
            'username="test", realm="Secured Area", nonce="%s", uri="/file.php", ' .
            'response="%s", opaque="6e2e6cb06b9aadaae7a38209f54bb531", ' .
            'qop=auth, nc=00000009, cnonce="734e3162a84e4ff5"',
            $nonce,
            $response,
        );

        $token = new PhpAuthDigest();

        $this->expectException(AuthentificationException::class);
        $vault->verify($token);
    }

    public function testVerifyFailsWithTamperedNonce(): void
    {
        $vault = new DigestVault('test', 'secret');
        $nonce = $this->issueNonce($vault) . 'tampered';

        $_SERVER['REQUEST_URI'] = '/';
        $response = $this->response($nonce, '00000009', '734e3162a84e4ff5', '/');

        $_SERVER['PHP_AUTH_DIGEST'] = sprintf(
            'username="test", realm="Secured Area", nonce="%s", uri="/", ' .
            'response="%s", opaque="6e2e6cb06b9aadaae7a38209f54bb531", ' .
            'qop=auth, nc=00000009, cnonce="734e3162a84e4ff5"',
            $nonce,
            $response,
        );

        $token = new PhpAuthDigest();

        $this->expectException(AuthentificationException::class);
        $vault->verify($token);
    }

    public function testVerifyFailsWithExpiredNonce(): void
    {
        $vault = new DigestVault('test', 'secret');
        $nonce = $this->issueNonceAt($vault, time() - 3600);

        $_SERVER['REQUEST_URI'] = '/';
        $response = $this->response($nonce, '00000009', '734e3162a84e4ff5', '/');

        $_SERVER['PHP_AUTH_DIGEST'] = sprintf(
            'username="test", realm="Secured Area", nonce="%s", uri="/", ' .
            'response="%s", opaque="6e2e6cb06b9aadaae7a38209f54bb531", ' .
            'qop=auth, nc=00000009, cnonce="734e3162a84e4ff5"',
            $nonce,
            $response,
        );

        $token = new PhpAuthDigest();

        $this->expectException(AuthentificationException::class);
        $vault->verify($token);
    }
}
