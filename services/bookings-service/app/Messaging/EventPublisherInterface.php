<?php

namespace App\Messaging;

interface EventPublisherInterface
{
    /**
     * @param  array<string, mixed>  $envelope
     */
    public function publishEnvelope(string $routingKey, array $envelope): void;
}
