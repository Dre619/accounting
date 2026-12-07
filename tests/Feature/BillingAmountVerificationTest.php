<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPlan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Both the reference and the plan are chosen by the browser, so confirming that
 * *a* payment succeeded is not enough — the amount Lenco actually received has to
 * match what the chosen plan costs.
 */
class BillingAmountVerificationTest extends TestCase
{
    use RefreshDatabase;

    /** @return array{0: User, 1: SubscriptionPlan} */
    private function userOnCompany(): array
    {
        $user = User::factory()->create();

        $company = Company::create([
            'user_id' => $user->id,
            'name' => 'Test Co',
            'currency' => 'ZMW',
            'trial_ends_at' => now()->subMonth(),
        ]);

        $user->forceFill(['current_company_id' => $company->id])->save();

        $plan = SubscriptionPlan::create([
            'name' => 'Premium',
            'slug' => 'premium',
            'description' => 'The expensive one',
            'price_monthly' => 500.00,
            'price_annual' => 5_000.00,
            'max_users' => 10,
            'sort_order' => 1,
            'features' => ['Everything'],
            'is_active' => true,
        ]);

        return [$user, $plan];
    }

    private function fakeLenco(float $amount, string $currency = 'ZMW', string $status = 'successful'): void
    {
        Http::fake(['*/collections/status/*' => Http::response([
            'status' => true,
            'data' => ['status' => $status, 'amount' => $amount, 'currency' => $currency],
        ])]);
    }

    public function test_a_payment_for_the_full_amount_activates_the_subscription(): void
    {
        [$user, $plan] = $this->userOnCompany();
        $this->fakeLenco(5_000.00);

        $this->actingAs($user)->post(route('billing.verify-online'), [
            'plan_id' => $plan->id,
            'cycle' => 'annual',
            'months' => 12,
            'reference' => 'CLO-genuine',
        ])->assertSessionHasNoErrors();

        $this->assertDatabaseHas('subscription_payments', [
            'reference' => 'CLO-genuine',
            'amount' => 5_000.00,
        ]);
    }

    public function test_a_one_kwacha_payment_cannot_buy_the_premium_plan(): void
    {
        [$user, $plan] = $this->userOnCompany();

        // A genuine, successful Lenco transaction — for one kwacha.
        $this->fakeLenco(1.00);

        $this->actingAs($user)->post(route('billing.verify-online'), [
            'plan_id' => $plan->id,
            'cycle' => 'annual',
            'months' => 12,
            'reference' => 'CLO-underpaid',
        ])->assertSessionHasErrors('reference');

        $this->assertDatabaseCount('subscription_payments', 0);
        $this->assertDatabaseCount('subscriptions', 0);
    }

    public function test_the_browser_cannot_declare_what_it_paid(): void
    {
        [$user, $plan] = $this->userOnCompany();
        $this->fakeLenco(1.00);

        // Claiming the full amount in the request must change nothing: the price is
        // worked out on the server and checked against Lenco.
        $this->actingAs($user)->post(route('billing.verify-online'), [
            'plan_id' => $plan->id,
            'cycle' => 'annual',
            'months' => 12,
            'reference' => 'CLO-liar',
            'amount' => 5_000.00,
        ])->assertSessionHasErrors('reference');

        $this->assertDatabaseCount('subscription_payments', 0);
    }

    public function test_a_payment_in_another_currency_is_refused(): void
    {
        [$user, $plan] = $this->userOnCompany();

        // 5,000 of a stronger currency is not 5,000 kwacha.
        $this->fakeLenco(5_000.00, 'NGN');

        $this->actingAs($user)->post(route('billing.verify-online'), [
            'plan_id' => $plan->id,
            'cycle' => 'annual',
            'months' => 12,
            'reference' => 'CLO-wrong-currency',
        ])->assertSessionHasErrors('reference');

        $this->assertDatabaseCount('subscription_payments', 0);
    }

    public function test_paying_for_one_month_does_not_buy_three(): void
    {
        [$user, $plan] = $this->userOnCompany();

        // Three months at 500 is 1,500.
        $this->fakeLenco(500.00);

        $this->actingAs($user)->post(route('billing.verify-online'), [
            'plan_id' => $plan->id,
            'cycle' => 'monthly',
            'months' => 3,
            'reference' => 'CLO-one-month',
        ])->assertSessionHasErrors('reference');

        $this->assertDatabaseCount('subscription_payments', 0);
    }

    public function test_monthly_payments_are_priced_by_the_number_of_months(): void
    {
        [$user, $plan] = $this->userOnCompany();
        $this->fakeLenco(1_500.00);

        $this->actingAs($user)->post(route('billing.verify-online'), [
            'plan_id' => $plan->id,
            'cycle' => 'monthly',
            'months' => 3,
            'reference' => 'CLO-three-months',
        ])->assertSessionHasNoErrors();

        $this->assertDatabaseHas('subscription_payments', [
            'reference' => 'CLO-three-months',
            'amount' => 1_500.00,
        ]);
    }

    public function test_a_reference_cannot_be_used_twice(): void
    {
        [$user, $plan] = $this->userOnCompany();
        $this->fakeLenco(5_000.00);

        $payload = [
            'plan_id' => $plan->id,
            'cycle' => 'annual',
            'months' => 12,
            'reference' => 'CLO-reused',
        ];

        $this->actingAs($user)->post(route('billing.verify-online'), $payload)->assertSessionHasNoErrors();
        $this->actingAs($user)->post(route('billing.verify-online'), $payload)->assertSessionHasErrors('reference');

        $this->assertDatabaseCount('subscription_payments', 1);
    }

    public function test_an_unsuccessful_transaction_is_refused(): void
    {
        [$user, $plan] = $this->userOnCompany();
        $this->fakeLenco(5_000.00, 'ZMW', 'failed');

        $this->actingAs($user)->post(route('billing.verify-online'), [
            'plan_id' => $plan->id,
            'cycle' => 'annual',
            'months' => 12,
            'reference' => 'CLO-failed',
        ])->assertSessionHasErrors('reference');

        $this->assertDatabaseCount('subscription_payments', 0);
    }
}
