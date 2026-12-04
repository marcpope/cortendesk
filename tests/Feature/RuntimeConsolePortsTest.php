<?php

use App\Contracts\IdServerConsole;
use App\Contracts\RelayConsole;
use App\Providers\AppServiceProvider;

/*
| hbbs answers its runtime console on the NAT-test port, one below its own,
| and hbbr on its own port. Both follow CORTENDESK_HBBS_PORT and
| CORTENDESK_HBBR_PORT, so relay limits, ID release and the advertised relay
| list keep working when the bundled server runs on other ports.
*/

beforeEach(function () {
    // TestCase swaps in a console that is always down; put the real bindings back.
    (new AppServiceProvider($this->app))->register();
});

function consolePort(object $console): int
{
    return (new ReflectionProperty($console, 'port'))->getValue($console);
}

it('reaches the runtime consoles on the upstream ports by default', function () {
    expect(consolePort(app(IdServerConsole::class)))->toBe(21115)
        ->and(consolePort(app(RelayConsole::class)))->toBe(21117);
});

it('reaches the runtime consoles on the configured ports', function () {
    config(['cortendesk.hbbs_port' => 11245, 'cortendesk.hbbr_port' => 11246]);

    expect(consolePort(app(IdServerConsole::class)))->toBe(11244)
        ->and(consolePort(app(RelayConsole::class)))->toBe(11246);
});
