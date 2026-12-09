<?php

declare(strict_types = 1);

namespace Lingoda\CrossLoginBundle\Web\Controller;

use Lingoda\CrossLoginBundle\JWT\TokenHandler;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;

/**
 * @deprecated since 1.5, removed in 2.0. It signs a token for any URL from the request, which makes
 *             it an open redirect. Build the target on the server and call TokenHandler::signUrl().
 */
final readonly class SignAndRedirectController
{
    public function __construct(
        private TokenHandler $tokenHandler
    ) {
    }

    public function __invoke(
        #[MapQueryParameter] string $url,
    ): RedirectResponse {
        return new RedirectResponse($this->tokenHandler->signUrl($url));
    }
}
