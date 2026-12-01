<?php

namespace App\Providers;

use App\Services\Presence\StaffPresenceMonitor;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Laravel\Reverb\Events\MessageReceived;
use React\EventLoop\Loop;

class StaffBroadcastServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(StaffPresenceMonitor::class);
    }

    public function boot(): void
    {
        require base_path('routes/channels.php');

        Event::listen(MessageReceived::class, fn (MessageReceived $event) => app(StaffPresenceMonitor::class)->received($event));
        Event::listen(CommandStarting::class, function (CommandStarting $event): void {
            if ($event->command === 'reverb:start') {
                Loop::addPeriodicTimer(5, function (): void {
                    try {
                        app(StaffPresenceMonitor::class)->tick();
                    } catch (\Throwable $exception) {
                        report($exception);
                    }
                });
            }
        });
    }
}
