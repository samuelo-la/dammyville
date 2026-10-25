<?php

namespace App\Providers;

use App\Contracts\PaymentGateway;
use App\Services\Payments\FakePaymentGateway;
use Illuminate\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use LogicException;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(PaymentGateway::class, function (Application $app): PaymentGateway {
            $driver = (string) config('payment.driver', 'none');

            if ($driver === 'fake' && $app->environment(['local', 'testing'])) {
                return $app->make(FakePaymentGateway::class);
            }

            throw new LogicException('No permitted payment gateway is configured.');
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
