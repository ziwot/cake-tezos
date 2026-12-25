<?php
declare(strict_types=1);

namespace CakeTezos\Test\TestCase\Service;

use Cake\Cache\Cache;
use Cake\Cache\Engine\ArrayEngine;
use Cake\Core\Configure;
use Cake\TestSuite\TestCase;
use CakeTezos\Service\ChallengeService;

class ChallengeServiceTest extends TestCase
{
    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        Cache::setConfig('test_cake_tezos', ['className' => ArrayEngine::class]);
        Configure::write('CakeTezos.siwt.challenge', [
            'ttl' => 60,
            'cache' => 'test_cake_tezos',
        ]);
    }

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        Cache::clear('test_cake_tezos');
        Cache::drop('test_cake_tezos');
        Configure::delete('CakeTezos.siwt.challenge');

        parent::tearDown();
    }

    /**
     * @return void
     */
    public function testCreateAndConsumeOnce(): void
    {
        $service = new ChallengeService();
        $challenge = $service->create(['action' => 'login', 'network' => 'mainnet']);

        $this->assertNotEmpty($challenge['nonce']);
        $this->assertSame(['action' => 'login', 'network' => 'mainnet'], $challenge['context']);

        $consumed = $service->consume($challenge['nonce'], [
            'action' => 'login',
            'network' => 'mainnet',
        ]);
        $this->assertNotNull($consumed);
        $this->assertSame($challenge['nonce'], $consumed['nonce']);
        $this->assertSame($challenge['issuedAt'], $consumed['issuedAt']);
        $this->assertSame($challenge['expirationTime'], $consumed['expirationTime']);

        $this->assertNull($service->consume($challenge['nonce']));
    }

    /**
     * @return void
     */
    public function testConsumeRejectsContextMismatch(): void
    {
        $service = new ChallengeService();
        $challenge = $service->create(['action' => 'login', 'network' => 'mainnet']);

        $this->assertNull($service->consume($challenge['nonce'], ['action' => 'claim']));
        $this->assertNull($service->consume($challenge['nonce'], ['action' => 'login']));
        $this->assertNull($service->consume('', ['action' => 'login']));
    }

    /**
     * @return void
     */
    public function testConsumeUnknownNonce(): void
    {
        $service = new ChallengeService();

        $this->assertNull($service->consume('00000000000000000000000000000000'));
    }
}
