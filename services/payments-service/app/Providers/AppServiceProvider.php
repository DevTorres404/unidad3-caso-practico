<?php
namespace App\Providers;
use Illuminate\Support\ServiceProvider;
use App\Clients\{BookingClientInterface, HttpBookingClient};
use App\Messaging\{EventPublisherInterface, RabbitMqEventPublisher};
class AppServiceProvider extends ServiceProvider {
    public function register(): void {
        $this->app->bind(BookingClientInterface::class, HttpBookingClient::class);
        $this->app->bind(EventPublisherInterface::class, RabbitMqEventPublisher::class);
    }
    public function boot(): void {}
}
