<?php

// SPDX-FileCopyrightText: 2026 Kai Ole Hartwig
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Koh\SyliusUcp\Tests\Mcp;

use Koh\SyliusAgentContracts\Context\AgentContextFactoryInterface;
use Koh\SyliusUcp\Catalog\AgeRestriction;
use Koh\SyliusUcp\Catalog\CatalogProductSource;
use Koh\SyliusUcp\Catalog\UcpProductMapper;
use Koh\SyliusUcp\Controller\CatalogLookupController;
use Koh\SyliusUcp\Controller\CatalogSearchController;
use Koh\SyliusUcp\Exception\UcpMcpError;
use Koh\SyliusUcp\Mcp\CatalogMcpTools;
use Koh\SyliusUcp\Negotiation\Negotiator;
use Koh\SyliusUcp\Tests\Support\Catalog;
use Koh\SyliusUcp\Tests\Support\Platform;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * The UCP catalog MCP binding (2026-08-25, shopping/catalog/mcp.md): tool
 * arguments `{meta: {"ucp-agent": {profile}}, catalog}`, the REST body as
 * `structuredContent`, business outcomes as results and transport failures as
 * JSON-RPC errors with the codes of the overview's error table.
 */
#[CoversClass(CatalogMcpTools::class)]
#[CoversClass(UcpMcpError::class)]
final class CatalogMcpToolsTest extends TestCase
{
    private const META = ['ucp-agent' => ['profile' => Platform::PROFILE_URL]];

    public function testTheThreeToolsOfTheBindingAreDefined(): void
    {
        $definitions = CatalogMcpTools::definitions();

        self::assertSame(['search_catalog', 'lookup_catalog', 'get_product'], array_column($definitions, 'name'));
        self::assertSame(
            ['dev.ucp.shopping.catalog.search', 'dev.ucp.shopping.catalog.lookup', 'dev.ucp.shopping.catalog.lookup'],
            array_column($definitions, 'capability'),
        );
        foreach ($definitions as $definition) {
            self::assertSame(['meta', 'catalog'], $definition['inputSchema']['required']);
            self::assertSame('object', $definition['inputSchema']['type']);
        }
    }

    public function testSearchReturnsTheUcpSearchResponse(): void
    {
        $result = $this->tools()->call('search_catalog', ['meta' => self::META, 'catalog' => ['query' => 'robusto']]);

        self::assertSame('success', $result['ucp']['status']);
        self::assertSame(['dev.ucp.shopping.catalog.search' => [['version' => '2026-08-25']]], $result['ucp']['capabilities']);
        self::assertSame('P-1', $result['products'][0]['id']);
        self::assertSame(['has_next_page' => false], $result['pagination']);
    }

    public function testLookupCorrelatesInputs(): void
    {
        $result = $this->tools()->call('lookup_catalog', ['meta' => self::META, 'catalog' => ['ids' => ['V-1']]]);

        self::assertSame([['id' => 'V-1', 'match' => 'exact']], $result['products'][0]['variants'][0]['inputs']);
    }

    public function testGetProductReturnsTheSingularProduct(): void
    {
        $result = $this->tools()->call('get_product', ['meta' => self::META, 'catalog' => ['id' => 'P-1']]);

        self::assertSame('P-1', $result['product']['id']);
    }

    /** Not found is a business outcome: a successful result with ucp.status error. */
    public function testAnUnknownProductIsAResultNotAnError(): void
    {
        $result = $this->tools()->call('get_product', ['meta' => self::META, 'catalog' => ['id' => 'nope']]);

        self::assertSame('error', $result['ucp']['status']);
        self::assertSame('not_found', $result['messages'][0]['code']);
    }

    /** capabilities_incompatible is HTTP 200 in REST and a result in MCP. */
    public function testAnIncompatibleProfileIsAResult(): void
    {
        $tools = $this->tools(Platform::negotiator(Platform::profile(['dev.ucp.shopping.permalink'])));

        $result = $tools->call('search_catalog', ['meta' => self::META, 'catalog' => ['query' => 'x']]);

        self::assertSame('capabilities_incompatible', $result['messages'][0]['code']);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function missingProfiles(): iterable
    {
        yield 'no meta' => [['catalog' => ['query' => 'x']]];
        yield 'no ucp-agent' => [['meta' => [], 'catalog' => ['query' => 'x']]];
        yield 'no profile' => [['meta' => ['ucp-agent' => []], 'catalog' => ['query' => 'x']]];
        yield 'profile not a string' => [['meta' => ['ucp-agent' => ['profile' => 5]], 'catalog' => ['query' => 'x']]];
        yield 'control characters' => [['meta' => ['ucp-agent' => ['profile' => "https://p.example/\n"]], 'catalog' => ['query' => 'x']]];
    }

    /** @param array<string, mixed> $arguments */
    #[DataProvider('missingProfiles')]
    public function testWithoutAProfileNegotiationFails(array $arguments): void
    {
        $error = $this->error(fn () => $this->tools()->call('search_catalog', $arguments));

        self::assertSame(-32001, $error->getCode());
        self::assertSame('invalid_profile_url', $error->data['code']);
    }

    public function testAnUnreachableProfileIs32001(): void
    {
        $tools = $this->tools(new Negotiator(Platform::fetcher(new MockHttpClient(new MockResponse('', ['http_code' => 500])))));

        $error = $this->error(fn () => $tools->call('search_catalog', ['meta' => self::META, 'catalog' => ['query' => 'x']]));

        self::assertSame(-32001, $error->getCode());
        self::assertSame('profile_unreachable', $error->data['code']);
    }

    public function testAnUnsupportedVersionIs32001(): void
    {
        $tools = $this->tools(Platform::negotiator(Platform::profile(version: '2026-04-08')));

        $error = $this->error(fn () => $tools->call('search_catalog', ['meta' => self::META, 'catalog' => ['query' => 'x']]));

        self::assertSame(-32001, $error->getCode());
        self::assertSame('version_unsupported', $error->data['code']);
    }

    public function testASpentDiscoveryBudgetIs32000WithRetryAfter(): void
    {
        $negotiator = new Negotiator(Platform::fetcher(new MockHttpClient([]), null, 1));
        $tools = $this->tools($negotiator);
        $this->error(fn () => $tools->call('search_catalog', ['meta' => ['ucp-agent' => ['profile' => 'https://one.example/p']], 'catalog' => ['query' => 'x']]));

        $error = $this->error(fn () => $tools->call('search_catalog', ['meta' => self::META, 'catalog' => ['query' => 'x']]));

        self::assertSame(-32000, $error->getCode());
        self::assertIsInt($error->data['retry_after']);
    }

    /** Input the handler refuses is invalid params (catalog MCP binding, conformance 5 and 8). */
    public function testInvalidInputIs32602(): void
    {
        $error = $this->error(fn () => $this->tools()->call('search_catalog', ['meta' => self::META, 'catalog' => ['query' => 5]]));

        self::assertSame(-32602, $error->getCode());
        self::assertSame('query must be a string.', $error->getMessage());
        self::assertSame('invalid_request', $error->data['messages'][0]['code']);
    }

    public function testATooLargeBatchIs32602(): void
    {
        $ids = array_map(static fn (int $i): string => 'P-'.$i, range(1, CatalogLookupController::MAX_IDS + 1));

        $error = $this->error(fn () => $this->tools()->call('lookup_catalog', ['meta' => self::META, 'catalog' => ['ids' => $ids]]));

        self::assertSame(-32602, $error->getCode());
        self::assertSame('request_too_large', $error->data['messages'][0]['code']);
    }

    /** @return iterable<string, array{mixed}> */
    public static function catalogsThatAreNotObjects(): iterable
    {
        yield 'missing' => [null];
        yield 'a list' => [['x']];
        yield 'a string' => ['robusto'];
    }

    #[DataProvider('catalogsThatAreNotObjects')]
    public function testACatalogThatIsNotAnObjectIs32602(mixed $catalog): void
    {
        $arguments = ['meta' => self::META];
        if (null !== $catalog) {
            $arguments['catalog'] = $catalog;
        }

        $error = $this->error(fn () => $this->tools()->call('search_catalog', $arguments));

        self::assertSame(-32602, $error->getCode());
    }

    public function testAnUnknownToolIs32602(): void
    {
        $error = $this->error(fn () => $this->tools()->call('create_checkout', ['meta' => self::META, 'catalog' => []]));

        self::assertSame(-32602, $error->getCode());
    }

    /** A profile URL with a quote cannot break out of the sf-string. */
    public function testAQuoteInTheProfileUrlIsEscaped(): void
    {
        $error = $this->error(fn () => $this->tools()->call('search_catalog', [
            'meta' => ['ucp-agent' => ['profile' => 'https://p.example/a", other="x']],
            'catalog' => ['query' => 'x'],
        ]));

        // Escaped, the whole value is one (unusable) URL, never a second member.
        self::assertSame(-32001, $error->getCode());
    }

    private function error(\Closure $call): UcpMcpError
    {
        try {
            $call();
        } catch (UcpMcpError $error) {
            return $error;
        }

        self::fail('Expected a UcpMcpError.');
    }

    private function tools(?Negotiator $negotiator = null): CatalogMcpTools
    {
        $channel = Catalog::channel();
        $catalogue = [
            Catalog::product($channel, 'P-1', [['code' => 'V-1'], ['code' => 'V-2', 'price' => 1290]]),
        ];
        $factory = self::createStub(AgentContextFactoryInterface::class);
        $factory->method('create')->willReturn(Catalog::context($channel));
        $source = self::createStub(CatalogProductSource::class);
        $source->method('search')->willReturn($catalogue);
        $source->method('findByIdentifiers')->willReturnCallback(static fn ($channel, array $ids): array => array_values(array_filter(
            $catalogue,
            static function ($product) use ($ids): bool {
                foreach ($product->getVariants() as $variant) {
                    if (\in_array($variant->getCode(), $ids, true)) {
                        return true;
                    }
                }

                return \in_array($product->getCode(), $ids, true);
            },
        )));
        $negotiator ??= Platform::negotiator();

        return new CatalogMcpTools(
            new CatalogSearchController($factory, $source, new UcpProductMapper(), $negotiator, new AgeRestriction()),
            new CatalogLookupController($factory, $source, new UcpProductMapper(), $negotiator, new AgeRestriction()),
        );
    }
}
