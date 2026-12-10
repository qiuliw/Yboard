<?php

namespace Plugin\IpExits;

use App\Services\Plugin\AbstractPlugin;
use Illuminate\Console\Scheduling\Schedule;
use Plugin\IpExits\Services\FulfillmentService;
use Plugin\IpExits\Services\PlanFulfillmentSettings;
use Plugin\IpExits\Services\SubscriptionVisibility;

class Plugin extends AbstractPlugin
{
    public function boot(): void
    {
        $visibility = app(SubscriptionVisibility::class);
        $this->filter('server.subscription.candidates', $visibility->servers(...));
        $this->filter('server.users.granted_ids', $visibility->userIds(...));
        $this->filter('client.subscribe.protocol', $visibility->protocol(...));
        $this->filter('client.subscribe.response', $visibility->includeSharedProxies(...));
        $settings = app(PlanFulfillmentSettings::class);
        $this->filter('admin.plan.fetch', $settings->populate(...));
        $this->filter('admin.plan.save.rules', $settings->rules(...));
        $this->listen('admin.plan.saved', $settings->save(...));
        $fulfillment = app(FulfillmentService::class);
        $this->listen('order.create.after', $fulfillment->reserveOrder(...));
        $this->listen('order.cancel.before', $fulfillment->releaseUnpaidOrder(...));
        $this->listen('order.open.completed', $fulfillment->queuePaidOrder(...));
    }

    public function schedule(Schedule $schedule): void
    {
        $schedule->call(app(FulfillmentService::class)->sweep(...))
            ->name('ip-exits:fulfillment')
            ->everyMinute()
            ->onOneServer()
            ->withoutOverlapping(5);
    }
}
