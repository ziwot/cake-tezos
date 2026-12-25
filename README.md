# CakeTezos

![tests](https://github.com/ziwot/cake-tezos/workflows/tests/badge.svg)
[![Latest Stable Version](https://poser.pugx.org/ziwot/cake-tezos/v)](https://packagist.org/packages/ziwot/cake-tezos)
[![Total Downloads](https://poser.pugx.org/ziwot/cake-tezos/downloads)](https://packagist.org/packages/ziwot/cake-tezos)
[![Latest Unstable Version](https://poser.pugx.org/ziwot/cake-tezos/v/unstable)](https://packagist.org/packages/ziwot/cake-tezos)
[![License](https://poser.pugx.org/ziwot/cake-tezos/license)](https://packagist.org/packages/ziwot/cake-tezos)
[![PHP Version Require](https://poser.pugx.org/ziwot/cake-tezos/require/php)](https://packagist.org/packages/ziwot/cake-tezos)

Tezos plugin for CakePHP: SIWT wallet authentication, network switching, and balance
display.

**Requirements:** PHP 8.3+ with the `gmp` extension and CakePHP 5+.

## Installation

```sh
composer require ziwot/cake-tezos
bin/cake plugin load CakeTezos
cake plugin assets symlink
```

Add the asset directory to `.gitignore`:

```gitignore
# Plugins
/webroot/cake_tezos
```

On production, copy the assets instead of symlinking them:

```sh
cake plugin assets copy
```

## Configuration

Configure the plugin with `Configure::write('CakeTezos', [...])` in `config/app.php`.
Only override the keys you need; defaults live in `config/bootstrap.php` and are merged
with `Hash::merge`.

```php
'CakeTezos' => [
    'defaultNetwork' => 'mainnet', // used when the Network component's network is null
    'redirect' => [
        'afterLogin' => '/',
        'afterLogout' => ['_name' => 'homepage'],
    ],
    'siwt' => [
        'statement' => 'I accept the Terms of Service',
    ],
    'cache' => [
        'balance' => [
            'enabled' => true,
            'config' => 'default',
        ],
    ],
],
```

Default network endpoints:

| Network | `rpcUrl` | `tzktUrl` | `networkId` |
| --- | --- | --- | --- |
| `mainnet` | `https://rpc.tzbeta.net` | `https://api.tzkt.io` | `NetXdQprcVkpaWU` |
| `shadownet` | `https://rpc.shadownet.teztnets.com` | `https://api.shadownet.tzkt.io` | `NetXsqzbfFenSTS` |
| `local` | `http://localhost:8732` | `http://localhost:5000` | `NetXtJqPyJGB6Pc` |

Override `networks.<name>` to use custom endpoints.

## Authentication

Load the authenticator and identifier through the Authentication plugin:

```php
$service->loadAuthenticator('CakeTezos.SignedMessage', [
    'identifier' => 'CakeTezos.TezosBase',
]);
```

`TezosBaseIdentifier` verifies that the submitted `pkh` is derived from the submitted
public key before accepting the signature.

SIWT login uses a server-issued, single-use challenge:

- `GET /cake-tezos/challenge?action=login` creates a nonce with an issue time and
  expiration time, bound to the current session, network, statement, and canonical
  request domain.
- The `connect` element signs a SIWT message containing those challenge fields and posts
  the nonce to `/cake-tezos/signin`.
- `SignedMessageAuthenticator` consumes the challenge, enforces its server-side expiry,
  and verifies the signed SIWT message (domain, statement, account address, URI host,
  version, chain ID, nonce, issue time, and expiration time).

Challenge defaults live under `CakeTezos.siwt.challenge`:

```php
'siwt' => [
    'statement' => 'I accept the Terms of Service',
    'domain' => null, // defaults to the request host; set to a canonical host in production
    'challenge' => [
        'ttl' => 300,
        'cache' => 'default',
        'rateLimit' => [
            'max' => 30,
            'window' => 60,
        ],
    ],
],
```

The challenge endpoint is unauthenticated and returns JSON:

```json
{
  "nonce": "...",
  "issuedAt": "...",
  "expirationTime": "...",
  "action": "login",
  "domain": "example.com",
  "chainId": "NetXdQprcVkpaWU"
}
```

The challenge cache must use a shared/persistent cache in multi-server deployments.

> **Security:** enable CakePHP's `CsrfProtectionMiddleware` for the plugin's POST routes
> (`/signin`, `/network`, `/refresh-balance`, `/logout`), configure trusted hosts /
> a canonical `App.fullBaseUrl` or `CakeTezos.siwt.domain`, and configure secure session
> cookies (`Secure`, `HttpOnly`, `SameSite`). Successful login renews the session id.
> The challenge rate limit is stored in the challenge cache; use a shared cache with
> atomic `add`/`increment` support (e.g. Redis) for multi-server deployments.

## NFT / token authorization

`TokenOwnership` checks FA2 token balances through the TzKT API:

```php
use CakeTezos\Domain\Network;
use CakeTezos\Service\TokenOwnership;

$ownership = new TokenOwnership();

// Any token from a collection
$ownsCollection = $ownership->owns(
    Network::Mainnet,
    'tz1...',
    'KT1...',
);

// A specific token id
$ownsToken = $ownership->owns(
    Network::Mainnet,
    'tz1...',
    'KT1...',
    42,
);

// Any of several token ids, requiring at least minBalance in total
$ownsAny = $ownership->ownsAny(
    Network::Mainnet,
    'tz1...',
    'KT1...',
    [42, 43],
);
```

Balances are cached using `CakeTezos.cache.ownership`:

```php
'cache' => [
    'ownership' => [
        'enabled' => true,
        'duration' => '+1 minute',
        'config' => 'default',
    ],
],
```

Define named gates under `CakeTezos.tokenGates`:

```php
'tokenGates' => [
    'holders' => [
        'network' => 'mainnet',
        'contract' => 'KT1...',
        'tokenIds' => [42], // omit, use null, or use [] to allow any token in the contract
        'minBalance' => 1,
    ],
],
```

Then evaluate a gate from a service:

```php
$canAccess = $ownership->canAccess('holders', 'tz1...');
```

Or from a controller using the component:

```php
$this->loadComponent('CakeTezos.TokenGate');

public function membersOnly(): void
{
    $this->TokenGate->assertAccess('holders'); // throws ForbiddenException
    // or: if (!$this->TokenGate->canAccess('holders')) { ... }
}
```

The component reads the Tezos address from the current authentication identity
(`address` by default, configurable with `identityAddressField`). The gate must define
its `network` under `CakeTezos.tokenGates`; the component intentionally does not use the
session-selected network for authorization. `canAccess()` takes an optional explicit
address, and `canAccess()` on `TokenOwnership` takes an optional explicit `Network`.

To protect the whole application, add `TokenGateMiddleware` after the authentication
middleware:

```php
use CakeTezos\Middleware\TokenGateMiddleware;

$middlewareQueue->add(new TokenGateMiddleware([
    'gate' => 'holders',
    'redirect' => ['_name' => 'gate'],
    'allow' => [
        ['controller' => 'Gate', 'action' => 'index'],
    ],
]));
```

By default the middleware protects every route. Set `only` to restrict it to specific
route patterns, for example:

```php
'only' => [
    ['plugin' => 'LogReader', 'controller' => 'LogReader'],
    ['prefix' => 'Admin'],
],
```

`allow` routes are merged with the default auth routes (`Challenge::index`,
`Wallet::login`, and `Wallet::logout`). Route entries support `plugin`, `prefix`,
`controller`, and `action`, with `*` as a wildcard. The middleware uses the gate's
configured network unless `network` is set in its options. Requests without an identity
and requests whose identity does not hold the token are redirected to `redirect`; if
`redirect` is null a `403` response is returned.

For sensitive actions, combine a server-issued challenge with a live ownership check
instead of relying only on the login session:

```php
use CakeTezos\Service\ChallengeService;

$challenges = new ChallengeService();
$challenge = $challenges->create([
    'action' => 'claim',
    'resourceId' => (string)$itemId,
]);

// After verifying the wallet signature and Tezos address, consume the challenge:
$consumed = $challenges->consume($nonce, [
    'action' => 'claim',
    'resourceId' => (string)$itemId,
]);
if ($consumed === null || !$ownership->canAccess('holders', $address, $network)) {
    throw new ForbiddenException();
}
```

Notes:

- The signature proves address control; the TzKT query proves NFT ownership.
- TzKT is eventually consistent. Short caches are recommended, and sensitive actions
  should perform a fresh check.
- The free TzKT API requires attribution on your website, such as
  "Powered by TzKT API" with a link to <https://tzkt.io>.

## Network Component

Load the component in `src/Controller/AppController`:

```php
use CakeTezos\Domain\Network;

$this->loadComponent('CakeTezos.Network', [
    'network' => Network::Mainnet->value,
]);
```

The selected network is stored in the `CakeTezos.Network` session key. The component
defaults to `local`; its `network` option takes precedence over `CakeTezos.defaultNetwork`.
`POST /cake-tezos/network` validates that the submitted value is a known network before
writing it to the session. Logout is a POST route (`POST /cake-tezos/logout`) so it can be
CSRF-protected.

## Helper

Load the helper in `src/View/AppView`:

```php
$this->addHelper('CakeTezos.Tz');
```

## Elements

> **Note:** Elements and the JavaScript API require this import map at the top of the page.

```php
$this->append('script', $this->Html->importmap([
    'CakeTezos' => '/cake_tezos/dist/cake-tezos.js',
]));
```

### connect

Render the connect element:

```php
<?= $this->element('CakeTezos.connect') ?>
```

Override the statement and redirect URL:

```php
<?= $this->element('CakeTezos.connect', [
    'statement' => 'I accept the conditions',
    'redirectUrl' => '/dashboard',
]) ?>
```

> The element `statement` override must match `CakeTezos.siwt.statement`; the server
> validates the signed statement against the configured value.

### get_metadata

```php
<?= $this->element('CakeTezos.get_metadata', [
    'address' => $airdrop->address,
    'callBackUrl' => $this->Url->build([
        '_name' => 'admin:airdrops:edit',
        $airdrop->id,
    ]),
    'csrfToken' => $this->request->getAttribute('csrfToken'),

    // JavaScript UI callbacks
    'successHandler' => 'handleSuccess',
    'errorHandler' => 'handleError',
]) ?>
```

## JavaScript API

Import the wallet helpers after setting up the import map:

```js
import { getWallet, requestOperation, callContract } from "CakeTezos";
```

Each helper takes a `network` object shaped as `{ type, rpcUrl }`, as returned by
`Network::network()`:

```php
$network = \CakeTezos\Domain\Network::from(
    $this->request->getSession()->read('CakeTezos.Network'),
);

// ['type' => 'mainnet', 'rpcUrl' => 'https://rpc.tzbeta.net']
```

The optional `name` argument defaults to `window.location.hostname` and scopes the
shared octez.js `BeaconWallet` instance.

### getWallet

```js
const { client, account } = await getWallet(network);
```

Returns the active account, requesting wallet permissions if needed, and throws when no
account is available. `client` is the underlying `BeaconWallet.client` Octez Connect
`DAppClient`; `account` contains the wallet address and account info.

### requestOperation

```js
const response = await requestOperation(network, [
    {
        kind: "transaction",
        destination: "tz1...",
        amount: "1000000",
    },
]);
```

Sends raw operation details through the connected wallet. Resolves with the Octez Connect
response (`response.transactionHash` after broadcast) without waiting for confirmation.

### callContract

```js
const { account } = await getWallet(network);

const { hash } = await callContract({
    network,
    contract: "KT1...",
    entrypoint: "transfer", // defaults to "default"
    args: {
        from: "tz1...",
        to: "tz1...",
        value: "1000000",
    },
    amount: "0", // in mutez
    sourceAddress: account.address, // optional safety check
});
```

Encodes the call with octez.js, then sends it through the wallet. Pass `args` as an object
for named or annotated parameters, or as an array for positional parameters. When
`sourceAddress` is provided, the call fails if the connected address does not match.
Returns the operation hash without waiting for confirmation.

## Development

```sh
composer install
npm install
npm run build
```

| Command | Description |
| --- | --- |
| `composer check` | Run PHPUnit, PHPStan, and PHPCS |
| `composer test` | Run PHPUnit |
| `composer stan` | Run PHPStan on `src/` |
| `composer cs-check` / `cs-fix` | Check or fix PHP coding standards |
| `npm run check` / `ci` | Check JS assets with Biome |

Run a single test:

```sh
vendor/bin/phpunit tests/TestCase/Identifier/TezosBaseIdentifierTest.php
```

## Release

Pushing to `dev/main` triggers `build-and-distribute`, which compiles assets and pushes
them to the `main` branch. Create releases from tags on that branch so the released source
includes the compiled assets:

```sh
git checkout dev/main && git pull
git checkout main && git pull
git tag v0.0.11
git push origin v0.0.11
```

The `v*` tag triggers the `Release` workflow, which creates the GitHub release with
auto-generated notes.

## Resources

- [octez.js message signing](https://octez-js.tezos.com/docs/25.0.0/signing)
- [SIWT (Sign-In With Tezos)](https://github.com/StakeNow/SIWT)
