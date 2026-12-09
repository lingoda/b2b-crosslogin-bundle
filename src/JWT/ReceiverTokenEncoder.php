<?php

declare(strict_types = 1);

namespace Lingoda\CrossLoginBundle\JWT;

use Lexik\Bundle\JWTAuthenticationBundle\Encoder\JWTEncoderInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Exception\JWTDecodeFailureException;
use Lexik\Bundle\JWTAuthenticationBundle\Exception\JWTEncodeFailureException;

/**
 * Verifies a cross-login token for one receiver, and refuses anything that is not a fresh hand-off
 * meant for this app.
 *
 * The checks live here, not in the global JWT_DECODED listener, because that listener also sees the
 * app's own session tokens, which have no audience and live for an hour.
 */
final readonly class ReceiverTokenEncoder implements JWTEncoderInterface
{
    /**
     * The longest life a hand-off token may have: the maximum `token_ttl` of a sender.
     */
    public const int MAX_LIFETIME = 10;

    /**
     * @param list<string> $audiences the hosts this app answers to
     */
    public function __construct(
        private JWTEncoderInterface $encoder,
        private array $audiences,
        private ?string $trustedIssuer = null,
        private bool $issuerRequired = false,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     *
     * @throws JWTEncodeFailureException always: a receiver verifies tokens and never signs one
     */
    public function encode(array $data): string
    {
        throw new JWTEncodeFailureException(
            JWTEncodeFailureException::INVALID_CONFIG,
            'A cross-login receiver verifies tokens and never signs one.',
        );
    }

    /**
     * @param string $token
     *
     * @throws JWTDecodeFailureException
     * @return array<string, mixed>
     */
    public function decode($token): array
    {
        /** @var array<string, mixed> $payload */
        $payload = $this->encoder->decode($token);

        if (!$this->hasAcceptedAudience($payload['aud'] ?? null)) {
            throw $this->invalid('The token is not meant for this app.', $payload);
        }

        // The issuer check is decided when the container is built, from the configuration. At runtime
        // an unset environment variable gives null or an empty string: that refuses every token, as an
        // unset public key does, instead of switching the check off.
        if ($this->issuerRequired
            && (null === $this->trustedIssuer || '' === $this->trustedIssuer || ($payload['iss'] ?? null) !== $this->trustedIssuer)
        ) {
            throw $this->invalid('The token comes from an issuer this receiver does not trust.', $payload);
        }

        $issuedAt = $payload['iat'] ?? null;
        $expiresAt = $payload['exp'] ?? null;
        if (!\is_int($issuedAt) || !\is_int($expiresAt) || $expiresAt - $issuedAt > self::MAX_LIFETIME) {
            throw $this->invalid('The token is not a short-lived cross-login token.', $payload);
        }

        return $payload;
    }

    private function hasAcceptedAudience(mixed $audience): bool
    {
        $audiences = array_filter(
            \is_array($audience) ? $audience : [$audience],
            static fn (mixed $value): bool => \is_string($value) && '' !== $value,
        );

        return [] !== array_intersect($audiences, $this->audiences);
    }

    /**
     * @param array<string, mixed>|null $payload
     */
    private function invalid(string $message, ?array $payload = null): JWTDecodeFailureException
    {
        return new JWTDecodeFailureException(JWTDecodeFailureException::INVALID_TOKEN, $message, null, $payload);
    }
}
