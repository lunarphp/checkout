<?php

namespace Lunar\Tests\Checkout\Utils;

use Lunar\Core\Contracts\ReconcilesPaymentIntents;
use Lunar\Core\PaymentTypes\OfflinePayment;

/**
 * Core's offline payment type, standing in as the driver of a test method
 * that takes an intent. Such a method must name a driver the checkout can
 * ask about its intent; this one is asked and never knows.
 */
class IntentCapableOfflinePayment extends OfflinePayment implements ReconcilesPaymentIntents
{
    use WithoutIntentReconciliation;

    public const DRIVER = 'intent-offline';
}
