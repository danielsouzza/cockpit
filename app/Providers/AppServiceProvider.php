<?php

namespace App\Providers;

use App\Domain\Assistant\WhatsApp\ForwardReplyToWhatsApp;
use App\Events\AssistantReplied;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Vite;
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
     */
    public function boot(): void
    {
        Vite::prefetch(concurrency: 3);

        Event::listen(AssistantReplied::class, ForwardReplyToWhatsApp::class);
    }
}
