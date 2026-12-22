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
        $this->filter('client.subscribe.protocol', $visibility->useNativeTemplate(...));
        $this->filter('client.subscribe.response', $visibility->includeManagedGroups(...));
        $settings = app(PlanFulfillmentSettings::class);
        $this->filter('public.plan.fetch', $settings->populatePublic(...));
        $this->filter('admin.plan.fetch', $settings->populate(...));
        $this->filter('admin.plan.save.rules', $settings->rules(...));
        $this->filter('order.create.base_price', $settings->basePrice(...));
        $this->listen('admin.plan.saved', $settings->save(...));
        $fulfillment = app(FulfillmentService::class);
        $this->listen('order.create.options', fn (array $payload) => $fulfillment->reserveOrder(
            $payload[0], $payload[1]['ip_country'] ?? null,
        ));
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
