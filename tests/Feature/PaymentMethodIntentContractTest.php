<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Lunar\Checkout\Contracts\PaymentMethodRegistry;
use Lunar\Checkout\Exceptions\PaymentMethodMisconfiguredException;
use Lunar\Checkout\PaymentMethods\AbstractPaymentMethod;
use Lunar\Checkout\PaymentMethods\Offline;
use Lunar\Core\Contracts\ReconcilesPaymentIntents;
use Lunar\Core\DataObjects\PaymentIntentSnapshot;
use Lunar\Core\DataObjects\PaymentRefund;
use Lunar\Core\DataObjects\PriceValue;
use Lunar\Core\Facades\Payments;
use Lunar\Core\Models\Cart;
use Lunar\Core\PaymentTypes\OfflinePayment;
use Lunar\Tests\Checkout\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/**
 * A gateway that takes money against an intent but cannot report on it, so
 * nothing could verify what a session's intent actually captured.
 */
class UnreportableIntentGateway extends OfflinePayment {}

class ReportableIntentGateway extends OfflinePayment implements ReconcilesPaymentIntents
{
    public function fetchIntent(Cart $cart, string $reference): ?PaymentIntentSnapshot
    {
        return null;
    }

    public function voidIntent(Cart $cart, string $reference): void {}

    public function refundIntent(Cart $cart, string $reference, PriceValue $amount, string $idempotencyKey): PaymentRefund
    {
        return new PaymentRefund(success: true, reference: 'refund_'.$reference);
    }
}

class ContractTestMethod extends AbstractPaymentMethod
{
    public static string $driver = 'unreportable';

    /** How often the registry asked whether this method takes an intent. */
    public static int $intentChecks = 0;

    public function handle(): string
    {
        return 'contract-card';
    }

    public function requiresIntent(): bool
    {
        static::$intentChecks++;

        return true;
    }

    public function label(): string
    {
        return 'Card';
    }

    public function driver(): string
    {
        return static::$driver;
    }

    public function component(): string
    {
        return 'stripe-card';
    }
}

beforeEach(function () {
    ContractTestMethod::$driver = 'unreportable';
    ContractTestMethod::$intentChecks = 0;

    Payments::extend('unreportable', fn () => app(UnreportableIntentGateway::class));
    Payments::extend('reportable', fn () => app(ReportableIntentGateway::class));
});

it('refuses an intent method whose driver cannot report on its intents', function () {
    app(PaymentMethodRegistry::class)->add(ContractTestMethod::class);

    expect(fn () => app(PaymentMethodRegistry::class)->all())->toThrow(
        PaymentMethodMisconfiguredException::class,
        'Payment method [contract-card] requires a payment intent, but its driver [unreportable] does not implement '.ReconcilesPaymentIntents::class.'.',
    );
});

it('refuses an intent method whose driver is not registered', function () {
    ContractTestMethod::$driver = 'missing';
    app(PaymentMethodRegistry::class)->add(ContractTestMethod::class);

    expect(fn () => app(PaymentMethodRegistry::class)->all())->toThrow(
        PaymentMethodMisconfiguredException::class,
        'Payment method [contract-card] requires a payment intent, but its driver [missing] could not be resolved.',
    );
});

it('accepts an intent method whose driver reports on its intents', function () {
    ContractTestMethod::$driver = 'reportable';
    app(PaymentMethodRegistry::class)->add(ContractTestMethod::class);

    expect(app(PaymentMethodRegistry::class)->all())->toHaveCount(1);
});

it('accepts a method that takes no intent whatever its driver', function () {
    app(PaymentMethodRegistry::class)
        ->add(Offline::class)
        ->add(new class extends Offline
        {
            public function handle(): string
            {
                return 'invoice';
            }

            public function driver(): string
            {
                return 'unreportable';
            }
        });

    expect(app(PaymentMethodRegistry::class)->all())->toHaveCount(2);
});

it('checks the driver contract once, and again after a method is added', function () {
    ContractTestMethod::$driver = 'reportable';
    $registry = app(PaymentMethodRegistry::class)->add(ContractTestMethod::class);

    $registry->all();
    $registry->all();

    expect(ContractTestMethod::$intentChecks)->toBe(1);

    $registry->add(Offline::class);
    $registry->all();

    expect(ContractTestMethod::$intentChecks)->toBe(2);
});

it('keeps refusing a misconfigured registry on every resolution', function () {
    $registry = app(PaymentMethodRegistry::class)->add(ContractTestMethod::class);

    expect(fn () => $registry->all())->toThrow(PaymentMethodMisconfiguredException::class)
        ->and(fn () => $registry->all())->toThrow(PaymentMethodMisconfiguredException::class);
});
