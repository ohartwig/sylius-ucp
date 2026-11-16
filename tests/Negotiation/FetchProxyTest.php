<?php

// SPDX-FileCopyrightText: 2026 Kai Ole Hartwig
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Koh\SyliusUcp\Tests\Negotiation;

use Koh\SyliusUcp\Negotiation\FetchProxy;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(FetchProxy::class)]
final class FetchProxyTest extends TestCase
{
    /** @var array<string, string|false> */
    private array $saved = [];

    protected function setUp(): void
    {
        foreach (['KOH_UCP_PROXY', 'HTTPS_PROXY', 'https_proxy'] as $name) {
            $this->saved[$name] = getenv($name);
            $this->set($name, null);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->saved as $name => $value) {
            $this->set($name, false === $value ? null : $value);
        }
    }

    public function testWithoutAnySettingTheFetchIsDirect(): void
    {
        self::assertNull(FetchProxy::fromEnvironment());
    }

    public function testTheEnvironmentsProxyIsUsed(): void
    {
        $this->set('HTTPS_PROXY', 'http://egress-proxy:3128');

        self::assertSame('http://egress-proxy:3128', FetchProxy::fromEnvironment());
    }

    public function testTheOwnSettingComesFirst(): void
    {
        $this->set('HTTPS_PROXY', 'http://egress-proxy:3128');
        $this->set('KOH_UCP_PROXY', ' http://egress-proxy:3129 ');

        self::assertSame('http://egress-proxy:3129', FetchProxy::fromEnvironment());
    }

    public function testAnEmptyOwnSettingFallsBackToTheEnvironments(): void
    {
        $this->set('HTTPS_PROXY', 'http://egress-proxy:3128');
        $this->set('KOH_UCP_PROXY', '');

        self::assertSame('http://egress-proxy:3128', FetchProxy::fromEnvironment());
    }

    /** @return iterable<string, array{string}> */
    public static function unusable(): iterable
    {
        yield 'no scheme' => ['egress-proxy:3129'];
        yield 'socks' => ['socks5://egress-proxy:1080'];
        yield 'no host' => ['http://'];
    }

    #[DataProvider('unusable')]
    public function testAnUnusableSettingIsRefused(string $value): void
    {
        $this->expectException(\InvalidArgumentException::class);

        FetchProxy::from($value);
    }

    private function set(string $name, ?string $value): void
    {
        unset($_SERVER[$name], $_ENV[$name]);
        putenv(null === $value ? $name : $name.'='.$value);
    }
}
