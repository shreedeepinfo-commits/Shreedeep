<?php

namespace Tests\Concerns;

/** Monthly rates with every plan and cycle on sale, for tests of the payment mechanics (not of today's price list). */
trait SellsMonthlyPlans
{
    /** @param array<string, array<string, int>> $rates plan => cycle => rupees per month */
    protected function sellMonthlyPlans(array $rates = []): void
    {
        foreach (array_keys(config('billing.cycles')) as $cycle) {
            config(["billing.cycles.{$cycle}.offered" => true]);
        }
        foreach (array_keys(config('billing.plans')) as $plan) {
            config(["billing.plans.{$plan}.offered" => true, "billing.plans.{$plan}.totals" => [], "billing.plans.{$plan}.rates" => $rates[$plan] ?? []]);
        }
    }
}
