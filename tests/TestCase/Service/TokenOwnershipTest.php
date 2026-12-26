<?php
declare(strict_types=1);

namespace CakeTezos\Test\TestCase\Service;

use ArrayObject;
use Cake\Cache\Cache;
use Cake\Cache\Engine\ArrayEngine;
use Cake\Core\Configure;
use Cake\TestSuite\TestCase;
use CakeTezos\Domain\Network;
use CakeTezos\Service\TokenOwnership;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Query;
use GuzzleHttp\Psr7\Response;
use InvalidArgumentException;
use Psr\Http\Message\RequestInterface;
use RuntimeException;

class TokenOwnershipTest extends TestCase
{
    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        Cache::setConfig('test_cake_tezos', ['className' => ArrayEngine::class]);
        Configure::write('CakeTezos.cache.ownership', [
            'enabled' => false,
            'duration' => '+1 minute',
            'config' => 'test_cake_tezos',
        ]);
        Configure::write('CakeTezos.tokenGates', []);
    }

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        Cache::clear('test_cake_tezos');
        Cache::drop('test_cake_tezos');
        Configure::delete('CakeTezos.cache.ownership');
        Configure::delete('CakeTezos.tokenGates');

        parent::tearDown();
    }

    /**
     * @param string|list<string> $body Response body or sequence of bodies.
     * @param int $status HTTP status.
     * @param \ArrayObject<int, \Psr\Http\Message\RequestInterface>|null $requests Captured requests.
     * @return \GuzzleHttp\Client
     */
    private function client(
        string|array $body,
        int $status = 200,
        ?ArrayObject $requests = null,
    ): Client {
        $bodies = is_array($body) ? $body : [$body];
        $index = 0;

        $handler = function (RequestInterface $request, array $options) use (&$index, $bodies, $status, $requests) {
            if ($requests !== null) {
                $requests[] = $request;
            }

            $current = $bodies[min($index, count($bodies) - 1)];
            $index++;

            return Create::promiseFor(
                new Response($status, ['Content-Type' => 'application/json'], $current),
            );
        };

        $stack = HandlerStack::create($handler);
        $stack->push(Middleware::mapRequest(
            static function (RequestInterface $request): RequestInterface {
                $queryParams = Query::parse($request->getUri()->getQuery());

                foreach ($queryParams as $key => $value) {
                    $decoded = json_decode($value, true);
                    if (is_array($decoded)) {
                        foreach ($decoded as $innerKey => $innerValue) {
                            $queryParams["{$key}.{$innerKey}"] = $innerValue;
                        }
                        unset($queryParams[$key]);
                    }
                }

                return $request->withUri($request->getUri()->withQuery(Query::build($queryParams)));
            },
        ));

        return new Client(['handler' => $stack]);
    }

    /**
     * @return void
     */
    public function testOwnsQueriesTzktAndChecksBalance(): void
    {
        $requests = new ArrayObject();
        $ownership = new TokenOwnership(
            $this->client('[{"balance":"1"}]', 200, $requests),
        );

        $result = $ownership->owns(
            Network::Mainnet,
            'tz1VSUr8wwNhLAzempoch5d6hLRiTh8Cjcjb',
            'KT1HJontS8Q4j7fJ8fY7jS5o5t7j7j7j7j7j',
            42,
        );

        $this->assertTrue($result);
        $this->assertCount(1, $requests);
        $uri = $requests[0]->getUri();
        $this->assertSame('/v1/tokens/balances', $uri->getPath());
        $query = Query::parse($uri->getQuery());
        $this->assertSame('tz1VSUr8wwNhLAzempoch5d6hLRiTh8Cjcjb', $query['account.eq']);
        $this->assertSame('KT1HJontS8Q4j7fJ8fY7jS5o5t7j7j7j7j7j', $query['token.contract.eq']);
        $this->assertSame('42', $query['token.tokenId.eq']);
        $this->assertSame('0', $query['balance.gt']);
        $this->assertSame('1000', $query['limit']);
        $this->assertArrayNotHasKey('select.fields', $query);
    }

    /**
     * @return void
     */
    public function testOwnsReturnsFalseWhenNoBalance(): void
    {
        $ownership = new TokenOwnership($this->client('[]'));

        $this->assertFalse($ownership->owns(
            Network::Mainnet,
            'tz1VSUr8wwNhLAzempoch5d6hLRiTh8Cjcjb',
            'KT1HJontS8Q4j7fJ8fY7jS5o5t7j7j7j7j7j',
        ));
    }

    /**
     * @return void
     */
    public function testBalanceSumsRowsAndRequiresMinBalance(): void
    {
        $ownership = new TokenOwnership($this->client('[{"balance":"1"},{"balance":"2"}]'));

        $this->assertSame(3, $ownership->balance(
            Network::Mainnet,
            'tz1VSUr8wwNhLAzempoch5d6hLRiTh8Cjcjb',
            'KT1HJontS8Q4j7fJ8fY7jS5o5t7j7j7j7j7j',
        ));
        $this->assertTrue($ownership->owns(
            Network::Mainnet,
            'tz1VSUr8wwNhLAzempoch5d6hLRiTh8Cjcjb',
            'KT1HJontS8Q4j7fJ8fY7jS5o5t7j7j7j7j7j',
            null,
            3,
        ));
        $this->assertFalse($ownership->owns(
            Network::Mainnet,
            'tz1VSUr8wwNhLAzempoch5d6hLRiTh8Cjcjb',
            'KT1HJontS8Q4j7fJ8fY7jS5o5t7j7j7j7j7j',
            null,
            4,
        ));
    }

    /**
     * @return void
     */
    public function testFetchBalanceSumsWholeContractAcrossPages(): void
    {
        $requests = new ArrayObject();
        $firstPage = array_fill(0, 1000, ['balance' => '1']);
        $ownership = new TokenOwnership($this->client(
            [
                json_encode($firstPage, JSON_THROW_ON_ERROR),
                json_encode([['balance' => '2']], JSON_THROW_ON_ERROR),
            ],
            200,
            $requests,
        ));

        $this->assertSame(1002, $ownership->balance(
            Network::Mainnet,
            'tz1VSUr8wwNhLAzempoch5d6hLRiTh8Cjcjb',
            'KT1HJontS8Q4j7fJ8fY7jS5o5t7j7j7j7j7j',
        ));
        $this->assertCount(2, $requests);

        $firstQuery = Query::parse($requests[0]->getUri()->getQuery());
        $this->assertArrayNotHasKey('token.tokenId.eq', $firstQuery);
        $this->assertArrayNotHasKey('offset.el', $firstQuery);

        $secondQuery = Query::parse($requests[1]->getUri()->getQuery());
        $this->assertSame('1000', $secondQuery['offset.el']);
    }

    /**
     * @return void
     */
    public function testBalanceThrowsOnApiErrorOrInvalidResponse(): void
    {
        $ownership = new TokenOwnership($this->client('error', 500));
        try {
            $ownership->balance(
                Network::Mainnet,
                'tz1VSUr8wwNhLAzempoch5d6hLRiTh8Cjcjb',
                'KT1HJontS8Q4j7fJ8fY7jS5o5t7j7j7j7j7j',
            );
            $this->fail('Expected RuntimeException for HTTP error.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('500', $exception->getMessage());
        }

        $invalid = new TokenOwnership($this->client('not-json'));
        $this->expectException(RuntimeException::class);
        $invalid->balance(
            Network::Mainnet,
            'tz1VSUr8wwNhLAzempoch5d6hLRiTh8Cjcjb',
            'KT1HJontS8Q4j7fJ8fY7jS5o5t7j7j7j7j7j',
        );
    }

    /**
     * @return void
     */
    public function testOwnershipResultIsCached(): void
    {
        Configure::write('CakeTezos.cache.ownership', [
            'enabled' => true,
            'duration' => '+1 minute',
            'config' => 'test_cake_tezos',
        ]);
        $requests = new ArrayObject();
        $ownership = new TokenOwnership($this->client('[{"balance":"1"}]', 200, $requests));

        $this->assertTrue($ownership->owns(
            Network::Mainnet,
            'tz1VSUr8wwNhLAzempoch5d6hLRiTh8Cjcjb',
            'KT1HJontS8Q4j7fJ8fY7jS5o5t7j7j7j7j7j',
            42,
        ));
        $this->assertTrue($ownership->owns(
            Network::Mainnet,
            'tz1VSUr8wwNhLAzempoch5d6hLRiTh8Cjcjb',
            'KT1HJontS8Q4j7fJ8fY7jS5o5t7j7j7j7j7j',
            42,
        ));
        $this->assertCount(1, $requests);
    }

    /**
     * @return void
     */
    public function testCanAccessUsesConfiguredGate(): void
    {
        Configure::write('CakeTezos.tokenGates', [
            'holders' => [
                'network' => 'mainnet',
                'contract' => 'KT1HJontS8Q4j7fJ8fY7jS5o5t7j7j7j7j7j',
                'tokenIds' => [42],
                'minBalance' => 1,
            ],
        ]);
        $ownership = new TokenOwnership($this->client('[{"balance":"1"}]'));

        $this->assertTrue($ownership->canAccess(
            'holders',
            'tz1VSUr8wwNhLAzempoch5d6hLRiTh8Cjcjb',
        ));
        $this->assertTrue($ownership->canAccess(
            'holders',
            'tz1VSUr8wwNhLAzempoch5d6hLRiTh8Cjcjb',
            Network::Shadownet,
        ));
    }

    /**
     * @return void
     */
    public function testCanAccessRejectsMissingGate(): void
    {
        $ownership = new TokenOwnership($this->client('[]'));

        $this->expectException(InvalidArgumentException::class);
        $ownership->canAccess('missing', 'tz1VSUr8wwNhLAzempoch5d6hLRiTh8Cjcjb');
    }
}
