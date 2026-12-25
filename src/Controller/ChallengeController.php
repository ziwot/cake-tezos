<?php
declare(strict_types=1);

namespace CakeTezos\Controller;

use Cake\Cache\Cache;
use Cake\Core\Configure;
use Cake\Event\EventInterface;
use Cake\Http\Exception\BadRequestException;
use Cake\Http\Exception\TooManyRequestsException;
use Cake\Http\Response;
use CakeTezos\Domain\Network;
use CakeTezos\Service\ChallengeService;
use LogicException;

/**
 * Challenge Controller
 */
class ChallengeController extends AppController
{
    /**
     * @param \Cake\Event\EventInterface<\Cake\Controller\Controller> $event
     * @return void
     */
    public function beforeFilter(EventInterface $event): void
    {
        parent::beforeFilter($event);

        $this->Authentication->allowUnauthenticated(['index']);
    }

    /**
     * Issue a single-use SIWT challenge.
     *
     * @return \Cake\Http\Response
     */
    public function index(): Response
    {
        $action = $this->request->getQuery('action', 'login');
        if (!is_string($action) || !preg_match('/^[a-z0-9_.:-]{1,64}$/i', $action)) {
            throw new BadRequestException('Invalid challenge action.');
        }

        $session = $this->request->getSession();
        $networkName = $session->read('CakeTezos.Network')
            ?? Configure::read('CakeTezos.defaultNetwork')
            ?? Network::Local->value;
        if (!is_string($networkName) || Network::tryFrom($networkName) === null) {
            $networkName = Network::Local->value;
        }

        $cacheName = (string)(Configure::read('CakeTezos.siwt.challenge.cache') ?? 'default');
        $rateLimit = Configure::read('CakeTezos.siwt.challenge.rateLimit');
        if (!is_array($rateLimit)) {
            $rateLimit = [];
        }
        $maxRequests = max(1, (int)($rateLimit['max'] ?? 30));
        $window = max(1, (int)($rateLimit['window'] ?? 60));
        $bucket = intdiv(time(), $window);
        $rateKey = 'cake_tezos_challenge_rl_'
            . hash('sha256', $session->id() . '|' . $this->request->clientIp())
            . '_' . $bucket;
        $pool = Cache::pool($cacheName);
        $count = false;
        try {
            $pool->add($rateKey, 0);
            $count = $pool->increment($rateKey, 1);
        } catch (LogicException) {
            $count = false;
        }
        if (!is_int($count)) {
            $count = (int)$pool->get($rateKey);
            if ($count >= $maxRequests) {
                throw new TooManyRequestsException('Too many challenge requests.');
            }
            $pool->set($rateKey, $count + 1);
        } elseif ($count > $maxRequests) {
            throw new TooManyRequestsException('Too many challenge requests.');
        }

        $configuredDomain = Configure::read('CakeTezos.siwt.domain');
        $domain = is_string($configuredDomain) && $configuredDomain !== ''
            ? strtolower($configuredDomain)
            : strtolower($this->request->getUri()->getHost());
        $sessionHash = hash('sha256', (string)$session->id());
        $statement = Configure::read('CakeTezos.siwt.statement');
        $statement = is_string($statement) ? $statement : '';

        $challenge = (new ChallengeService())->create([
            'action' => $action,
            'network' => $networkName,
            'domain' => $domain,
            'session' => $sessionHash,
            'statement' => $statement,
        ]);
        $network = is_string($networkName) ? Network::tryFrom($networkName) : null;

        $body = json_encode([
            'nonce' => $challenge['nonce'],
            'issuedAt' => $challenge['issuedAt'],
            'expirationTime' => $challenge['expirationTime'],
            'action' => $action,
            'domain' => $domain,
            'chainId' => $network?->networkId(),
        ], JSON_UNESCAPED_SLASHES) ?: '{}';

        return $this->response
            ->withType('application/json')
            ->withHeader('Cache-Control', 'no-store')
            ->withStringBody($body);
    }
}
