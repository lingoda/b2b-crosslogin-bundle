<?php

declare(strict_types = 1);

namespace Lingoda\CrossLoginBundle\Security\Authenticator;

use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use Lexik\Bundle\JWTAuthenticationBundle\TokenExtractor\TokenExtractorInterface;
use Lingoda\CrossLoginBundle\Routing\CrossLoginRoutes;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Core\User\UserProviderInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Authenticates a cross-login hand-off on the receive route of its own receiver, and nowhere else.
 *
 * A firewall that holds a receive route usually covers more pages than that route. Without this
 * guard, a valid hand-off token in the URL of any of those pages would log the user in. Matching the
 * receiver name also keeps a token for one receiver from logging in on another receiver's route.
 */
final class ReceiverJWTAuthenticator extends BypassFailureJWTAuthenticator
{
    /**
     * @param UserProviderInterface<UserInterface> $userProvider
     */
    public function __construct(
        JWTTokenManagerInterface $jwtManager,
        EventDispatcherInterface $eventDispatcher,
        TokenExtractorInterface $tokenExtractor,
        UserProviderInterface $userProvider,
        ?TranslatorInterface $translator = null,
        private readonly string $receiver = '',
    ) {
        parent::__construct($jwtManager, $eventDispatcher, $tokenExtractor, $userProvider, $translator);
    }

    public function supports(Request $request): bool
    {
        return '' !== $this->receiver
            && $this->receiver === $request->attributes->get(CrossLoginRoutes::RECEIVER_ATTRIBUTE)
            && parent::supports($request);
    }
}
