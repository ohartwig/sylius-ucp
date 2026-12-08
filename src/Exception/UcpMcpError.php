<?php

// SPDX-FileCopyrightText: 2026 Kai Ole Hartwig
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Koh\SyliusUcp\Exception;

/**
 * A UCP catalog tool call that ends in a JSON-RPC error rather than a result
 * (catalog MCP binding, "Transport Errors"; overview, "Error Codes"):
 *
 *   -32001  negotiation failed (invalid_profile_url, profile_unreachable,
 *           profile_malformed, version_unsupported)
 *   -32602  invalid params (input that fails the schema, batch too large)
 *   -32000  temporarily unavailable; `data.retry_after` in seconds
 *   -32603  anything else
 *
 * The MCP server that hosts the tools turns this into the JSON-RPC `error`
 * object: `code`, `message`, `data`.
 */
final class UcpMcpError extends \RuntimeException
{
    public const NEGOTIATION_FAILED = -32001;

    public const INVALID_PARAMS = -32602;

    public const UNAVAILABLE = -32000;

    public const INTERNAL_ERROR = -32603;

    /** @param array<string, mixed> $data */
    public function __construct(int $code, string $message, public readonly array $data = [])
    {
        parent::__construct($message, $code);
    }
}
