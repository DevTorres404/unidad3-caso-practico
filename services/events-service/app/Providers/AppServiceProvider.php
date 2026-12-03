<?php

namespace App\Providers;

use App\Messaging\EventPublisherInterface;
use App\Messaging\RabbitMqEventPublisher;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(EventPublisherInterface::class, RabbitMqEventPublisher::class);
    }

    public function boot(): void
    {
        //
    }
}
