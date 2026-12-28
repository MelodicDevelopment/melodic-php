<?php

declare(strict_types=1);

namespace Melodic\Security;

use Firebase\JWT\JWT;
use Firebase\JWT\Key;

class JwtValidator
{
    public function __construct(
        private readonly AuthProviderRegistry $registry,
        private readonly ?LocalAuthConfig $localAuthConfig = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function validate(string $token): array
    {
        $issuer = self::peekIssuer($token);

        if ($this->localAuthConfig !== null && $issuer === $this->localAuthConfig->issuer) {
            return $this->validateLocal($token);
        }

        return $this->validateExternal($token);
    }

    /** @return array<string, mixed> */
    private function validateLocal(string $token): array
    {
        try {
            $key = new Key($this->localAuthConfig->signingKey, $this->localAuthConfig->algorithm);
            $claims = (array) JWT::decode($token, $key);
        } catch (\Throwable $e) {
            // Throwable: a crafted header ("alg": []) raises a TypeError.
            throw new SecurityException('Invalid token: ' . $e->getMessage(), 0, $e);
        }

        // Require an expiry. firebase/php-jwt only rejects expired tokens when
        // `exp` is present, so a token that omits it would otherwise never expire.
        if (!isset($claims['exp'])) {
            throw new SecurityException('Token is missing the required exp claim.');
        }

        $tokenAudience = $claims['aud'] ?? null;

        if (is_array($tokenAudience)) {
            if (!in_array($this->localAuthConfig->audience, $tokenAudience, true)) {
                throw new SecurityException('Invalid token audience.');
            }
        } elseif ($tokenAudience !== $this->localAuthConfig->audience) {
            throw new SecurityException('Invalid token audience.');
        }

        return $claims;
    }

    /** @return array<string, mixed> */
    private function validateExternal(string $token): array
    {
        $oidcProviders = $this->registry->getByType(AuthProviderType::Oidc);
        $lastException = null;

        foreach ($oidcProviders as $provider) {
            if (!$provider instanceof OidcAuthProvider) {
                continue;
            }

            try {
                return $provider->validateToken($token);
            } catch (SecurityException $e) {
                $lastException = $e;
            }
        }

        throw $lastException ?? new SecurityException('No OIDC provider could validate the token.');
    }

    /**
     * The unverified `iss` claim — only for choosing a validator.
     *
     * @internal
     */
    public static function peekIssuer(string $token): ?string
    {
        $parts = explode('.', $token);

        if (count($parts) !== 3) {
            return null;
        }

        $payload = base64_decode(strtr($parts[1], '-_', '+/'), true);

        if ($payload === false) {
            return null;
        }

        $decoded = json_decode($payload, true);

        if (!is_array($decoded)) {
            return null;
        }

        $issuer = $decoded['iss'] ?? null;

        return is_string($issuer) ? $issuer : null;
    }
}
