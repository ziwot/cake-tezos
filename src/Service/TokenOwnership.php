<?php
declare(strict_types=1);

namespace CakeTezos\Service;

use Cake\Cache\Cache;
use Cake\Core\Configure;
use Cake\Http\Client;
use CakeTezos\Domain\Network;
use InvalidArgumentException;
use RuntimeException;

/**
 * Checks FA2/NFT ownership through the TzKT API and evaluates configured token gates.
 */
class TokenOwnership
{
    /**
     * @var \Cake\Http\Client
     */
    protected Client $http;

    /**
     * @param \Cake\Http\Client|null $http HTTP client used for TzKT requests.
     */
    public function __construct(?Client $http = null)
    {
        $this->http = $http ?? new Client(['timeout' => 10]);
    }

    /**
     * Check whether an address owns at least `$minBalance` tokens.
     *
     * @param \CakeTezos\Domain\Network $network Network.
     * @param string $address Tezos address.
     * @param string $contract FA2 contract address.
     * @param string|int|null $tokenId Token id, or null for any token in the contract.
     * @param int $minBalance Minimum balance required.
     * @return bool
     */
    public function owns(
        Network $network,
        string $address,
        string $contract,
        string|int|null $tokenId = null,
        int $minBalance = 1,
    ): bool {
        return $this->balance($network, $address, $contract, $tokenId) >= $minBalance;
    }

    /**
     * Check whether an address owns any of the given token ids.
     *
     * @param \CakeTezos\Domain\Network $network Network.
     * @param string $address Tezos address.
     * @param string $contract FA2 contract address.
     * @param list<int|string> $tokenIds Token ids to check.
     * @param int $minBalance Minimum combined balance required.
     * @return bool
     */
    public function ownsAny(
        Network $network,
        string $address,
        string $contract,
        array $tokenIds,
        int $minBalance = 1,
    ): bool {
        if ($tokenIds === []) {
            return $this->owns($network, $address, $contract, null, $minBalance);
        }

        $total = 0;
        $seen = [];
        foreach ($tokenIds as $tokenId) {
            $key = (string)$tokenId;
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $total += $this->balance($network, $address, $contract, $tokenId);
            if ($total >= $minBalance) {
                return true;
            }
        }

        return false;
    }

    /**
     * Fetch the owned token balance for a contract/token id.
     *
     * When `$tokenId` is null, balances of all tokens in the contract are summed.
     *
     * @param \CakeTezos\Domain\Network $network Network.
     * @param string $address Tezos address.
     * @param string $contract FA2 contract address.
     * @param string|int|null $tokenId Token id, or null for any token in the contract.
     * @return int
     */
    public function balance(
        Network $network,
        string $address,
        string $contract,
        string|int|null $tokenId = null,
    ): int {
        $cacheConfig = Configure::read('CakeTezos.cache.ownership');
        if (!is_array($cacheConfig)) {
            $cacheConfig = [];
        }

        $cacheEnabled = (bool)($cacheConfig['enabled'] ?? true);
        $cacheName = (string)($cacheConfig['config'] ?? 'default');
        $cacheKey = 'ownership_' . sha1(implode('|', [
            $network->tzktUrl(),
            $address,
            $contract,
            $tokenId === null ? '*' : (string)$tokenId,
        ]));

        if ($cacheEnabled) {
            $pool = Cache::pool($cacheName);
            $cached = $pool->get($cacheKey);
            if ($cached !== null && $cached !== false) {
                return (int)$cached;
            }
        }

        $balance = $this->fetchBalance($network, $address, $contract, $tokenId);
        if ($cacheEnabled) {
            $duration = $cacheConfig['duration'] ?? '+5 minutes';
            if (is_int($duration) || is_numeric($duration)) {
                $ttl = max(1, (int)$duration);
            } else {
                $timestamp = strtotime((string)$duration);
                $ttl = $timestamp === false ? 300 : max(1, $timestamp - time());
            }
            Cache::pool($cacheName)->set($cacheKey, $balance, $ttl);
        }

        return $balance;
    }

    /**
     * Evaluate a named gate configured under `CakeTezos.tokenGates`.
     *
     * Gate options:
     * - `network`: network name, required unless `$network` is provided
     * - `contract`: FA2 contract address
     * - `tokenIds`: int, string, list of ids, or empty/null for any token in the contract
     * - `minBalance`: minimum balance, defaults to 1
     *
     * @param string $gate Gate name.
     * @param string $address Tezos address.
     * @param \CakeTezos\Domain\Network|null $network Network override.
     * @return bool
     */
    public function canAccess(string $gate, string $address, ?Network $network = null): bool
    {
        $config = Configure::read('CakeTezos.tokenGates.' . $gate);
        if (!is_array($config)) {
            throw new InvalidArgumentException(sprintf('Token gate `%s` is not configured.', $gate));
        }

        if ($network === null) {
            $networkName = $config['network'] ?? null;
            if (!is_string($networkName) || $networkName === '') {
                throw new InvalidArgumentException(
                    sprintf('Token gate `%s` requires a network.', $gate),
                );
            }

            $network = Network::tryFrom($networkName);
            if ($network === null) {
                throw new InvalidArgumentException(
                    sprintf('Token gate `%s` uses unknown network `%s`.', $gate, $networkName),
                );
            }
        }

        $contract = $config['contract'] ?? null;
        if (!is_string($contract) || preg_match('/^KT1[1-9A-HJ-NP-Za-km-z]{33}$/', $contract) !== 1) {
            throw new InvalidArgumentException(
                sprintf('Token gate `%s` requires a valid contract address.', $gate),
            );
        }

        $minBalance = max(1, (int)($config['minBalance'] ?? 1));
        $tokenIds = $config['tokenIds'] ?? null;
        if ($tokenIds === null || $tokenIds === []) {
            return $this->owns($network, $address, $contract, null, $minBalance);
        }

        if (!is_array($tokenIds)) {
            $tokenIds = [$tokenIds];
        }

        $normalizedTokenIds = [];
        foreach ($tokenIds as $tokenId) {
            if (is_int($tokenId) || is_string($tokenId)) {
                $normalizedTokenIds[] = $tokenId;
            }
        }

        if ($normalizedTokenIds === []) {
            return false;
        }

        return $this->ownsAny($network, $address, $contract, $normalizedTokenIds, $minBalance);
    }

    /**
     * Query TzKT for token balances.
     *
     * @param \CakeTezos\Domain\Network $network Network.
     * @param string $address Tezos address.
     * @param string $contract FA2 contract address.
     * @param string|int|null $tokenId Token id, or null for any token in the contract.
     * @return int
     */
    public function fetchBalance(
        Network $network,
        string $address,
        string $contract,
        string|int|null $tokenId,
    ): int {
        $baseQuery = [
            'account' => $address,
            'token.contract' => $contract,
            'balance.gt' => 0,
            'select' => 'balance',
            'limit' => 1000,
        ];
        if ($tokenId !== null) {
            $baseQuery['token.tokenId'] = (string)$tokenId;
        }

        $total = 0;
        $offset = 0;
        $maxPages = 10;
        for ($page = 0; $page < $maxPages; $page++) {
            $query = $baseQuery + ['offset' => $offset];
            $queryString = [];
            foreach ($query as $name => $value) {
                $queryString[] = rawurlencode($name) . '=' . rawurlencode((string)$value);
            }

            $url = rtrim($network->tzktUrl(), '/') . '/v1/tokens/balances?' . implode('&', $queryString);
            $response = $this->http->get($url);
            if (!$response->isOk()) {
                throw new RuntimeException(
                    sprintf('TzKT API request failed with HTTP status %d.', $response->getStatusCode()),
                );
            }

            $data = $response->getJson();
            if (!is_array($data)) {
                throw new RuntimeException('TzKT API returned an invalid JSON response.');
            }

            foreach ($data as $row) {
                $balance = is_array($row) ? ($row['balance'] ?? null) : $row;
                if (is_int($balance)) {
                    $total += $balance;
                } elseif (is_string($balance) && ctype_digit($balance)) {
                    $total += (int)$balance;
                }
            }

            $rows = count($data);
            if ($rows < 1000) {
                break;
            }
            $offset += $rows;
        }

        return $total;
    }
}
