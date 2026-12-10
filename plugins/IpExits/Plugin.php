<?php

namespace Plugin\IpExits;

use App\Exceptions\ApiException;
use App\Models\Plan;
use App\Models\User;
use App\Services\Plugin\AbstractPlugin;
use Illuminate\Console\Scheduling\Schedule;
use Plugin\IpExits\Models\PlanOption;
use Plugin\IpExits\Services\FulfillmentService;
use Plugin\IpExits\Services\PlanFulfillmentSettings;
use Plugin\IpExits\Services\SubscriptionVisibility;
use Plugin\RealName\Services\RealNameService;

class Plugin extends AbstractPlugin
{
    public function boot(): void
    {
        $visibility = app(SubscriptionVisibility::class);
        $this->filter('server.subscription.candidates', $visibility->servers(...));
        $this->filter('server.users.granted_ids', $visibility->userIds(...));
        $this->filter('client.subscribe.protocol', $visibility->protocol(...));
        $settings = app(PlanFulfillmentSettings::class);
        $this->filter('admin.plan.fetch', $settings->populate(...));
        $this->filter('admin.plan.save.rules', $settings->rules(...));
        $this->listen('admin.plan.saved', $settings->save(...));
        $fulfillment = app(FulfillmentService::class);
        $this->listen('order.create.before', $this->verifyBuyer(...));
        $this->listen('order.create.after', $fulfillment->reserveOrder(...));
        $this->listen('order.cancel.before', $fulfillment->releaseUnpaidOrder(...));
        $this->listen('order.open.completed', $fulfillment->queuePaidOrder(...));
    }

    public function verifyBuyer(array $purchase): void
    {
        /** @var User $user */
        /** @var Plan $plan */
        [$user, $plan] = $purchase;
        if ($this->getConfig('require_real_name', false)
            && PlanOption::find($plan->id)?->fulfillmentPolicy
            && !RealNameService::statusForUser($user->id)['verified']) {
            throw new ApiException('购买独享 IP 前请先实名认证', 403, ['reason' => 'real_name_required']);
        }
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
