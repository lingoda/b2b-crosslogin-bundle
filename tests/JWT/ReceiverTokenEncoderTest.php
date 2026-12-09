<?php

declare(strict_types = 1);

namespace Lingoda\CrossLoginBundle\Tests\JWT;

use Lcobucci\JWT\Encoding\ChainedFormatter;
use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Signer\Rsa\Sha256;
use Lcobucci\JWT\Token\Builder;
use Lexik\Bundle\JWTAuthenticationBundle\Encoder\LcobucciJWTEncoder;
use Lexik\Bundle\JWTAuthenticationBundle\Exception\JWTDecodeFailureException;
use Lexik\Bundle\JWTAuthenticationBundle\Exception\JWTEncodeFailureException;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWSProvider\LcobucciJWSProvider;
use Lexik\Bundle\JWTAuthenticationBundle\Services\KeyLoader\RawKeyLoader;
use Lingoda\CrossLoginBundle\JWT\ReceiverKeyLoader;
use Lingoda\CrossLoginBundle\JWT\ReceiverTokenEncoder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Webmozart\Assert\Assert;

/**
 * Signs real RS256 tokens with a private key and verifies them with the public key only, through
 * the same lexik classes the bundle wires for a receiver.
 */
#[CoversClass(ReceiverTokenEncoder::class)]
#[CoversClass(ReceiverKeyLoader::class)]
final class ReceiverTokenEncoderTest extends TestCase
{
    private const string RECEIVER_HOST = 'receiver.host';
    private const string SENDER_HOST = 'sender.host';

    /** @var array{private: string, public: string} */
    private static array $senderKeys;

    /** @var array{private: string, public: string} */
    private static array $otherKeys;

    public static function setUpBeforeClass(): void
    {
        self::$senderKeys = self::keyPair();
        self::$otherKeys = self::keyPair();
    }

    #[Test]
    public function acceptsAFreshTokenForThisApp(): void
    {
        $payload = $this->receiver()->decode($this->sign($this->claims()));

        self::assertSame('admin@example.com', $payload['username']);
        self::assertSame([self::RECEIVER_HOST], $payload['aud']);
    }

    #[Test]
    public function acceptsATokenWhoseAudienceListContainsThisApp(): void
    {
        $token = $this->sign(['aud' => ['other.host', self::RECEIVER_HOST]] + $this->claims());

        self::assertSame('admin@example.com', $this->receiver()->decode($token)['username']);
    }

    #[Test]
    public function acceptsALifetimeOfExactlyTheMaximum(): void
    {
        $now = time();
        $token = $this->sign(['iat' => $now, 'exp' => $now + ReceiverTokenEncoder::MAX_LIFETIME] + $this->claims());

        self::assertSame('admin@example.com', $this->receiver()->decode($token)['username']);
    }

    #[Test]
    public function acceptsATokenSignedWithAnAdditionalPublicKey(): void
    {
        $receiver = $this->receiver(additionalPublicKeys: [self::$otherKeys['public']]);

        $token = $this->sign($this->claims(), self::$otherKeys['private']);

        self::assertSame('admin@example.com', $receiver->decode($token)['username']);
    }

    #[Test]
    public function acceptsAnyIssuerWhenNoTrustedIssuerIsSet(): void
    {
        $token = $this->sign(['iss' => 'anything.host'] + $this->claims());

        self::assertSame(
            'admin@example.com',
            $this->receiver(trustedIssuer: null, issuerRequired: false)->decode($token)['username'],
        );
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function refusedClaims(): iterable
    {
        $audience = 'The token is not meant for this app.';
        $issuer = 'The token comes from an issuer this receiver does not trust.';
        $lifetime = 'The token is not a short-lived cross-login token.';

        yield 'no audience' => [['aud' => null], $audience];
        yield 'the audience of another host' => [['aud' => ['other.host']], $audience];
        yield 'an empty audience' => [['aud' => ['']], $audience];
        yield 'another issuer' => [['iss' => 'other.host'], $issuer];
        yield 'no issuer' => [['iss' => null], $issuer];
        yield 'a lifetime of 11 seconds' => [['iat' => time(), 'exp' => time() + ReceiverTokenEncoder::MAX_LIFETIME + 1], $lifetime];
        yield 'a session token that lives an hour' => [['iat' => time(), 'exp' => time() + 3600], $lifetime];
    }

    /**
     * @param array<string, mixed> $override
     */
    #[Test]
    #[DataProvider('refusedClaims')]
    public function refusesATokenWith(array $override, string $reason): void
    {
        $token = $this->sign(array_filter($override + $this->claims(), static fn (mixed $value): bool => null !== $value));

        self::expectException(JWTDecodeFailureException::class);
        self::expectExceptionMessage($reason);

        $this->receiver()->decode($token);
    }

    /**
     * @return iterable<string, array{0: ?string}>
     */
    public static function unsetTrustedIssuers(): iterable
    {
        yield 'null, from default::' => [null];
        yield 'empty' => [''];
    }

    #[Test]
    #[DataProvider('unsetTrustedIssuers')]
    public function aConfiguredButUnsetTrustedIssuerRefusesEveryToken(?string $trustedIssuer): void
    {
        self::expectException(JWTDecodeFailureException::class);
        self::expectExceptionMessage('The token comes from an issuer this receiver does not trust.');

        $this->receiver(trustedIssuer: $trustedIssuer, issuerRequired: true)->decode($this->sign($this->claims()));
    }

    #[Test]
    public function refusesATokenWithoutIssuedAt(): void
    {
        $token = $this->signWithoutIssuedAt();

        self::expectException(JWTDecodeFailureException::class);
        self::expectExceptionMessage('The token is not a short-lived cross-login token.');

        $this->receiver()->decode($token);
    }

    #[Test]
    public function refusesATokenWithoutExpiry(): void
    {
        $claims = $this->claims();
        unset($claims['exp']);

        self::expectException(JWTDecodeFailureException::class);

        $this->receiver()->decode($this->sign($claims));
    }

    #[Test]
    public function refusesAnExpiredToken(): void
    {
        $token = $this->sign(['iat' => time() - 60, 'exp' => time() - 55] + $this->claims());

        self::expectException(JWTDecodeFailureException::class);

        $this->receiver()->decode($token);
    }

    #[Test]
    public function refusesATokenSignedWithAnotherKey(): void
    {
        $token = $this->sign($this->claims(), self::$otherKeys['private']);

        self::expectException(JWTDecodeFailureException::class);

        $this->receiver()->decode($token);
    }

    /**
     * @return iterable<string, array{0: ?string}>
     */
    public static function missingPublicKeys(): iterable
    {
        yield 'null' => [null];
        yield 'empty' => [''];
        yield 'blank' => ['  '];
    }

    #[Test]
    #[DataProvider('missingPublicKeys')]
    public function refusesEveryTokenWithoutAPublicKey(?string $publicKey): void
    {
        try {
            $this->receiver(publicKey: $publicKey)->decode($this->sign($this->claims()));
            self::fail('A receiver without a public key accepted a token.');
        } catch (JWTDecodeFailureException $exception) {
            self::assertSame(JWTDecodeFailureException::INVALID_TOKEN, $exception->getReason());
            self::assertSame('The cross-login receiver has no public key.', $exception->getPrevious()?->getMessage());
        }
    }

    #[Test]
    public function theKeyLoaderNeverGivesASigningKey(): void
    {
        $loader = new ReceiverKeyLoader(self::$senderKeys['public']);

        self::assertNull($loader->getSigningKey());
        self::assertNull($loader->getPassphrase());
        self::assertSame(self::$senderKeys['public'], $loader->loadKey(ReceiverKeyLoader::TYPE_PUBLIC));

        self::expectException(\RuntimeException::class);
        $loader->loadKey(ReceiverKeyLoader::TYPE_PRIVATE);
    }

    #[Test]
    public function theKeyLoaderRefusesToLoadAMissingPublicKey(): void
    {
        self::expectException(\RuntimeException::class);

        (new ReceiverKeyLoader(null))->loadKey(ReceiverKeyLoader::TYPE_PUBLIC);
    }

    #[Test]
    public function neverSigns(): void
    {
        self::expectException(JWTEncodeFailureException::class);

        $this->receiver()->encode($this->claims());
    }

    #[Test]
    public function theKeyLoaderDropsUnsetKeys(): void
    {
        $loader = new ReceiverKeyLoader('', [null, '', ' ', self::$otherKeys['public']]);

        self::assertNull($loader->getPublicKey());
        self::assertSame([self::$otherKeys['public']], $loader->getAdditionalPublicKeys());
    }

    /**
     * @param list<mixed> $additionalPublicKeys
     */
    private function receiver(
        ?string $publicKey = 'sender',
        array $additionalPublicKeys = [],
        ?string $trustedIssuer = self::SENDER_HOST,
        bool $issuerRequired = true,
    ): ReceiverTokenEncoder {
        $publicKey = 'sender' === $publicKey ? self::$senderKeys['public'] : $publicKey;

        return new ReceiverTokenEncoder(
            new LcobucciJWTEncoder(new LcobucciJWSProvider(
                new ReceiverKeyLoader($publicKey, $additionalPublicKeys),
                'RS256',
                null,
                5,
                false,
            )),
            [self::RECEIVER_HOST],
            $trustedIssuer,
            $issuerRequired,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function claims(): array
    {
        return [
            'username' => 'admin@example.com',
            'iss' => self::SENDER_HOST,
            'aud' => self::RECEIVER_HOST,
            'iat' => time(),
            'exp' => time() + 5,
        ];
    }

    /**
     * @param array<string, mixed> $claims
     */
    private function sign(array $claims, ?string $privateKey = null): string
    {
        $privateKey ??= self::$senderKeys['private'];
        $signer = new LcobucciJWTEncoder(new LcobucciJWSProvider(new RawKeyLoader($privateKey, null, null), 'RS256', null, 0));

        return $signer->encode($claims);
    }

    private function signWithoutIssuedAt(): string
    {
        $privateKey = self::$senderKeys['private'];
        Assert::stringNotEmpty($privateKey);

        return (new Builder(new JoseEncoder(), ChainedFormatter::default()))
            ->issuedBy(self::SENDER_HOST)
            ->permittedFor(self::RECEIVER_HOST)
            ->expiresAt(new \DateTimeImmutable('+5 seconds'))
            ->withClaim('username', 'admin@example.com')
            ->getToken(new Sha256(), InMemory::plainText($privateKey))
            ->toString()
        ;
    }

    /**
     * @return array{private: string, public: string}
     */
    private static function keyPair(): array
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => \OPENSSL_KEYTYPE_RSA]);
        Assert::notFalse($key);
        Assert::true(openssl_pkey_export($key, $private));
        Assert::string($private);
        $details = openssl_pkey_get_details($key);
        Assert::isArray($details);
        Assert::string($details['key']);

        return ['private' => $private, 'public' => $details['key']];
    }
}
