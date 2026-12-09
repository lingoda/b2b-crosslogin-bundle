<?php

declare(strict_types = 1);

namespace Lingoda\CrossLoginBundle\Tests;

use Lexik\Bundle\JWTAuthenticationBundle\DependencyInjection\LexikJWTAuthenticationExtension;
use Lexik\Bundle\JWTAuthenticationBundle\Encoder\LcobucciJWTEncoder;
use Lexik\Bundle\JWTAuthenticationBundle\Exception\JWTDecodeFailureException;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWSProvider\LcobucciJWSProvider;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\KeyLoader\RawKeyLoader;
use Lingoda\CrossLoginBundle\LingodaCrossLoginBundle;
use Lingoda\CrossLoginBundle\Routing\CrossLoginRoutes;
use Lingoda\CrossLoginBundle\Security\Authenticator\ReceiverJWTAuthenticator;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\DependencyInjection\ParameterBag\EnvPlaceholderParameterBag;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\User\InMemoryUserProvider;
use Webmozart\Assert\Assert;

/**
 * Compiles the receiver services with the real lexik extension, the way a firewall uses them: the
 * `jwt` authenticator factory makes a child of the abstract authenticator and fills argument 3.
 */
final class PublicKeyReceiverContainerTest extends TestCase
{
    private const string MANAGER = 'lingoda_cross_login.receiver.first_app.jwt_manager';

    #[Test]
    public function theFirewallChildOfTheReceiverAuthenticatorCompilesAndVerifiesWithThePublicKey(): void
    {
        [$privateKey, $publicKey] = $this->keyPair();
        $container = $this->compile($publicKey);

        $authenticator = $container->get('app.cross_login_authenticator');
        self::assertInstanceOf(ReceiverJWTAuthenticator::class, $authenticator);

        $request = Request::create('/cross-login/receive', 'GET', ['bearer' => 'token']);
        $request->attributes->set(CrossLoginRoutes::RECEIVER_ATTRIBUTE, 'first_app');
        self::assertTrue($authenticator->supports($request));
        $request->attributes->set(CrossLoginRoutes::RECEIVER_ATTRIBUTE, 'second_app');
        self::assertFalse($authenticator->supports($request), 'the receiver name reaches the firewall child');

        $manager = $container->get(self::MANAGER);
        self::assertInstanceOf(JWTTokenManagerInterface::class, $manager);
        $payload = $manager->parse($this->sign($privateKey, ['aud' => 'receiver.host']));
        self::assertSame('admin@example.com', $payload['username']);
    }

    #[Test]
    public function theCompiledReceiverRefusesASessionStyleToken(): void
    {
        [$privateKey, $publicKey] = $this->keyPair();
        $manager = $this->compile($publicKey)->get(self::MANAGER);
        self::assertInstanceOf(JWTTokenManagerInterface::class, $manager);

        self::expectException(JWTDecodeFailureException::class);
        self::expectExceptionMessage('The token is not a short-lived cross-login token.');

        $manager->parse($this->sign($privateKey, ['aud' => 'receiver.host', 'exp' => time() + 3600]));
    }

    #[Test]
    public function theAppBootsWhenThePublicKeyVariableIsNotSet(): void
    {
        [$privateKey] = $this->keyPair();
        $manager = $this->dump($this->compile('%env(default::base64:LINGODA_CROSS_LOGIN_TEST_UNSET_KEY)%'))->get(self::MANAGER);
        self::assertInstanceOf(JWTTokenManagerInterface::class, $manager);

        try {
            $manager->parse($this->sign($privateKey, ['aud' => 'receiver.host']));
            self::fail('A receiver without a public key accepted a token.');
        } catch (JWTDecodeFailureException $exception) {
            self::assertSame('The cross-login receiver has no public key.', $exception->getPrevious()?->getMessage());
        }
    }

    private function compile(string $publicKey): ContainerBuilder
    {
        $container = new ContainerBuilder(new EnvPlaceholderParameterBag([
            'kernel.environment' => 'test',
            'kernel.build_dir' => sys_get_temp_dir(),
            'kernel.debug' => false,
            'kernel.project_dir' => sys_get_temp_dir(),
        ]));
        $container->setDefinition('event_dispatcher', new Definition(EventDispatcher::class));

        $lexik = new LexikJWTAuthenticationExtension();
        $container->registerExtension($lexik);
        // The app's own key pair is another one: the receiver must not use it.
        $container->loadFromExtension($lexik->getAlias(), ['public_key' => $this->keyPair()[1]]);

        $bundle = new LingodaCrossLoginBundle();
        $extension = $bundle->getContainerExtension();
        Assert::notNull($extension);
        $container->registerExtension($extension);
        $container->loadFromExtension($extension->getAlias(), [
            'issuer' => 'receiver.host',
            'receivers' => ['first_app' => ['default_route' => 'main', 'public_key' => $publicKey]],
        ]);

        $container->setDefinition('app.user_provider', new Definition(InMemoryUserProvider::class));
        // Extensions load inside compile(), so the firewall's child is added the way the security
        // bundle adds it: from a pass, after the extension registered the abstract parent.
        $container->addCompilerPass(new class(self::MANAGER) implements CompilerPassInterface {
            public function __construct(
                private readonly string $manager
            ) {
            }

            public function process(ContainerBuilder $container): void
            {
                $container
                    ->setDefinition(
                        'app.cross_login_authenticator',
                        new ChildDefinition('lingoda_cross_login.receiver.first_app.authenticator'),
                    )
                    ->replaceArgument(3, new Reference('app.user_provider'))
                    ->setPublic(true)
                ;
                $container->getDefinition($this->manager)->setPublic(true);
            }
        }, PassConfig::TYPE_BEFORE_OPTIMIZATION, 100);

        $container->compile();

        return $container;
    }

    /**
     * Env placeholders resolve at runtime in the dumped container, as in a real app.
     */
    private function dump(ContainerBuilder $container): ContainerInterface
    {
        $class = 'PublicKeyReceiverContainer' . bin2hex(random_bytes(4));
        $file = sys_get_temp_dir() . '/' . $class . '.php';
        file_put_contents($file, (new PhpDumper($container))->dump(['class' => $class]));
        require $file;
        unlink($file);

        $dumped = new $class();
        Assert::isInstanceOf($dumped, ContainerInterface::class);

        return $dumped;
    }

    /**
     * @param array<string, mixed> $claims
     */
    private function sign(string $privateKey, array $claims): string
    {
        $signer = new LcobucciJWTEncoder(new LcobucciJWSProvider(new RawKeyLoader($privateKey, null, null), 'RS256', null, 0));

        return $signer->encode($claims + [
            'username' => 'admin@example.com',
            'iat' => time(),
            'exp' => time() + 5,
        ]);
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function keyPair(): array
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => \OPENSSL_KEYTYPE_RSA]);
        Assert::notFalse($key);
        Assert::true(openssl_pkey_export($key, $private));
        Assert::string($private);
        $details = openssl_pkey_get_details($key);
        Assert::isArray($details);
        Assert::string($details['key']);

        return [$private, $details['key']];
    }
}
