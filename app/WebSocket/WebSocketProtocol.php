<?php

namespace App\WebSocket;

use Workerman\Connection\TcpConnection;

interface WebSocketProtocol
{
    public function onOpen(TcpConnection $connection): void;

    public function onMessage(TcpConnection $connection, string $data): void;

    public function onClose(TcpConnection $connection): void;

    /** @return array<string, callable(string): void> */
    public function subscriptions(): array;
}
