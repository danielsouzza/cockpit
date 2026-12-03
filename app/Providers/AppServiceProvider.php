<?php

namespace App\Providers;

use App\Domain\Assistant\Channels\ChannelRegistry;
use App\Domain\Assistant\Channels\ForwardReplyToChannels;
use App\Domain\Assistant\Channels\SendApprovalToChannels;
use App\Domain\Assistant\Telegram\TelegramChannel;
use App\Domain\Assistant\WhatsApp\WhatsAppChannel;
use App\Events\ApprovalChanged;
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
        // Canais do assistente (app/Domain/Assistant/Channels): um canal novo
        // entra nesta lista.
        $this->app->tag([WhatsAppChannel::class, TelegramChannel::class], ChannelRegistry::TAG);
        $this->app->singleton(ChannelRegistry::class, fn ($app) => new ChannelRegistry($app->tagged(ChannelRegistry::TAG)));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Vite::prefetch(concurrency: 3);

        Event::listen(AssistantReplied::class, ForwardReplyToChannels::class);
        Event::listen(ApprovalChanged::class, SendApprovalToChannels::class);
    }
}
