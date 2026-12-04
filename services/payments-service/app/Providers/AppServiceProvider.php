<?php

namespace App\Providers;

use App\Clients\BookingClientInterface;
use App\Clients\HttpBookingClient;
use App\Messaging\EventPublisherInterface;
use App\Messaging\RabbitMqEventPublisher;
use App\Tenancy\TenantContext;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(TenantContext::class);
        $this->app->bind(BookingClientInterface::class, HttpBookingClient::class);
        $this->app->bind(EventPublisherInterface::class, RabbitMqEventPublisher::class);
    }

    public function boot(): void
    {
        Event::listen(TransactionBeginning::class, function (TransactionBeginning $event): void {
            if ($event->connection->getDriverName() !== 'pgsql') {
                return;
            }

            $tenantId = app(TenantContext::class)->id();
            if ($tenantId !== null) {
                $event->connection->select("SELECT set_config('app.current_tenant_id', ?, true)", [$tenantId]);
            }
        });
    }
}
