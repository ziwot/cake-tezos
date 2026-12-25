<?php
declare(strict_types=1);

namespace CakeTezos\Test\TestCase\Controller\Component;

use Authentication\Identity;
use Cake\Controller\ComponentRegistry;
use Cake\Controller\Controller;
use Cake\Core\Configure;
use Cake\Http\ServerRequest;
use Cake\TestSuite\TestCase;
use CakeTezos\Controller\Component\TokenGateComponent;
use CakeTezos\Domain\Network;
use CakeTezos\Test\Service\TokenOwnershipTestStub;

class TokenGateComponentTest extends TestCase
{
    /**
     * @return void
     */
    protected function tearDown(): void
    {
        Configure::delete('CakeTezos.tokenGates');

        parent::tearDown();
    }

    /**
     * @return void
     */
    public function testCanAccessUsesConfiguredGateNetwork(): void
    {
        Configure::write('CakeTezos.tokenGates', [
            'holders' => ['network' => 'mainnet'],
        ]);
        $request = new ServerRequest(['url' => '/']);
        $request = $request->withAttribute(
            'identity',
            new Identity(['address' => 'tz1VSUr8wwNhLAzempoch5d6hLRiTh8Cjcjb']),
        );
        $request->getSession()->write('CakeTezos.Network', 'shadownet');

        $controller = new Controller($request);
        $component = new TokenGateComponent(new ComponentRegistry($controller));
        $stub = new TokenOwnershipTestStub(true);
        $component->setOwnership($stub);

        $this->assertTrue($component->canAccess('holders'));
        $this->assertSame(Network::Mainnet, $stub->lastNetwork);
    }

    /**
     * @return void
     */
    public function testCanAccessWithoutIdentityIsDenied(): void
    {
        $request = new ServerRequest(['url' => '/']);
        $request->getSession()->write('CakeTezos.Network', 'mainnet');

        $controller = new Controller($request);
        $component = new TokenGateComponent(new ComponentRegistry($controller));
        $component->setOwnership(new TokenOwnershipTestStub(true));

        $this->assertFalse($component->canAccess('holders'));
    }
}
