<?php

declare(strict_types=1);

namespace Aetherframe\Sdk;

use Closure;
use HashContext;
use InvalidArgumentException;
use JsonException;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use SensitiveParameter;
use UnexpectedValueException;

/**
 * Creates embeds through `POST /v1/embed`, signing each request with a fresh HS256 token.
 *
 * The constructor turns the secret key into a keyed HMAC context and keeps no copy of the key
 * itself, so no dump, export or serialization of the client can print it.
 */
final readonly class Client
{
    public const ENDPOINT = 'https://aetherframe.io/v1/embed';

    /** the largest response body the api sends */
    private const BODY_LIMIT = 65536;

    /** the api accepts tokens that live at most 300 seconds */
    private const TOKEN_LIFETIME_SECONDS = 180;

    private HashContext $signer;

    /**
     * @param Closure(string): ResponseInterface $send posts the bearer token it receives to ENDPOINT
     *     with an empty body and without following redirects
     *
     * @throws InvalidArgumentException when either key breaks its format
     */
    public function __construct(
        private string $publicKey,
        #[SensitiveParameter]
        string $secretKey,
        private Closure $send,
    ) {
        if (preg_match('/\A[0-9a-f]{64}\z/', $publicKey) !== 1) {
            throw new InvalidArgumentException('the public key must be 64 lowercase hexadecimal characters.');
        }
        if (preg_match('/\Aafsk_[0-9a-f]{64}\z/', $secretKey) !== 1) {
            throw new InvalidArgumentException(
                'the secret key must be afsk_ followed by 64 lowercase hexadecimal characters.',
            );
        }
        // the api keys the signature with the 64 hex characters after the prefix, read as text
        $this->signer = hash_init('sha256', HASH_HMAC, substr($secretKey, 5));
    }

    /**
     * A client that sends through a PSR-18 transport. Give the transport a connect timeout, a total
     * timeout of about 30 seconds and no redirects: the api fetches the provider while it creates
     * the embed.
     *
     * @throws InvalidArgumentException when either key breaks its format
     */
    public static function withHttpClient(
        string $publicKey,
        #[SensitiveParameter]
        string $secretKey,
        ClientInterface $http,
        RequestFactoryInterface $requests,
    ): self {
        $send = static function (#[SensitiveParameter] string $token) use ($http, $requests): ResponseInterface {
            $request = $requests->createRequest('POST', self::ENDPOINT)
                ->withHeader('Accept', 'application/json')
                ->withHeader('Authorization', 'Bearer ' . $token);

            return $http->sendRequest($request);
        };

        return new self($publicKey, $secretKey, $send);
    }

    /**
     * Creates the embed of a provider url, or finds the one the account already owns, and returns
     * its validated frame. Call it once in an authorized action and store the frame's `src`.
     *
     * @param ?string $theme a preset (`dark`, `light`, `ethereal`) or the two-character code of one
     *     of the account's themes
     * @param bool $lazy false requests eager loading
     * @param bool $manual true leaves mounting the frame to the page
     *
     * @throws InvalidArgumentException when the url or theme breaks the request contract, before
     *     any request is sent
     * @throws ApiException when the api refuses the request
     * @throws ClientExceptionInterface when a PSR-18 transport cannot complete the request
     * @throws UnexpectedValueException when a success response breaks the response contract
     * @throws RuntimeException when the response body cannot be read
     */
    public function createEmbed(string $url, ?string $theme = null, bool $lazy = true, bool $manual = false): Frame
    {
        if (!self::isRequestUrl($url)) {
            throw new InvalidArgumentException(
                'the url must be an http or https url of at most 2048 characters, without credentials, a fragment,'
                    . ' whitespace, quotes, angle brackets, backticks or backslashes.',
            );
        }
        if ($theme !== null && preg_match('/\A(?:' . Frame::THEME . ')\z/', $theme) !== 1) {
            throw new InvalidArgumentException(
                'the theme must be dark, light, ethereal or a two-character theme code.',
            );
        }
        $response = ($this->send)($this->token($url, $theme, $lazy, $manual));
        $status = $response->getStatusCode();
        if ($status < 200 || $status >= 300) {
            throw self::refusal($response);
        }

        return self::issuedFrame(self::readBody($response), $theme, $lazy, $manual);
    }

    /** @return array{endpoint: string} */
    public function __debugInfo(): array
    {
        return ['endpoint' => self::ENDPOINT];
    }

    /**
     * Whether the url meets the request contract: absolute http or https, at most 2048 characters,
     * with a host, without credentials or a fragment, and without whitespace, control characters,
     * quotes, angle brackets, backticks or backslashes, which url parsers silently rewrite or drop.
     */
    private static function isRequestUrl(string $url): bool
    {
        if (strlen($url) > 2048 || preg_match('~[\x00-\x20\x7f<>"\x27\x60\x5c]~', $url) === 1) {
            return false;
        }
        $parts = parse_url($url);
        if (filter_var($url, FILTER_VALIDATE_URL) === false || !is_array($parts)) {
            return false;
        }
        if (!in_array($parts['scheme'] ?? '', ['http', 'https'], true) || empty($parts['host'])) {
            return false;
        }

        return !isset($parts['user']) && !isset($parts['pass']) && !isset($parts['fragment']);
    }

    private function token(string $url, ?string $theme, bool $lazy, bool $manual): string
    {
        $now = time();
        $claims = [
            'iss' => 'aetherframe-sdk',
            'aud' => 'aetherframe:v1:embed',
            'publicKey' => $this->publicKey,
            'url' => $url,
            'iat' => $now,
            'exp' => $now + self::TOKEN_LIFETIME_SECONDS,
            'jti' => bin2hex(random_bytes(16)),
        ];
        // an omitted claim takes the api's default: no theme, lazy loading and automatic mounting
        if ($theme !== null) {
            $claims['theme'] = $theme;
        }
        if (!$lazy) {
            $claims['lazy'] = false;
        }
        if ($manual) {
            $claims['manual'] = true;
        }
        $input = self::base64Url('{"alg":"HS256","typ":"JWT"}') . '.'
            . self::base64Url(json_encode($claims, JSON_THROW_ON_ERROR));
        $signer = hash_copy($this->signer);
        hash_update($signer, $input);

        return $input . '.' . self::base64Url(hash_final($signer, true));
    }

    private static function base64Url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    /** The frame a success body issues, checked against its own dimensions and the requested theme. */
    private static function issuedFrame(string $body, ?string $theme, bool $lazy, bool $manual): Frame
    {
        try {
            $data = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $failure) {
            throw new UnexpectedValueException('the api answered a success without a json body.', 0, $failure);
        }
        if (!is_array($data) || !is_string($data['aetherframeUrl'] ?? null)) {
            throw new UnexpectedValueException('the api answered a success without a permalink.');
        }
        try {
            $frame = Frame::fromPermalink($data['aetherframeUrl'], $lazy, $manual);
        } catch (InvalidArgumentException $failure) {
            throw new UnexpectedValueException('the api answered a permalink outside the frame contract.', 0, $failure);
        }
        if ($frame->width !== ($data['width'] ?? null) || $frame->height !== ($data['height'] ?? null)) {
            throw new UnexpectedValueException('the response dimensions disagree with its permalink.');
        }
        if ($frame->theme !== $theme) {
            throw new UnexpectedValueException('the response permalink names a theme other than the requested one.');
        }

        return $frame;
    }

    /** The refusal as an exception. An unreadable body keeps the status, the delay and the failure. */
    private static function refusal(ResponseInterface $response): ApiException
    {
        $status = $response->getStatusCode();
        $retry = trim($response->getHeaderLine('Retry-After'));
        $retryAfterSeconds = preg_match('/\A[0-9]{1,6}\z/', $retry) === 1 ? (int) $retry : null;
        try {
            $body = json_decode(self::readBody($response), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException | RuntimeException $failure) {
            return new ApiException($status, $retryAfterSeconds, previous: $failure);
        }

        return new ApiException($status, $retryAfterSeconds, is_array($body) ? $body : []);
    }

    /**
     * The body as a string of at most BODY_LIMIT bytes, read in chunks and refused as soon as it
     * passes that bound. The stream is closed afterwards.
     *
     * @throws UnexpectedValueException when the body exceeds BODY_LIMIT
     * @throws RuntimeException when the stream fails or ends early
     */
    private static function readBody(ResponseInterface $response): string
    {
        $stream = $response->getBody();
        try {
            $body = '';
            while (true) {
                $chunk = $stream->read(min(8192, self::BODY_LIMIT + 1 - strlen($body)));
                // an empty read is the end of the body only when the stream reports its end
                if ($chunk === '') {
                    if ($stream->eof()) {
                        return $body;
                    }
                    throw new RuntimeException('the response stream ended before its body was complete.');
                }
                $body .= $chunk;
                if (strlen($body) > self::BODY_LIMIT) {
                    throw new UnexpectedValueException('the response body exceeds ' . self::BODY_LIMIT . ' bytes.');
                }
            }
        } finally {
            $stream->close();
        }
    }
}
