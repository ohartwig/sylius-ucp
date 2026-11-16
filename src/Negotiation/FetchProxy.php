<?php

// SPDX-FileCopyrightText: 2026 Kai Ole Hartwig
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Koh\SyliusUcp\Negotiation;

/**
 * Which proxy, if any, the platform profile fetch goes through.
 *
 * KOH_UCP_PROXY if set, else HTTPS_PROXY. The own setting exists because an
 * egress proxy that admits only listed hosts cannot admit a platform's
 * domain, which is whatever the caller names: such a setup gives this fetch a
 * port of its own. Where neither is set the fetch connects directly.
 */
final class FetchProxy
{
    public const OWN_SETTING = 'KOH_UCP_PROXY';

    public static function fromEnvironment(): ?string
    {
        return self::from(self::env(self::OWN_SETTING), self::OWN_SETTING)
            ?? self::from(self::env('HTTPS_PROXY') ?? self::env('https_proxy'), 'HTTPS_PROXY');
    }

    /**
     * Reads a proxy setting: an http:// or https:// URL. Unset or empty means
     * none. Anything else is refused, so a typo cannot silently send the
     * fetch direct or somewhere else.
     */
    public static function from(mixed $value, string $name = self::OWN_SETTING): ?string
    {
        if (!\is_string($value) || '' === trim($value)) {
            return null;
        }
        $value = trim($value);
        $scheme = parse_url($value, \PHP_URL_SCHEME);
        $host = parse_url($value, \PHP_URL_HOST);
        if (!\in_array($scheme, ['http', 'https'], true) || !\is_string($host) || '' === $host) {
            throw new \InvalidArgumentException($name.' must be an http:// or https:// URL.');
        }

        return $value;
    }

    private static function env(string $name): ?string
    {
        $value = $_SERVER[$name] ?? $_ENV[$name] ?? getenv($name);

        return \is_string($value) ? $value : null;
    }
}
