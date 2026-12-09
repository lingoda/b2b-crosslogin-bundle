<?php

declare(strict_types = 1);

namespace Lingoda\CrossLoginBundle\Tests\Security\Authenticator;

use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use Lexik\Bundle\JWTAuthenticationBundle\TokenExtractor\QueryParameterTokenExtractor;
use Lingoda\CrossLoginBundle\Routing\CrossLoginRoutes;
use Lingoda\CrossLoginBundle\Security\Authenticator\ReceiverJWTAuthenticator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\User\UserProviderInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

#[CoversClass(ReceiverJWTAuthenticator::class)]
final class ReceiverJWTAuthenticatorTest extends TestCase
{
    #[Test]
    public function supportsATokenOnTheReceiveRoute(): void
    {
        self::assertTrue($this->authenticator()->supports($this->request(onReceiveRoute: true, withToken: true)));
    }

    #[Test]
    public function ignoresATokenOnAnyOtherRoute(): void
    {
        self::assertFalse($this->authenticator()->supports($this->request(onReceiveRoute: false, withToken: true)));
    }

    #[Test]
    public function ignoresATokenOnTheReceiveRouteOfAnotherReceiver(): void
    {
        $request = $this->request(onReceiveRoute: true, withToken: true);
        $request->attributes->set(CrossLoginRoutes::RECEIVER_ATTRIBUTE, 'second_app');

        self::assertFalse($this->authenticator()->supports($request));
    }

    #[Test]
    public function supportsNothingWithoutAReceiverName(): void
    {
        self::assertFalse($this->authenticator('')->supports($this->request(onReceiveRoute: true, withToken: true)));
    }

    #[Test]
    public function ignoresTheReceiveRouteWithoutAToken(): void
    {
        self::assertFalse($this->authenticator()->supports($this->request(onReceiveRoute: true, withToken: false)));
    }

    #[Test]
    public function ignoresATokenThatIsNotInTheUrl(): void
    {
        $request = $this->request(onReceiveRoute: true, withToken: false);
        $request->cookies->set('BEARER', 'header.payload.signature');
        $request->headers->set('Authorization', 'Bearer header.payload.signature');

        self::assertFalse($this->authenticator()->supports($request));
    }

    #[Test]
    public function letsTheRequestThroughOnFailure(): void
    {
        $request = $this->request(onReceiveRoute: true, withToken: true);

        self::assertNull($this->authenticator()->onAuthenticationFailure($request, new AuthenticationException()));
    }

    private function authenticator(string $receiver = 'first_app'): ReceiverJWTAuthenticator
    {
        return new ReceiverJWTAuthenticator(
            $this->createMock(JWTTokenManagerInterface::class),
            $this->createMock(EventDispatcherInterface::class),
            new QueryParameterTokenExtractor('bearer'),
            $this->createMock(UserProviderInterface::class),
            null,
            $receiver,
        );
    }

    private function request(bool $onReceiveRoute, bool $withToken): Request
    {
        $request = Request::create('/cross-login/receive', 'GET', $withToken ? ['bearer' => 'header.payload.signature'] : []);
        if ($onReceiveRoute) {
            $request->attributes->set(CrossLoginRoutes::RECEIVER_ATTRIBUTE, 'first_app');
        }

        return $request;
    }
}
