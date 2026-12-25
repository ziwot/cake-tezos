<?php

$routes->plugin(
    'CakeTezos',
    function ($routes): void {
        $routes->get(
            '/challenge',
            ['controller' => 'Challenge', 'action' => 'index'],
        );

        // SIWT expects a 'signin' endpoint
        $routes->post(
            '/signin',
            ['controller' => 'Wallet', 'action' => 'login'],
        );
        $routes->post(
            '/logout',
            ['controller' => 'Wallet', 'action' => 'logout'],
        );

        $routes->post(
            '/network',
            ['controller' => 'Network', 'action' => 'select'],
        );

        $routes->post(
            '/refresh-balance',
            ['controller' => 'Wallet', 'action' => 'refreshBalance'],
        );
    },
);
