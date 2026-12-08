<?php

// SPDX-FileCopyrightText: 2026 Kai Ole Hartwig
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Koh\SyliusUcp\Mcp;

use Koh\SyliusUcp\Controller\CatalogLookupController;
use Koh\SyliusUcp\Controller\CatalogSearchController;
use Koh\SyliusUcp\Exception\UcpMcpError;
use Koh\SyliusUcp\Negotiation\Negotiator;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * The catalog tools of the UCP MCP binding
 * (https://ucp.dev/2026-08-25/specification/shopping/catalog/mcp), without the
 * MCP server around them.
 *
 *   search_catalog   dev.ucp.shopping.catalog.search
 *   lookup_catalog   dev.ucp.shopping.catalog.lookup
 *   get_product      dev.ucp.shopping.catalog.lookup
 *
 * A call carries `{meta: {"ucp-agent": {profile}}, catalog: {…}}`; `catalog`
 * is exactly the REST request body and the result is exactly the REST
 * response body, returned as the tool's `structuredContent`. So the tools run
 * the REST handlers — same negotiation, bounds, mapping and messages — and only
 * the error mapping differs: business outcomes (`ucp.status: error`, e.g.
 * not_found, capabilities_incompatible) stay results, transport failures become
 * {@see UcpMcpError}.
 *
 * This package does not depend on an MCP SDK. The server that hosts these
 * tools registers them from {@see self::definitions()}, calls {@see self::call()}
 * and maps {@see UcpMcpError} to the JSON-RPC error object. Until such a server
 * exists the profile does not advertise an MCP transport
 * (`koh_sylius_ucp.mcp_endpoint`).
 */
final class CatalogMcpTools
{
    public const SEARCH = 'search_catalog';

    public const LOOKUP = 'lookup_catalog';

    public const GET_PRODUCT = 'get_product';

    private const SCHEMA_BASE = 'https://ucp.dev/2026-08-25/schemas/shopping/';

    public function __construct(
        private readonly CatalogSearchController $search,
        private readonly CatalogLookupController $lookup,
    ) {
    }

    /**
     * Name, description, capability and input schema of each tool, for the
     * hosting server's tools/list.
     *
     * The `catalog` schema is referenced, not inlined: it is the UCP request
     * schema of the operation, and the handler validates it the same way the
     * REST binding does.
     *
     * @return list<array{name: string, capability: string, description: string, inputSchema: array<string, mixed>}>
     */
    public static function definitions(): array
    {
        return [
            [
                'name' => self::SEARCH,
                'capability' => CatalogSearchController::CAPABILITY,
                'description' => 'UCP catalog search: products matching a free-text query and/or filters (categories, price), cursor-paginated.',
                'inputSchema' => self::inputSchema('catalog_search.json#/$defs/search_request'),
            ],
            [
                'name' => self::LOOKUP,
                'capability' => CatalogLookupController::CAPABILITY,
                'description' => 'UCP catalog lookup: products and variants for a batch of product or variant ids; every variant says which input id it answers.',
                'inputSchema' => self::inputSchema('catalog_lookup.json#/$defs/lookup_request'),
            ],
            [
                'name' => self::GET_PRODUCT,
                'capability' => CatalogLookupController::CAPABILITY,
                'description' => 'UCP get product: full detail of one product or variant, with option selection and availability per option value.',
                'inputSchema' => self::inputSchema('catalog_lookup.json#/$defs/get_product_request'),
            ],
        ];
    }

    /**
     * Runs one tool.
     *
     * @param array<array-key, mixed> $arguments the tool call's `arguments`
     *
     * @return array<string, mixed> the UCP response, as `structuredContent`
     *
     * @throws UcpMcpError for transport failures: the JSON-RPC error to send
     */
    public function call(string $tool, array $arguments): array
    {
        $profile = $this->profile($arguments['meta'] ?? null);

        $catalog = $arguments['catalog'] ?? null;
        if (!\is_array($catalog) || ([] !== $catalog && array_is_list($catalog))) {
            throw new UcpMcpError(UcpMcpError::INVALID_PARAMS, 'catalog must be an object.', ['path' => '$.catalog']);
        }

        $request = Request::create(
            '/',
            'POST',
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_'.strtoupper(str_replace('-', '_', Negotiator::HEADER)) => 'profile="'.$profile.'"',
            ],
            content: json_encode((object) $catalog, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_PRESERVE_ZERO_FRACTION),
        );

        $response = match ($tool) {
            self::SEARCH => ($this->search)($request),
            self::LOOKUP => $this->lookup->lookup($request),
            self::GET_PRODUCT => $this->lookup->product($request),
            default => throw new UcpMcpError(UcpMcpError::INVALID_PARAMS, \sprintf('Unknown UCP catalog tool %s.', $tool)),
        };

        return $this->result($response);
    }

    /**
     * `meta["ucp-agent"].profile`, as the sf-string the REST handlers read
     * from `UCP-Agent`. Characters an sf-string cannot carry make the URL
     * unusable, which is what invalid_profile_url says.
     */
    private function profile(mixed $meta): string
    {
        $agent = \is_array($meta) ? ($meta['ucp-agent'] ?? null) : null;
        $profile = \is_array($agent) ? ($agent['profile'] ?? null) : null;
        if (!\is_string($profile) || '' === $profile || 1 !== preg_match('/^[\x20-\x7E]{1,2048}\z/', $profile)) {
            throw new UcpMcpError(
                UcpMcpError::NEGOTIATION_FAILED,
                'meta["ucp-agent"].profile with the platform profile URL is required.',
                ['code' => 'invalid_profile_url'],
            );
        }

        return addcslashes($profile, '"\\');
    }

    /**
     * @return array<string, mixed>
     *
     * @throws UcpMcpError
     */
    private function result(JsonResponse $response): array
    {
        $status = $response->getStatusCode();
        try {
            $body = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $body = null;
        }
        if (!\is_array($body)) {
            throw new UcpMcpError(UcpMcpError::INTERNAL_ERROR, 'The catalog operation returned no JSON object.');
        }

        // Business outcomes, `ucp.status: error` included, are results.
        if (200 === $status) {
            /** @var array<string, mixed> $body */
            return $body;
        }

        // Flat `{code, content, continue_url}`: negotiation and discovery.
        $code = \is_string($body['code'] ?? null) ? $body['code'] : null;
        $content = \is_string($body['content'] ?? null) ? $body['content'] : 'The UCP request failed.';
        if (503 === $status) {
            $data = ['code' => $code ?? 'unavailable'];
            $retryAfter = $response->headers->get('Retry-After');
            if (null !== $retryAfter && ctype_digit($retryAfter)) {
                $data['retry_after'] = (int) $retryAfter;
            }

            throw new UcpMcpError(UcpMcpError::UNAVAILABLE, $content, $data);
        }
        if (null !== $code) {
            throw new UcpMcpError(UcpMcpError::NEGOTIATION_FAILED, $content, $body);
        }

        // A UCP error response at 400: input the handler refused
        // (invalid_request, request_too_large → -32602 per the lookup spec).
        if (400 === $status && \is_array($body['messages'] ?? null)) {
            $message = $body['messages'][0] ?? null;
            $text = \is_array($message) && \is_string($message['content'] ?? null) ? $message['content'] : 'Invalid params.';

            throw new UcpMcpError(UcpMcpError::INVALID_PARAMS, $text, $body);
        }

        throw new UcpMcpError(UcpMcpError::INTERNAL_ERROR, $content);
    }

    /** @return array<string, mixed> */
    private static function inputSchema(string $catalogSchema): array
    {
        return [
            'type' => 'object',
            'required' => ['meta', 'catalog'],
            'properties' => [
                'meta' => [
                    'type' => 'object',
                    'required' => ['ucp-agent'],
                    'properties' => [
                        'ucp-agent' => [
                            'type' => 'object',
                            'required' => ['profile'],
                            'properties' => [
                                'profile' => ['type' => 'string', 'format' => 'uri', 'description' => 'URL of the platform profile, as in the UCP-Agent header of the REST binding.'],
                            ],
                        ],
                    ],
                ],
                'catalog' => [
                    'type' => 'object',
                    'description' => 'The UCP request: '.self::SCHEMA_BASE.$catalogSchema,
                ],
            ],
        ];
    }
}
