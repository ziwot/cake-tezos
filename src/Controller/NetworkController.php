<?php
declare(strict_types=1);

namespace CakeTezos\Controller;

use Cake\Event\EventInterface;
use Cake\Http\Exception\BadRequestException;
use CakeTezos\Domain\Network;

/**
 * Network Controller
 */
class NetworkController extends AppController
{
    protected ?string $defaultTable = '';

    /**
     * @param \Cake\Event\EventInterface<\Cake\Controller\Controller> $event
     * @return void
     */
    public function beforeFilter(EventInterface $event): void
    {
        parent::beforeFilter($event);

        $this->Authentication->allowUnauthenticated(['select']);
    }

    /**
     * @return \Cake\Http\Response|null|void
     */
    public function select()
    {
        if ($this->request->is('post')) {
            $network = $this->request->getData('network');
            if (!is_string($network) || Network::tryFrom($network) === null) {
                throw new BadRequestException('Invalid network.');
            }

            $this->request->getSession()->write('CakeTezos.Network', $network);

            return $this->redirect($this->referer());
        }
    }
}
