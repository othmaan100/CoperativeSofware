<?php

namespace App\Providers;

use Illuminate\Support\Facades\Blade;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     *
     * Listener wiring lives entirely in app/Listeners via Laravel's default
     * event auto-discovery (each listener's handle(SomeEvent $event) method
     * signature is enough) — do not also register them here with
     * Event::listen(), or every dispatch fires the listener twice.
     */
    public function boot(): void
    {
        // @serial($items) prints a list row's S/N inside a @foreach/@forelse,
        // continuing across pages when $items is paginated.
        Blade::directive('serial', fn (string $items) => '<?php echo e(\App\Support\Serial::no($loop, '.($items !== '' ? $items : 'null').')); ?>');
    }
}
