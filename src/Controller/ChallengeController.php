<?php
declare(strict_types=1);

namespace CakeTezos\Controller;

use Cake\Core\Configure;
use Cake\Event\EventInterface;
use Cake\Http\Exception\BadRequestException;
use Cake\Http\Response;
use CakeTezos\Domain\Network;
use CakeTezos\Service\ChallengeService;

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

        $networkName = $this->request->getSession()->read('CakeTezos.Network')
            ?? Configure::read('CakeTezos.defaultNetwork')
            ?? Network::Local->value;
        $domain = $this->request->getUri()->getHost();

        $challenge = (new ChallengeService())->create([
            'action' => $action,
            'network' => (string)$networkName,
            'domain' => $domain,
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
