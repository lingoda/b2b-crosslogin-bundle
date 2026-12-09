<?php

declare(strict_types = 1);

use Lingoda\CrossLoginBundle\Web\Controller\SignAndRedirectController;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

/**
 * @deprecated since 1.5, removed in 2.0: the sign-and-redirect route signs a token for any URL from the
 *             request. Build the target on the server and redirect to TokenHandler::signUrl().
 */
return function (RoutingConfigurator $routes): void {
    $routes->add('lingoda_crosslogin_sign_and_redirect', '/crosslogin/sign-and-redirect')
        ->controller(SignAndRedirectController::class)
        ->methods(['GET'])
    ;
};
