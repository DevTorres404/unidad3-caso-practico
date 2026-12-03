<?php

namespace App\Providers;

use App\Clients\AvailabilityClientInterface;
use App\Clients\HttpAvailabilityClient;
use App\Messaging\EventPublisherInterface;
use App\Messaging\RabbitMqEventPublisher;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(AvailabilityClientInterface::class, HttpAvailabilityClient::class);
        $this->app->bind(EventPublisherInterface::class, RabbitMqEventPublisher::class);
    }

    public function boot(): void
    {
        //
    }
}
