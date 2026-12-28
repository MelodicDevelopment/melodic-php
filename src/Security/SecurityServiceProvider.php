<?php

declare(strict_types=1);

namespace Melodic\Security;

use Melodic\Core\Configuration;
use Melodic\Data\DbContextInterface;
use Melodic\DI\Container;
use Melodic\DI\ServiceProvider;
use Melodic\Log\LoggerInterface;
use Melodic\Session\SessionInterface;

class SecurityServiceProvider extends ServiceProvider
{
    public function register(Container $container): void
    {
        $container->singleton(AuthConfig::class, function (Container $c) {
            /** @var Configuration $config */
            $config = $c->get(Configuration::class);

            return AuthConfig::fromArray($config->get('auth', []));
        });

        $container->singleton(SessionManager::class, function (Container $c) {
            /** @var Configuration $config */
            $config = $c->get(Configuration::class);

            return new SessionManager(
                cookieSecure: (bool) $config->get('session.cookieSecure', true),
                cookieSameSite: (string) $config->get('session.cookieSameSite', 'Lax'),
                cookiePath: (string) $config->get('session.cookiePath', '/'),
                cookieDomain: (string) $config->get('session.cookieDomain', ''),
            );
        });

        // Lets classes that depend on SessionInterface (CsrfToken,
        // CsrfMiddleware, application code) auto-wire with only this provider
        // registered. A SessionServiceProvider binding takes precedence.
        if (!$container->isBound(SessionInterface::class)) {
            $container->singleton(SessionInterface::class, fn(Container $c) => $c->get(SessionManager::class));
        }

        $container->singleton(AuthProviderRegistry::class, function (Container $c) {
            /** @var AuthConfig $authConfig */
            $authConfig = $c->get(AuthConfig::class);
            /** @var Configuration $config */
            $config = $c->get(Configuration::class);
            $registry = new AuthProviderRegistry();

            // Defaults to a private temp dir (created 0700 by OidcProvider); point
            // it at app-owned storage via config on shared hosting.
            $cacheDir = (string) $config->get('auth.oidcCacheDir', sys_get_temp_dir() . '/melodic_oidc_cache');
            $localAuthConfig = $authConfig->getLocalAuth();

            foreach ($authConfig->getProviders() as $name => $providerConfig) {
                $provider = match ($providerConfig->type) {
                    AuthProviderType::Oidc => new OidcAuthProvider($providerConfig, $cacheDir),
                    AuthProviderType::OAuth2 => new OAuth2AuthProvider(
                        $providerConfig,
                        $localAuthConfig ?? throw new SecurityException(
                            'OAuth2 providers require a "local" signing config in the auth section.'
                        ),
                        new ClaimMapper($providerConfig->claimMap),
                    ),
                    AuthProviderType::Local => new LocalAuthProvider(
                        $providerConfig,
                        $localAuthConfig ?? throw new SecurityException(
                            'Local provider requires a "local" signing config in the auth section.'
                        ),
                        $c->get(LocalAuthenticatorInterface::class),
                    ),
                };

                $registry->register($provider);
            }

            return $registry;
        });

        $container->singleton(JwtValidator::class, function (Container $c) {
            /** @var AuthConfig $authConfig */
            $authConfig = $c->get(AuthConfig::class);
            /** @var AuthProviderRegistry $registry */
            $registry = $c->get(AuthProviderRegistry::class);

            return new JwtValidator($registry, $authConfig->getLocalAuth());
        });

        $container->singleton(AuthLoginRendererInterface::class, function (Container $c) {
            return new AuthLoginRenderer(
                $c->get(AuthConfig::class),
                $c->get(AuthProviderRegistry::class),
            );
        });

        $container->singleton(AuthCallbackMiddleware::class, function (Container $c) {
            return new AuthCallbackMiddleware(
                $c->get(AuthConfig::class),
                $c->get(AuthProviderRegistry::class),
                $c->get(SessionManager::class),
                $c->get(AuthLoginRendererInterface::class),
                // Only when refresh tokens are in use — otherwise logout would
                // expire a cookie the application never set.
                $c->get(Configuration::class)->has('auth.refreshToken') || $c->isBound(RefreshTokenRepositoryInterface::class)
                    ? $c->get(RefreshTokenConfig::class)
                    : null,
                $c->isBound(LoggerInterface::class) ? $c->get(LoggerInterface::class) : null,
            );
        });

        $container->singleton(RefreshTokenConfig::class, function (Container $c) {
            /** @var Configuration $config */
            $config = $c->get(Configuration::class);

            return RefreshTokenConfig::fromArray($config->get('auth.refreshToken', []));
        });

        $container->singleton(RefreshTokenService::class, function (Container $c) {
            // With a DbContext bound, validateAndRotate() runs in a single
            // transaction (closes the token-reuse race).
            return new RefreshTokenService(
                $c->get(RefreshTokenRepositoryInterface::class),
                $c->get(RefreshTokenConfig::class),
                $c->isBound(DbContextInterface::class) ? $c->get(DbContextInterface::class) : null,
            );
        });

        $container->singleton(RefreshTokenMiddleware::class, function (Container $c) {
            return new RefreshTokenMiddleware(
                $c->get(RefreshTokenService::class),
                $c->get(RefreshTokenConfig::class),
                $c->isBound(LoggerInterface::class) ? $c->get(LoggerInterface::class) : null,
            );
        });

        $container->singleton(CsrfMiddleware::class, function (Container $c) {
            /** @var Configuration $config */
            $config = $c->get(Configuration::class);

            return new CsrfMiddleware(
                $c->get(SessionManager::class),
                (array) $config->get('csrf.exceptPaths', ['/api']),
            );
        });

        $container->singleton(ApiAuthenticationMiddleware::class, function (Container $c) {
            return new ApiAuthenticationMiddleware(
                $c->get(AuthConfig::class),
                $c->get(JwtValidator::class),
                $c->isBound(LoggerInterface::class) ? $c->get(LoggerInterface::class) : null,
            );
        });

        $container->singleton(WebAuthenticationMiddleware::class, function (Container $c) {
            return new WebAuthenticationMiddleware(
                $c->get(AuthConfig::class),
                $c->get(JwtValidator::class),
                $c->get(SessionManager::class),
            );
        });
    }
}
