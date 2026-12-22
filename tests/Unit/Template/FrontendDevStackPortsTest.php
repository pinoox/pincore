<?php

use Pinoox\Component\Template\Frontend\FrontendDevStack;

afterEach(function () {
    putenv('PINOOX_VITE_PORTS');
});

it('parses PINOOX_VITE_PORTS and allocates configured preferred Vite ports', function () {
    putenv('PINOOX_VITE_PORTS=com_test_a:5481,com_test_b:5482');

    expect(FrontendDevStack::envPreferredPorts())->toBe([
        'com_test_a' => 5481,
        'com_test_b' => 5482,
    ]);

    $allocated = FrontendDevStack::allocateVitePorts([
        ['package' => 'com_test_a', 'theme' => 'default', 'config' => []],
        ['package' => 'com_test_b', 'theme' => 'default', 'config' => []],
    ]);

    expect($allocated)->toBe([5481, 5482]);
});
