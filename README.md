<p>
  <a href="https://aetherframe.io">
    <picture>
      <source media="(prefers-color-scheme: dark)" srcset="https://docs.aetherframe.io/brand/lockup-dark.svg" />
      <img src="https://docs.aetherframe.io/brand/lockup-light.svg" alt="aetherframe" width="194" height="36" />
    </picture>
  </a>
</p>

# aetherframe/php

`aetherframe/php` creates aetherframe embeds from php. it signs each `POST /v1/embed` request with your api key, sends it through any PSR-18 http client and returns the validated permalink to store and render. the [laravel adapter](https://docs.aetherframe.io/sdks/laravel/) adds a container binding and a blade component on top of it.

## requirements

- php 8.2 or later.
- a PSR-18 http client and a PSR-17 request factory. guzzle 7 provides both.
- a `live` api key from the aetherframe dashboard, on a plan that includes `apiAccess`. rendering a stored permalink needs no key.

## install the package

composer installs the package from packagist:

```sh
composer require aetherframe/php guzzlehttp/guzzle
```

## create an embed

```php
<?php

use Aetherframe\Sdk\Client;
use GuzzleHttp\Client as Guzzle;
use GuzzleHttp\Psr7\HttpFactory;

require __DIR__ . '/vendor/autoload.php';

$client = Client::withHttpClient(
    getenv('AETHERFRAME_PUBLIC_KEY'),
    getenv('AETHERFRAME_SECRET_KEY'),
    new Guzzle(['connect_timeout' => 3, 'timeout' => 30, 'allow_redirects' => false]),
    new HttpFactory(),
);

$frame = $client->createEmbed('https://www.youtube.com/watch?v=dQw4w9WgXcQ', theme: 'light');

echo $frame->src, PHP_EOL; // https://aef.to/Ab3xY9+A1b2?w=640&h=360&t=light
```

create the client once and inject it where an authorized action creates embeds. a request for a url the account already owns returns that embed without spending another creation from the plan, so store `$frame->src` and render it from storage.

## render a stored permalink

load the browser sdk once per page, then place one iframe per permalink. `Frame::fromPermalink()` refuses any value outside the permalink format, an `https://aef.to/` url with a six-character code, an optional revision marker, the frame's size and an optional theme, so a corrupted value or a url on another origin never reaches the page:

```php
<?php

use Aetherframe\Sdk\Frame;

// the permalink your application stored
$frame = Frame::fromPermalink('https://aef.to/Ab3xY9+A1b2?w=640&h=360&t=light');
?>
<script src="https://js.aetherframe.io/v1/sdk.js" crossorigin="anonymous" defer></script>
<iframe data-aef-src="<?= htmlspecialchars($frame->src) ?>" title="article video"
    width="<?= $frame->width ?>" height="<?= $frame->height ?>" loading="lazy"
    style="width:100%;height:auto;aspect-ratio:<?= $frame->width ?> / <?= $frame->height ?>;border:0;display:block"></iframe>
```

the sdk mounts each `iframe[data-aef-src]` on the page, including iframes inserted later, and skips those marked `data-aef="manual"`, which you mount yourself with the browser sdk's `mount()`. with `loading="lazy"` it waits until the frame nears the viewport.

## api reference

### `Client`

| member | contract |
|---|---|
| `Client::withHttpClient(string $publicKey, string $secretKey, ClientInterface $http, RequestFactoryInterface $requests): Client` | sends through a PSR-18 client. give that client a connect timeout, a total timeout of about 30 seconds and no redirects: the api fetches the provider while it creates the embed. |
| `new Client(string $publicKey, string $secretKey, Closure $send)` | sends through your own transport. `$send` receives the bearer token and returns the PSR-7 response of an empty-body `POST` to `Client::ENDPOINT` with `Authorization: Bearer <token>` and `Accept: application/json`, without following redirects. |
| `createEmbed(string $url, ?string $theme = null, bool $lazy = true, bool $manual = false): Frame` | creates the embed of a provider url, or returns the one the account already owns. `$theme` is `dark`, `light`, `ethereal` or the two-character code of one of your themes. `lazy: false` requests eager loading and `manual: true` leaves mounting to the page. |
| `Client::ENDPOINT` | `https://aetherframe.io/v1/embed`. |

both constructors throw `InvalidArgumentException` when the public key is not 64 lowercase hexadecimal characters or the secret key is not `afsk_` followed by 64 of them.

`createEmbed()` checks the url before it signs anything. the url must be an absolute http or https url of at most 2048 characters with a host, and it must not carry credentials, a fragment, whitespace, quotes, angle brackets, backticks or backslashes.

### `Frame`

a readonly value with the permalink and its placement. `Frame::fromPermalink(string $src, bool $lazy = true, bool $manual = false)` builds one from a stored permalink and throws `InvalidArgumentException` for any value outside the permalink format.

| property | value |
|---|---|
| `src` | the complete permalink, revision marker and theme included. store it unchanged. |
| `width`, `height` | the dimensions the permalink carries, at most 8000 pixels and within a 20:1 ratio. |
| `theme` | the theme the permalink names, or `null`. |
| `lazy`, `manual` | the placement flags the frame was created or loaded with. the permalink does not carry them, so store them beside `src` when a placement needs them. |

### `ApiException`

thrown when the api answers with a status outside 2xx. `getCode()` returns the status too.

| property | value |
|---|---|
| `status` | the http status. |
| `reason` | the refusal's machine-readable `code`, such as `UNKNOWN_THEME` or `MONTHLY_EMBED_CREATE_LIMIT_EXCEEDED`, or `null`. the generic `401` carries none. |
| `retryAfterSeconds` | the `Retry-After` delay in whole seconds, or `null`. the api sends it with the `503` refusals that a later retry can clear. |
| `details` | the refusal's other fields, such as `resetTime`, `limit`, `used`, `requiredFeature` or `provider`. the client keeps at most 16 fields, and only numbers, booleans and single-line strings of up to 256 characters. |

a refusal whose body could not be read keeps its status and retry delay, and its `getPrevious()` holds the read or parse failure.

## handle failures

| exception | when |
|---|---|
| `InvalidArgumentException` | a key, url or theme breaks the request contract. no request is sent. |
| `Aetherframe\Sdk\ApiException` | the api refused the request. |
| `Psr\Http\Client\ClientExceptionInterface` | the PSR-18 client could not complete the request, for example after a timeout. |
| `UnexpectedValueException` | a success response is not valid json, exceeds 64 KiB, or its permalink breaks the frame contract, disagrees with its dimensions or names another theme. the cause, when there is one, is in `getPrevious()`. |
| `RuntimeException` | the response body could not be read to its end. |

every `createEmbed()` call signs a new token, so calling it again after a timeout or a `503` is safe: if the first request did create the embed, the retry returns it without spending another creation. wait `retryAfterSeconds` when it is set, and until `details['resetTime']` after `MONTHLY_EMBED_CREATE_LIMIT_EXCEEDED` or `CREATION_RATE_LIMIT_EXCEEDED`.

```php
use Aetherframe\Sdk\ApiException;

try {
    $frame = $client->createEmbed('https://www.youtube.com/watch?v=dQw4w9WgXcQ');
} catch (ApiException $refusal) {
    $resetTime = $refusal->details['resetTime'] ?? null;
    if ($refusal->status !== 429 || !is_string($resetTime)) {
        throw $refusal;
    }
    echo 'creation resumes at ', (new DateTimeImmutable($resetTime))->format(DATE_ATOM), PHP_EOL;
}
```

## keep the secret key on the server

read the key pair from the environment or a secret manager on the server, and keep the secret key and request headers out of browser code, logs and urls. the client keeps no copy of the secret key: the constructor turns it into a keyed hmac context, so `var_dump`, `print_r`, `var_export`, symfony's var-dumper and `serialize` cannot print it. each request token lives 180 seconds and carries a fresh `jti`, which the api accepts once.

## troubleshooting

- **every request answers `401`.** the api answers every credential failure with the same `401` and no `code`. check that both keys belong to the same `live` api key, that the key is active, and that the server clock is synchronized: the api refuses a token issued more than 60 seconds ahead of its own clock.
- **`402` or `403` with `requiredFeature`.** the account's plan lacks `apiAccess`, or its billing blocks the plan.
- **`400` with `UNKNOWN_THEME`.** the theme names no preset and none of the account's themes.
- **`400` with `EMBED_UNRESOLVABLE`.** the provider refused the url or answered with content that cannot be embedded.
- **the transport times out.** creation fetches the provider, so give the http client a total timeout of about 30 seconds. a retry after a timeout returns the embed if the first request created it.
- **`UnexpectedValueException` on a success.** a proxy or gateway between your server and the api altered the response. the exception message, or `getPrevious()` when there is one, names the failed check.

the [api reference](https://docs.aetherframe.io/api/embed/) lists the refusals and their codes.

## license

MIT. see [LICENSE](LICENSE).
