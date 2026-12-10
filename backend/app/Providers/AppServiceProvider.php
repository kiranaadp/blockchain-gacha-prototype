<?php

namespace App\Providers;

use App\Contracts\BlockchainRelayer;
use App\Contracts\MqttPublisher;
use App\Services\PhpMqttPublisher;
use App\Services\ViemBlockchainRelayer;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(MqttPublisher::class, PhpMqttPublisher::class);
        $this->app->bind(BlockchainRelayer::class, ViemBlockchainRelayer::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
