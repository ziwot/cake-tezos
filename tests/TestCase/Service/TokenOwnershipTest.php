<?php
declare(strict_types=1);

namespace CakeTezos\Test\TestCase\Service;

use ArrayObject;
use Cake\Cache\Cache;
use Cake\Cache\Engine\ArrayEngine;
use Cake\Core\Configure;
use Cake\Http\Client;
use Cake\Http\Client\AdapterInterface;
use Cake\Http\Client\Response;
use Cake\TestSuite\TestCase;
use CakeTezos\Domain\Network;
use CakeTezos\Service\TokenOwnership;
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
     * @param string $body Response body.
     * @param int $status HTTP status.
     * @param \ArrayObject<int, \Psr\Http\Message\RequestInterface>|null $requests Captured requests.
     * @return \Cake\Http\Client
     */
    private function client(
        string $body,
        int $status = 200,
        ?ArrayObject $requests = null,
    ): Client {
        $adapter = new class ($body, $status, $requests ?? new ArrayObject()) implements AdapterInterface {
            /**
             * @param string $body Response body.
             * @param int $status HTTP status.
             * @param \ArrayObject<int, \Psr\Http\Message\RequestInterface> $requests Captured requests.
             */
            public function __construct(
                private string $body,
                private int $status,
                private ArrayObject $requests,
            ) {
            }

            /**
             * @param \Psr\Http\Message\RequestInterface $request Request.
             * @param array<string, mixed> $options Options.
             * @return array<\Cake\Http\Client\Response>
             */
            public function send(RequestInterface $request, array $options): array
            {
                $this->requests[] = $request;

                return [(new Response([], $this->body))->withStatus($this->status)];
            }
        };

        return new Client(['adapter' => $adapter]);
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
            'KT1HJontS8Q4j7fJ8fY7jS5o5t7j7j7j7j7j7j',
            42,
        );

        $this->assertTrue($result);
        $this->assertCount(1, $requests);
        $uri = $requests[0]->getUri();
        $this->assertSame('/v1/tokens/balances', $uri->getPath());
        $query = $uri->getQuery();
        $this->assertStringContainsString('account=tz1VSUr8wwNhLAzempoch5d6hLRiTh8Cjcjb', $query);
        $this->assertStringContainsString(
            'token.contract=KT1HJontS8Q4j7fJ8fY7jS5o5t7j7j7j7j7j7j',
            $query,
        );
        $this->assertStringContainsString('token.tokenId=42', $query);
        $this->assertStringContainsString('balance.gt=0', $query);
        $this->assertStringContainsString('select=balance', $query);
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
            'KT1HJontS8Q4j7fJ8fY7jS5o5t7j7j7j7j7j7j',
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
            'KT1HJontS8Q4j7fJ8fY7jS5o5t7j7j7j7j7j7j',
        ));
        $this->assertTrue($ownership->owns(
            Network::Mainnet,
            'tz1VSUr8wwNhLAzempoch5d6hLRiTh8Cjcjb',
            'KT1HJontS8Q4j7fJ8fY7jS5o5t7j7j7j7j7j7j',
            null,
            3,
        ));
        $this->assertFalse($ownership->owns(
            Network::Mainnet,
            'tz1VSUr8wwNhLAzempoch5d6hLRiTh8Cjcjb',
            'KT1HJontS8Q4j7fJ8fY7jS5o5t7j7j7j7j7j7j',
            null,
            4,
        ));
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
                'KT1HJontS8Q4j7fJ8fY7jS5o5t7j7j7j7j7j7j',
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
            'KT1HJontS8Q4j7fJ8fY7jS5o5t7j7j7j7j7j7j',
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
            'KT1HJontS8Q4j7fJ8fY7jS5o5t7j7j7j7j7j7j',
            42,
        ));
        $this->assertTrue($ownership->owns(
            Network::Mainnet,
            'tz1VSUr8wwNhLAzempoch5d6hLRiTh8Cjcjb',
            'KT1HJontS8Q4j7fJ8fY7jS5o5t7j7j7j7j7j7j',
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
                'contract' => 'KT1HJontS8Q4j7fJ8fY7jS5o5t7j7j7j7j7j7j',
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
