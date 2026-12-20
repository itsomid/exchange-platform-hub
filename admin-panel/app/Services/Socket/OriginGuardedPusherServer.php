<?php

namespace App\Services\Socket;

use Laravel\Reverb\Contracts\Connection;
use Laravel\Reverb\Protocols\Pusher\Exceptions\InvalidOrigin;
use Laravel\Reverb\Protocols\Pusher\Server;

/**
 * Reverb answers a disallowed origin with error 4009 but leaves the socket open,
 * so a client that ignores the error can still subscribe. This closes the socket.
 */
class OriginGuardedPusherServer extends Server
{
    public function open(Connection $connection): void
    {
        parent::open($connection);

        if (! $this->originIsAllowed($connection)) {
            $connection->disconnect();
        }
    }

    public function message(Connection $from, string $message): void
    {
        if (! $this->originIsAllowed($from)) {
            $from->disconnect();

            return;
        }

        parent::message($from, $message);
    }

    private function originIsAllowed(Connection $connection): bool
    {
        try {
            $this->verifyOrigin($connection);

            return true;
        } catch (InvalidOrigin) {
            return false;
        }
    }
}
