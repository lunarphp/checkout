<?php

namespace Lunar\Checkout\Exceptions;

use LogicException;

/**
 * A registered payment method cannot be used as declared: one that takes an
 * intent must name a driver the checkout can ask about that intent, or no
 * completion could verify the money it captured (spec 0010 §F).
 */
class PaymentMethodMisconfiguredException extends LogicException {}
