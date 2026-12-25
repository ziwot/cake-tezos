<?php
declare(strict_types=1);

namespace CakeTezos\Test\TestCase\Authenticator;

use Authentication\Authenticator\Result;
use Cake\Cache\Cache;
use Cake\Cache\Engine\ArrayEngine;
use Cake\Core\Configure;
use Cake\Http\ServerRequest;
use Cake\TestSuite\TestCase;
use CakeTezos\Authenticator\SignedMessageAuthenticator;
use CakeTezos\Identifier\TezosBaseIdentifier;
use CakeTezos\Service\ChallengeService;
use DateTimeImmutable;
use DateTimeZone;
use Pezos\Keys\Key;
use Pezos\Keys\KeyType;

class SignedMessageAuthenticatorTest extends TestCase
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
     * @param string $nonce Nonce.
     * @param string $issuedAt Issued At value.
     * @param string $expirationTime Expiration Time value.
     * @return array{request: ServerRequest, authenticator: SignedMessageAuthenticator}
     */
    private function signedRequest(
        string $nonce,
        string $issuedAt,
        string $expirationTime,
    ): array {
        $keyPair = sodium_crypto_sign_seed_keypair(random_bytes(32));
        $secretKey = bin2hex(substr($keyPair, 0, 64));
        $key = new Key($secretKey, KeyType::Ed25519);
        $pubKey = $key->getPublicKey();
        $domain = 'example.test';
        $content = "Tezos Signed Message: \n"
            . "{$domain} wants you to sign in with your Tezos account:\n"
            . "{$key->getAddress()}\n\n"
            . "I accept the Terms of Service\n\n"
            . "Uri: https://{$domain}/cake-tezos\n"
            . "Version: 1\n"
            . "Chain ID: NetXdQprcVkpaWU\n"
            . "Nonce: {$nonce}\n"
            . "Issued At: {$issuedAt}\n"
            . "Expiration Time: {$expirationTime}";
        $message = bin2hex($content);
        $signature = $key->sign($message)->toBase58();

        $request = new ServerRequest([
            'url' => '/cake-tezos/signin',
            'environment' => [
                'REQUEST_METHOD' => 'POST',
                'HTTP_HOST' => 'example.test',
                'SERVER_NAME' => 'example.test',
                'HTTPS' => 'on',
            ],
            'post' => [
                'pk' => $pubKey->getPublicKey(),
                'pkh' => $key->getAddress(),
                'message' => $message,
                'signature' => $signature,
                'nonce' => $nonce,
            ],
        ]);
        $request->getSession()->write('CakeTezos.Network', 'mainnet');

        $authenticator = new SignedMessageAuthenticator(new TezosBaseIdentifier());
        $authenticator->setChallengeService(new ChallengeService());

        return ['request' => $request, 'authenticator' => $authenticator];
    }

    /**
     * @param array<string, mixed> $context Context.
     * @return array{nonce: string, issuedAt: string, expirationTime: string, context: array<string, mixed>}
     */
    private function createChallenge(array $context): array
    {
        $request = new ServerRequest();
        $request->getSession()->write('CakeTezos.Network', 'mainnet');
        $context['session'] = hash('sha256', (string)$request->getSession()->id());
        $context['statement'] ??= 'I accept the Terms of Service';

        return (new ChallengeService())->create($context);
    }

    /**
     * @return void
     */
    public function testAuthenticateWithValidChallengeAndRejectReplay(): void
    {
        $challenge = $this->createChallenge([
            'action' => 'login',
            'network' => 'mainnet',
            'domain' => 'example.test',
        ]);
        $data = $this->signedRequest(
            $challenge['nonce'],
            $challenge['issuedAt'],
            $challenge['expirationTime'],
        );

        $result = $data['authenticator']->authenticate($data['request']);
        $this->assertSame(Result::SUCCESS, $result->getStatus());
        $this->assertTrue($result->isValid());

        $replay = $data['authenticator']->authenticate($data['request']);
        $this->assertSame(Result::FAILURE_OTHER, $replay->getStatus());
        $this->assertSame(['Challenge is invalid or expired'], $replay->getErrors());
    }

    /**
     * @return void
     */
    public function testAuthenticateRejectsMissingChallengeNonce(): void
    {
        $challenge = $this->createChallenge([
            'action' => 'login',
            'network' => 'mainnet',
            'domain' => 'example.test',
        ]);
        $data = $this->signedRequest(
            $challenge['nonce'],
            $challenge['issuedAt'],
            $challenge['expirationTime'],
        );
        $post = $data['request']->getParsedBody();
        unset($post['nonce']);
        $request = $data['request']->withParsedBody($post);

        $result = $data['authenticator']->authenticate($request);
        $this->assertSame(Result::FAILURE_OTHER, $result->getStatus());
        $this->assertSame(['Challenge nonce is missing'], $result->getErrors());
    }

    /**
     * @return void
     */
    public function testAuthenticateRejectsMessageThatDoesNotMatchChallenge(): void
    {
        Cache::clear('test_cake_tezos');
        $challenge = $this->createChallenge([
            'action' => 'login',
            'network' => 'mainnet',
            'domain' => 'example.test',
        ]);
        $issuedAt = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $data = $this->signedRequest(
            $challenge['nonce'],
            $issuedAt->modify('+1 minute')->format(DATE_ATOM),
            $issuedAt->modify('+2 minutes')->format(DATE_ATOM),
        );

        $result = $data['authenticator']->authenticate($data['request']);
        $this->assertSame(Result::FAILURE_OTHER, $result->getStatus());
        $this->assertSame(
            ['Signed message does not match the challenge'],
            $result->getErrors(),
        );
    }
}
