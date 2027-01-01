<?php

declare(strict_types=1);

namespace Intervention\HttpAuth\Vaults;

use Intervention\HttpAuth\Directive;
use Intervention\HttpAuth\Exceptions\AuthentificationException;
use Intervention\HttpAuth\Interfaces\DirectiveInterface;
use Intervention\HttpAuth\Interfaces\TokenInterface;
use Intervention\HttpAuth\Type;

class DigestVault extends AbstractVault
{
    /**
     * Lifetime of a server-issued nonce in seconds.
     */
    private const NONCE_LIFETIME = 300;

    /**
     * {@inheritdoc}
     *
     * @see VaultInterface::verify()
     */
    public function verify(TokenInterface $token): void
    {
        if ($token->username() !== $this->username()) {
            throw new AuthentificationException();
        }

        if (!$this->isValidNonce($token->nonce())) {
            throw new AuthentificationException();
        }

        if ($token->uri() !== $this->requestUri()) {
            throw new AuthentificationException();
        }

        if ($token->response() !== $this->tokenHash($token)) {
            throw new AuthentificationException();
        }
    }

    /**
     * {@inheritdoc}
     *
     * @see VaultInterface::type()
     */
    public function type(): Type
    {
        return Type::DIGEST;
    }

    /**
     * {@inheritdoc}
     *
     * @see VaultInterface::directive()
     */
    public function directive(): DirectiveInterface
    {
        return new Directive([
            'realm' => $this->realm(),
            'qop' => 'auth',
            'nonce' => $this->generateNonce(),
            'opaque' => md5($this->realm()),
        ]);
    }

    /**
     * Build and return hash from given token.
     */
    private function tokenHash(TokenInterface $token): string
    {
        $method = isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : 'GET';

        return md5(implode(':', [
            md5(sprintf('%s:%s:%s', $token->username(), $this->realm(), $this->password())),
            $token->nonce(),
            $token->nc(),
            $token->cnonce(),
            $token->qop(),
            md5(sprintf('%s:%s', $method, $token->uri())),
        ]));
    }

    /**
     * Build a server-issued nonce, binding it to this realm/password and
     * the time it was issued, so it can be verified later without keeping
     * server-side state.
     */
    private function generateNonce(): string
    {
        $timestamp = time();

        return $timestamp . ':' . $this->nonceSignature($timestamp);
    }

    /**
     * Compute the signature for a nonce issued at the given timestamp
     */
    private function nonceSignature(int $timestamp): string
    {
        return hash_hmac('sha256', $timestamp . ':' . $this->realm(), $this->password());
    }

    /**
     * Check that the given nonce was issued by this vault and is still within its lifetime.
     */
    private function isValidNonce(?string $nonce): bool
    {
        if ($nonce === null || !str_contains($nonce, ':')) {
            return false;
        }

        [$timestamp, $signature] = explode(':', $nonce, 2);

        if (!ctype_digit($timestamp)) {
            return false;
        }

        if ((time() - (int) $timestamp) > self::NONCE_LIFETIME) {
            return false;
        }

        return hash_equals($this->nonceSignature((int) $timestamp), $signature);
    }

    /**
     * Return the URI of the current request.
     */
    private function requestUri(): string
    {
        return $_SERVER['REQUEST_URI'] ?? $_SERVER['PHP_SELF'] ?? '/';
    }
}
