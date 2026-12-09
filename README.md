# Lingoda B2B Cross-Login Bundle
This bundle provides a way to cross-login between apps on B2B.

### Installation
```bash
composer require lingoda/b2b-crosslogin-bundle
```
Then add the bundle to your `config/bundles.php`, if it is not added automatically:
```php
return [
    // ...
    Lingoda\CrossLoginBundle\LingodaCrossLoginBundle::class => ['all' => true],
];
```

### Configuration
Add the following configuration to your `config/packages/lingoda_cross_login.yaml`:
```yaml
lingoda_cross_login:
    # This should match the value of lexik_jwt_authentication.query_parameter.name parameter,
    # if LexikJWTAuthenticationBundle built-in authenticator is used
    query_parameter_name: bearer
    issuer: 'https://your-issuer.com'
    # this overrides the value from LexikJWTAuthenticationBundle configuration, only for the cross-bundle JWT token,
    # and it will not affect other tokens generated via LexikJWTAuthenticationBundle
    token_ttl: 5 # in seconds; make it as short as possible, to minimize the risk of token theft; Maximum allowed value is 10, minimum is 1; Default and recommended value is 5
```
!!! For security reasons, the `audience` of a generated token on one app has to match the `issuer` of the other app,
and vice versa. Tokens that do not match this requirement will be rejected.
The `audience` is automatically generated from the `host` and `port` of the URL provided.

The following statements should be true, in order to have a successful cross-login:
- App A `issuer` ENV var = App B JWT token `audience` (`aud`)
- App B `issuer` ENV var = App A JWT token `audience` (`aud`)

### Configuration for LexikJWTAuthenticationBundle
Add the following configuration to your `config/packages/lexik_jwt_authentication.yaml`:
```yaml
lexik_jwt_authentication:
    secret_key: '%env(resolve:JWT_SECRET_KEY)%'
    public_key: '%env(resolve:JWT_PUBLIC_KEY)%'
    pass_phrase: '%env(JWT_PASSPHRASE)%'
    token_ttl: 3600
    token_extractors:
        # if LexikJWTAuthenticationBundle is not used for anything else, you can disable other extractors
#        authorization_header:
#            enabled: false
        query_parameter:
            enabled: true
            name: bearer
```

### Configuring the firewall
Then, add the following configuration to your `config/packages/security.yaml`:
```yaml
security:
    firewalls:
        your-firewall-name:
            # ...
            jwt: ~
```

### Sending: sign a URL that you build on the server
Build the target URL on the server and redirect to `TokenHandler::signUrl()`. The token's `aud` is the host of
that URL, so the target decides who may accept the token.

The `sign-and-redirect` route (`@LingodaCrossLoginBundle/config/routes.php`) is **deprecated since 1.5 and removed
in 2.0**. It signs a token for any URL from the request, which makes it an open redirect. Do not import it.

### Keys: a receiver holds only the sender's public key
- The sender signs with its own private key (`lexik_jwt_authentication.secret_key`).
- The receiver verifies with the sender's **public key only**, set on the receiver (`public_key`, see
  [Receiving a cross-login](#receiving-a-cross-login)). A private key never leaves the app that signs.
- The sender's key pair must be RSA (RS256), whatever algorithm the receiving app uses for its own tokens.
- Give each environment its own key pair. To rotate, put the new public key in `public_key` and keep the old one in
  `additional_public_keys` until the sender signs with the new pair. The additional keys are tried only when
  `public_key` is a valid key: a malformed `public_key` refuses every token.

### Usage in Twig
You can use the following Twig functions to generate JWT tokens and URLs:
```twig
# to generate a JWT token, use the following function:
{{ crosslogin_generate_token(url('a_route_name_here')) }}

# deprecated since 1.5, removed in 2.0 with the sign-and-redirect route:
{{ crosslogin_sign_and_redirect_url('https://example.com/?foo=bar#fragment') }}

# to generate a signed URL that you can use on an iFrame, use the following function:
{{ crosslogin_sign_url('https://example.com/?foo=bar#fragment') }}
```

### Use cases (before 1.5)
These make the receiving firewall verify with the app's **own** key pair, so the receiver must hold the sender's
key pair. Use a `public_key` receiver instead ([Receiving a cross-login](#receiving-a-cross-login)).

#### 1. Bypassing JWT token authentication failure
If you don't want the authentication to fail if the JWT token is invalid, expired, or not provided, you can add the `BypassFailureJWTAuthenticator` to your firewall's `custom_authenticators`:
```yaml
# config/packages/security.yaml
security:
    firewalls:
        your-firewall-name:
            # ...
            jwt:
                authenticator: Lingoda\CrossLoginBundle\Security\Authenticator\BypassFailureJWTAuthenticator
```
And register the authenticator in your `config/services.yaml`:
```yaml
services:
    # ...
    Lingoda\CrossLoginBundle\Security\Authenticator\BypassFailureJWTAuthenticator:
        parent: lexik_jwt_authentication.security.jwt_authenticator
```

#### 2. Stateful cross-login
If you want to make the cross-login stateful, add the `jwt` configuration to a stateful firewall, e.g.:
```yaml
# config/packages/security.yaml
security:
    firewalls:
        admin:
            # ...
            jwt: ~
            form_login: ~
            entry_point: form_login
            # ... do not add stateless: true to this firewall, as it will make the cross-login stateless
```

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

A `public_key` receiver refuses a token:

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

Receivers are named because one app can receive on behalf of several hosts. With `public_key`, the bundle
registers `lingoda_cross_login.receiver.<name>.authenticator` and `.jwt_manager` for the receiver.
`default::` keeps a missing variable from breaking the container: the receiver then refuses every token.

`jwt_manager` (before 1.5) still works: the receiver then verifies with that manager and none of the checks above
apply. Do not set both.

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
the ordering — in an app with a catch-all route, this **must** be registered before that catch-all.
The route is named `receive`, so `name_prefix` is required to keep several receivers distinct.
`Lingoda\CrossLoginBundle\Routing\CrossLoginRoutes::RECEIVE_PATH` holds the recommended full path,
for senders in other apps that cannot generate the route.

### 3. Give the route a firewall

```yaml
# config/packages/security.yaml — above your catch-all firewall, first match wins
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
# config/packages/security.yaml — access_control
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
| `lingoda_crosslogin.<receiver>.succeeded` | `CrossLoginSucceededEvent` | `setResponse()` — mint your session and redirect |
| `lingoda_crosslogin.<receiver>.failed` | `CrossLoginFailedEvent` | `setResponse()` — usually a redirect to your own login |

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
the reason as a query parameter — `?crosslogin_error=invalid_token`. The codes are
`missing_token`, `invalid_token` and `unknown_user` (`CrossLoginError`). An exception message is
never put in the URL.

### Dependencies
- [LexikJWTAuthenticationBundle](https://github.com/lexik/LexikJWTAuthenticationBundle) is used for JWT token generating.
