<?php

declare(strict_types = 1);

namespace Lingoda\CrossLoginBundle\JWT;

use Lexik\Bundle\JWTAuthenticationBundle\Services\KeyLoader\KeyLoaderInterface;

/**
 * The keys of a receiver: public keys only, given as PEM strings.
 *
 * Lexik's key loaders do not fit: `RawKeyLoader` derives a missing public key from the signing key,
 * which a receiver must never have, and lexik reads additional public keys from files only.
 */
final readonly class ReceiverKeyLoader implements KeyLoaderInterface
{
    private ?string $publicKey;

    /** @var list<string> */
    private array $additionalPublicKeys;

    /**
     * The keys come from environment variables, so an unset key arrives as null or as an empty
     * string. Those are dropped here.
     *
     * @param array<mixed> $additionalPublicKeys
     */
    public function __construct(?string $publicKey, array $additionalPublicKeys = [])
    {
        $this->publicKey = self::isKey($publicKey) ? $publicKey : null;
        $this->additionalPublicKeys = array_values(array_filter($additionalPublicKeys, self::isKey(...)));
    }

    /**
     * @param string $type
     *
     * @throws \RuntimeException for a signing key, or when no public key is set
     */
    public function loadKey($type): string
    {
        if (self::TYPE_PUBLIC !== $type) {
            throw new \RuntimeException('A cross-login receiver has no signing key.');
        }

        if (null === $this->publicKey) {
            throw new \RuntimeException('The cross-login receiver has no public key.');
        }

        return $this->publicKey;
    }

    public function getPassphrase(): ?string
    {
        return null;
    }

    public function getSigningKey(): ?string
    {
        return null;
    }

    public function getPublicKey(): ?string
    {
        return $this->publicKey;
    }

    /**
     * @return list<string>
     */
    public function getAdditionalPublicKeys(): array
    {
        return $this->additionalPublicKeys;
    }

    /**
     * @phpstan-assert-if-true string $key
     */
    private static function isKey(mixed $key): bool
    {
        return \is_string($key) && '' !== trim($key);
    }
}
