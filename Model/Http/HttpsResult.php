<?php
declare(strict_types=1);

namespace KramKit\StoreHealth\Model\Http;

final class HttpsResult
{
    public const RESPONSE = 'response';
    public const RESTRICTED = 'restricted';
    public const UNAVAILABLE = 'unavailable';
    public const NO_RESPONSE = 'no_response';
    public const TLS_ERROR = 'tls_error';

    public function __construct(
        public readonly string $outcome,
        public readonly ?int $statusCode = null,
        public readonly ?float $responseMs = null,
        public readonly ?int $certificateExpiresAt = null
    ) {
    }
}
