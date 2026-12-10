# Lingoda B2B Cross-Login Bundle

This bundle hands a logged-in user from one Lingoda app to another. The sender signs a short-lived JWT for the
target URL. The receiver checks it with the sender's public key and logs the user in.

## Installation

```bash
composer require lingoda/b2b-crosslogin-bundle
```

Add the bundle to `config/bundles.php` if Flex did not:

```php
return [
    // ...
    Lingoda\CrossLoginBundle\LingodaCrossLoginBundle::class => ['all' => true],
];
```

## Keys

- The sender signs with its own private key: `lexik_jwt_authentication.secret_key`.
- The receiver verifies with the sender's **public key only**, set on the receiver (`public_key`). A private key
  never leaves the app that signs.
- The sender's key pair must be RSA (RS256), whatever algorithm the receiving app uses for its own tokens.
- Give each environment its own key pair. To rotate, put the new public key in `public_key` and keep the old one in
  `additional_public_keys` until the sender signs with the new pair. The additional keys are tried only when
  `public_key` is a valid key: a malformed `public_key` refuses every token.

## Configuration

```yaml
# config/packages/lingoda_cross_login.yaml
lingoda_cross_login:
    issuer: '%env(APP_DOMAIN)%'   # this app's host: the `iss` of the tokens it signs
    query_parameter_name: bearer  # the URL parameter that carries the token
    token_ttl: 5                  # seconds a signed token lives: 1 to 10, default 5
    # audiences: [...]            # hosts this app receives for; default: [issuer]
```

The `aud` of a token is the host (and port) of the target URL. A receiver accepts a token only for a host in
`audiences`, or else its own `issuer`.

## Sending

Build the target URL on the server and redirect to `TokenHandler::signUrl()`:

```php
return new RedirectResponse($tokenHandler->signUrl($receiveUrlOfTheOtherApp, ['targetPath' => $page]));
```

- The token is for the logged-in user, with `iss` = your `issuer` and `aud` = the host of the target URL.
- Extra claims, such as a landing page, go in the second argument. Never take the target URL from the request.
- In Twig: `crosslogin_sign_url(url)` signs a URL, and `crosslogin_generate_token(url)` returns only the token.

## Receiving a cross-login

A receiver lands the hand-off on one route, checks the token strictly, and dispatches events. The bundle owns the
route, the token checks, the claim decoding and the failure shape. Your app decides what a session is.

- **Stateful firewall:** the firewall keeps the user that it authenticated in the session. A `succeeded` listener
  only picks the landing page.
- **Stateless firewall (`stateless: true`):** a `succeeded` listener exchanges the hand-off for the app's own
  credentials, usually cookies.
- **A user that a `token_received` listener provisions is not logged in.** `setUser()` only names the user for the
  `succeeded` event, because the firewall already failed to authenticate. On a stateful firewall the `succeeded`
  listener must log that user in (for example with `Security::login()`) before it redirects. A stateless app mints
  its credentials for that user as usual.

A receiver refuses a token:

- signed with a key other than `public_key` or one of `additional_public_keys`;
- without an `aud` that this app answers to (`audiences`, or else `issuer`);
- from another issuer, when `trusted_issuer` is set (an unset or empty value then refuses every token);
- without `iat` or `exp`, or valid for more than 10 seconds;
- that is not in the URL query of its own receive route.

The receiver authenticator ignores the token on every other route. Another firewall that verifies with the same
key, and reads lexik's query parameter extractor, still accepts it there. When the receiver no longer needs lexik's
extractor, turn off `lexik_jwt_authentication.token_extractors.query_parameter`.

A token is not single-use: it can be replayed until it expires, at most 10 seconds plus 5 seconds of clock skew.

An empty `public_key` refuses every token, and the app still starts. So the key can come from an environment
variable that is not set yet.

The receive side is off until you opt in, so upgrading cannot give an app an endpoint it did not ask
for. Opting in takes four steps, per receiver.

### 1. Configure the receiver

```yaml
# config/packages/lingoda_cross_login.yaml
lingoda_cross_login:
    issuer: '%env(APP_DOMAIN)%'
    receivers:
        my_receiver:
            default_route: app_main   # where to go when no listener sets a Response
            public_key: '%env(default::base64:CROSS_LOGIN_PUBLIC_KEY)%'          # the sender's public key (PEM)
            additional_public_keys: ['%env(default::base64:CROSS_LOGIN_PUBLIC_KEY_PREVIOUS)%'] # optional, for a rotation
            # trusted_issuer: '%env(SENDER_DOMAIN)%'                  # optional: `iss` must equal it
            # error_query_parameter: crosslogin_error                  # optional, this is the default
```

Receivers are named because one app can receive on behalf of several hosts. For each receiver the bundle
registers `lingoda_cross_login.receiver.<name>.authenticator` and `.jwt_manager`. `public_key` is required.
`default::` keeps a missing variable from breaking the container: the receiver then refuses every token.

### 2. Import the route

```yaml
# config/routes.yaml
my_cross_login:
    resource: '@LingodaCrossLoginBundle/config/receive_routes.php'
    host: '%my_public_domain%'      # omit on a single-host app
    prefix: /cross-login
    name_prefix: 'my_cross_login_'
    defaults: { _crosslogin_receiver: my_receiver }
```

The bundle does not register the route itself, because only your app knows the host constraint and
the ordering: in an app with a catch-all route, this **must** be registered before that catch-all.
The route is named `receive`, so `name_prefix` is required to keep several receivers distinct.
`Lingoda\CrossLoginBundle\Routing\CrossLoginRoutes::RECEIVE_PATH` holds the recommended full path,
for senders in other apps that cannot generate the route.

### 3. Give the route a firewall

```yaml
# config/packages/security.yaml: above your catch-all firewall, first match wins
my_cross_login:
    host: '%my_public_domain%'
    pattern: ^/cross-login
    stateless: true
    provider: my_user_provider
    jwt:
        authenticator: lingoda_cross_login.receiver.my_receiver.authenticator
```

On a stateful app, put the same `jwt.authenticator` on the firewall that already covers the route instead. It
acts only on the receive route, so the other pages of that firewall do not accept the token.

```yaml
# config/packages/security.yaml: access_control
- { path: ^/cross-login, host: '%my_public_domain%', roles: PUBLIC_ACCESS }
```

`PUBLIC_ACCESS` is required: the receiver authenticator lets an unusable token through instead of returning 401,
so the controller can dispatch a failure your app can redirect on. Without it, a stateful firewall's entry point
saves the receive URL, token included, as the page to open after the login.

### 4. Listen

Three events fire, each under a name scoped to the receiver, so a listener in a multi-receiver app
can never be triggered by a different receiver's hand-off.

| Event name | Object | Use it to |
|---|---|---|
| `lingoda_crosslogin.<receiver>.token_received` | `CrossLoginTokenReceivedEvent` | inspect claims; `setUser()` to provision a user the app has not seen |
| `lingoda_crosslogin.<receiver>.succeeded` | `CrossLoginSucceededEvent` | `setResponse()`: mint your session and redirect |
| `lingoda_crosslogin.<receiver>.failed` | `CrossLoginFailedEvent` | `setResponse()`: usually a redirect to your own login |

```php
#[AsEventListener(event: 'lingoda_crosslogin.my_receiver.succeeded')]
final readonly class MyCrossLoginListener
{
    public function __invoke(CrossLoginSucceededEvent $event): void
    {
        $response = new RedirectResponse($this->urlGenerator->generate('app_main'));
        foreach ($this->cookieFactory->create($event->user) as $cookie) {
            $response->headers->setCookie($cookie);
        }

        $event->setResponse($response);
    }
}
```

A `succeeded` listener that picks the landing page from a claim must accept only pages of its own app, for
example paths under one prefix. Otherwise the receiver becomes an open redirect.

If no listener sets a Response the controller redirects to `default_route`, and on failure it adds
the reason as a query parameter, for example `?crosslogin_error=invalid_token`. The codes are
`missing_token`, `invalid_token` and `unknown_user` (`CrossLoginError`). An exception message is
never put in the URL.

## Upgrading from 1.x

- **Sign-and-redirect is gone:** the route `@LingodaCrossLoginBundle/config/routes.php`, `SignAndRedirectController`,
  `TokenHandler::getSignedRedirectUrl()` and the Twig function `crosslogin_sign_and_redirect_url`. Remove the route
  import, build the target on the server and redirect to `TokenHandler::signUrl()`.
- **Every receiver needs `public_key`;** the `jwt_manager` option is gone. Set the sender's public key, and put
  `lingoda_cross_login.receiver.<name>.authenticator` on the receive route's firewall.
- **A firewall that used `BypassFailureJWTAuthenticator` or `jwt: ~` to accept another app's token** verifies with
  the app's own key pair. Move it to a receiver: it holds only the sender's public key, and it checks the token
  strictly.

## Dependencies
- [LexikJWTAuthenticationBundle](https://github.com/lexik/LexikJWTAuthenticationBundle) is used for JWT token generating.
