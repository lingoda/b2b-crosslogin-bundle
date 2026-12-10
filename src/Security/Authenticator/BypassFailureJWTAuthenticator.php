<?php

declare(strict_types = 1);

namespace Lingoda\CrossLoginBundle\Security\Authenticator;

use Lexik\Bundle\JWTAuthenticationBundle\Security\Authenticator\JWTAuthenticator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Exception\AuthenticationException;

/**
 * Lets the request through when the token is missing or unusable, so the receive controller can
 * dispatch a failure that the app redirects on.
 *
 * @internal the base of ReceiverJWTAuthenticator; put `lingoda_cross_login.receiver.<name>.authenticator`
 *           on a firewall, not this class
 */
class BypassFailureJWTAuthenticator extends JWTAuthenticator
{
    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): ?Response
    {
        parent::onAuthenticationFailure($request, $exception);

        return null;
    }
}
