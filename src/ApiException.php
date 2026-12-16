<?php

declare(strict_types=1);

namespace Aetherframe\Sdk;

use RuntimeException;
use Throwable;

/**
 * A refusal from `POST /v1/embed`. It carries the http status, the machine-readable `code` the api
 * answered as `reason`, the refusal's other documented fields as `details`, such as `resetTime` or
 * `requiredFeature`, and the `Retry-After` delay in whole seconds when the api sent one. A refusal
 * whose body could not be read keeps that failure as its previous exception.
 */
final class ApiException extends RuntimeException
{
    /** a refusal's fields beside these become its details */
    private const BODY_FIELDS = ['error', 'message', 'code'];

    private const DETAIL_LIMIT = 16;

    public readonly ?string $reason;

    /** @var array<string, string|int|float|bool> */
    public readonly array $details;

    /** @param array<mixed> $body the refusal's decoded json body, empty when it could not be read */
    public function __construct(
        public readonly int $status,
        public readonly ?int $retryAfterSeconds,
        array $body = [],
        ?Throwable $previous = null,
    ) {
        $this->reason = self::reasonOf($body);
        $this->details = self::detailsOf($body);
        parent::__construct(self::describe($status, $this->reason), $status, $previous);
    }

    /** @param array<mixed> $body */
    private static function reasonOf(array $body): ?string
    {
        $code = $body['code'] ?? null;
        if (is_string($code) && preg_match('/\A[0-9A-Za-z._:-]{1,128}\z/', $code) === 1) {
            return $code;
        }

        return null;
    }

    /**
     * The body's other fields that are safe to keep: at most 16, each named by a plain identifier
     * and holding a number, a boolean or a single-line string of 1 to 256 characters.
     *
     * @param array<mixed> $body
     * @return array<string, string|int|float|bool>
     */
    private static function detailsOf(array $body): array
    {
        $details = [];
        foreach ($body as $key => $value) {
            if (count($details) === self::DETAIL_LIMIT) {
                break;
            }
            if (is_string($key) && self::isDetail($key, $value)) {
                $details[$key] = $value;
            }
        }

        return $details;
    }

    /** @phpstan-assert-if-true string|int|float|bool $value */
    private static function isDetail(string $key, mixed $value): bool
    {
        if (in_array($key, self::BODY_FIELDS, true) || preg_match('/\A[A-Za-z][0-9A-Za-z_]{0,63}\z/', $key) !== 1) {
            return false;
        }
        if (is_string($value)) {
            // no control, line separator or bidirectional formatting character can reach a log
            $unsafe = '\x{0}-\x{1f}\x{7f}-\x{9f}\x{2028}-\x{202e}\x{2066}-\x{2069}';

            return preg_match('/\A[^' . $unsafe . ']{1,256}\z/u', $value) === 1;
        }

        return is_int($value) || is_bool($value) || (is_float($value) && is_finite($value));
    }

    private static function describe(int $status, ?string $reason): string
    {
        if ($reason === null) {
            return 'aetherframe refused the embed request with status ' . $status . '.';
        }

        return 'aetherframe refused the embed request with status ' . $status . ' and code ' . $reason . '.';
    }
}
