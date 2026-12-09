<?php

declare(strict_types = 1);

namespace Lingoda\CrossLoginBundle;

use Lexik\Bundle\JWTAuthenticationBundle\Encoder\LcobucciJWTEncoder;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWSProvider\LcobucciJWSProvider;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTManager;
use Lexik\Bundle\JWTAuthenticationBundle\TokenExtractor\QueryParameterTokenExtractor;
use Lingoda\CrossLoginBundle\JWT\ReceiverKeyLoader;
use Lingoda\CrossLoginBundle\JWT\ReceiverTokenEncoder;
use Lingoda\CrossLoginBundle\Security\Authenticator\ReceiverJWTAuthenticator;
use Lingoda\CrossLoginBundle\Web\Receivers;
use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\ServiceLocatorTagPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Parameter;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;
use Webmozart\Assert\Assert;

class LingodaCrossLoginBundle extends AbstractBundle
{
    private const string DEFAULT_JWT_MANAGER = 'lexik_jwt_authentication.jwt_manager';

    /**
     * Leeway, in seconds, between the clocks of the sender and the receiver.
     */
    private const int RECEIVER_CLOCK_SKEW = 5;

    /**
     * The algorithm of every sender's key pair. It is fixed here because the receiving app's own lexik
     * setting may differ: an HS256 app would otherwise look for a shared secret it does not have.
     */
    private const string RECEIVER_SIGNATURE_ALGORITHM = 'RS256';

    public function configure(DefinitionConfigurator $definition): void
    {
        $rootNode = $definition->rootNode();
        Assert::isInstanceOf($rootNode, ArrayNodeDefinition::class);
        $rootNode
            ->children()
                ->scalarNode('query_parameter_name')
                    ->defaultValue('bearer')
                ->end() // token_param_name
                ->scalarNode('issuer')
                    ->isRequired()
                ->end() // issuer
                ->integerNode('token_ttl')
                    ->defaultValue(5)
                    ->min(1)->max(10)
                ->end() // token_ttl
                ->arrayNode('audiences')
                    ->scalarPrototype()->end()
                    ->defaultValue([])
                ->end() // audiences — extra hosts this app answers to (multi-host apps)
                ->arrayNode('receivers')
                    ->useAttributeAsKey('name')
                    ->arrayPrototype()
                        ->children()
                            ->scalarNode('default_route')
                                ->isRequired()
                            ->end() // default_route
                            ->scalarNode('error_query_parameter')
                                ->defaultValue('crosslogin_error')
                            ->end() // error_query_parameter
                            ->scalarNode('jwt_manager')
                                ->defaultValue(self::DEFAULT_JWT_MANAGER)
                            ->end() // jwt_manager
                            ->scalarNode('public_key')
                                ->defaultNull()
                            ->end() // public_key: the sender's public key; the bundle builds the receiver's services
                            ->arrayNode('additional_public_keys')
                                ->scalarPrototype()->end()
                                ->defaultValue([])
                            ->end() // additional_public_keys: e.g. the previous key during a rotation
                            ->scalarNode('trusted_issuer')
                                ->defaultNull()
                            ->end() // trusted_issuer: the sender's host; when set, `iss` must equal it
                        ->end()
                        ->validate()
                            ->ifTrue(static fn (array $receiver): bool => null !== $receiver['public_key']
                                && self::DEFAULT_JWT_MANAGER !== $receiver['jwt_manager'])
                            ->thenInvalid('Set either "public_key" or "jwt_manager" on a receiver, not both: %s')
                        ->end()
                    ->end()
                    ->defaultValue([])
                ->end() // receivers — landing endpoints; empty means this app only sends
            ->end()
        ;
    }

    /**
     * @param array<string|int, mixed> $config
     */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $container->import('../config/services.php');
        $container->import('../config/controllers.php');
        $container->import('../config/twig.php');
        $container->import('../config/receive.php');

        $this->bindParameters($builder, $this->extensionAlias, $config);

        $audiences = $config['audiences'] ?? [];
        Assert::isArray($audiences);
        // bindParameters skips empty arrays, so set the audiences list explicitly to
        // keep the parameter always defined (the listener service injects it).
        $builder->setParameter($this->extensionAlias . '.audiences', $audiences);

        $receivers = $config['receivers'] ?? [];
        Assert::isMap($receivers);
        // Same reason as audiences: an empty map would otherwise define no parameter at all.
        $builder->setParameter($this->extensionAlias . '.receivers', $receivers);

        $issuer = $config['issuer'] ?? null;
        Assert::string($issuer);
        $this->registerReceivers($builder, $receivers, [] !== $audiences ? array_values($audiences) : [$issuer]);
    }

    /**
     * The JWT manager is per-receiver — an app may verify cross-login tokens with a different
     * key than it signs its own with — so the managers go in a locator keyed by receiver name
     * and are only instantiated for the receiver actually being served.
     *
     * @param array<string, mixed> $receivers
     * @param list<mixed> $acceptedAudiences
     */
    private function registerReceivers(ContainerBuilder $builder, array $receivers, array $acceptedAudiences): void
    {
        $jwtManagers = [];
        foreach ($receivers as $name => $receiver) {
            Assert::isArray($receiver);
            Assert::string($name);
            $jwtManager = null !== ($receiver['public_key'] ?? null)
                ? $this->registerPublicKeyReceiver($builder, $name, $receiver, $acceptedAudiences)
                : $receiver['jwt_manager'] ?? self::DEFAULT_JWT_MANAGER;
            Assert::stringNotEmpty($jwtManager);
            $jwtManagers[$name] = new Reference($jwtManager);
        }

        $builder
            ->setDefinition(Receivers::class, new Definition(Receivers::class))
            ->setArguments([
                new Parameter($this->extensionAlias . '.receivers'),
                ServiceLocatorTagPass::register($builder, $jwtManagers),
            ])
        ;
    }

    /**
     * Registers the services of a receiver that verifies with the sender's public key, and returns
     * the id of its JWT manager.
     *
     * The receiver never holds a signing key, so trusting a sender no longer means copying the
     * sender's key pair. `<prefix>.authenticator` is abstract: the firewall's `jwt` factory makes
     * a child of it and fills in the user provider (argument 3).
     *
     * @param array<array-key, mixed> $receiver
     * @param list<mixed> $acceptedAudiences
     */
    private function registerPublicKeyReceiver(
        ContainerBuilder $builder,
        string $name,
        array $receiver,
        array $acceptedAudiences,
    ): string {
        $prefix = \sprintf('%s.receiver.%s', $this->extensionAlias, $name);

        $builder->setDefinition($prefix . '.key_loader', new Definition(ReceiverKeyLoader::class, [
            $receiver['public_key'],
            $receiver['additional_public_keys'] ?? [],
        ]));

        $builder->setDefinition($prefix . '.jws_provider', new Definition(LcobucciJWSProvider::class, [
            new Reference($prefix . '.key_loader'),
            self::RECEIVER_SIGNATURE_ALGORITHM,
            null,
            self::RECEIVER_CLOCK_SKEW,
            false,
        ]));

        $builder->setDefinition($prefix . '.jwt_encoder', new Definition(ReceiverTokenEncoder::class, [
            new Definition(LcobucciJWTEncoder::class, [new Reference($prefix . '.jws_provider')]),
            $acceptedAudiences,
            $receiver['trusted_issuer'] ?? null,
            null !== ($receiver['trusted_issuer'] ?? null),
        ]));

        $builder->setDefinition($prefix . '.jwt_manager', new Definition(JWTManager::class, [
            new Reference($prefix . '.jwt_encoder'),
            new Reference('event_dispatcher'),
            '%lexik_jwt_authentication.user_id_claim%',
        ]));

        $builder
            ->setDefinition(
                $prefix . '.authenticator',
                new ChildDefinition('lexik_jwt_authentication.security.jwt_authenticator'),
            )
            ->setClass(ReceiverJWTAuthenticator::class)
            ->setArgument('$receiver', $name)
            ->replaceArgument(0, new Reference($prefix . '.jwt_manager'))
            ->replaceArgument(2, new Definition(QueryParameterTokenExtractor::class, [
                new Parameter($this->extensionAlias . '.query_parameter_name'),
            ]))
            ->setAbstract(true)
        ;

        return $prefix . '.jwt_manager';
    }

    /**
     * Binds the params from config.
     *
     * Recurses into associative arrays, so a nested config key becomes a dotted parameter name.
     * A list is stored whole, which is also why an empty array stores nothing at all — `$config[0]`
     * is unset either way, so it recurses over zero elements. Callers that need a parameter to
     * exist unconditionally must set it themselves; `audiences` and `receivers` both do.
     */
    public function bindParameters(ContainerBuilder $container, string $alias, mixed $config): void
    {
        if (\is_array($config)) {
            if (empty($config[0])) {
                foreach ($config as $key => $value) {
                    $this->bindParameters($container, $alias . '.' . $key, $value);
                }

                return;
            }

            $container->setParameter($alias, $config);

            return;
        }

        Assert::nullOrScalar($config);
        $container->setParameter($alias, $config);
    }
}
