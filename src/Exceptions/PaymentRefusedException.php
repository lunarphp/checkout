<?php

namespace Lunar\Checkout\Exceptions;

use RuntimeException;

/**
 * The gateway's authorize() refused the captured payment at completion, for
 * example because the intent's amount does not match the order (spec 0002
 * §E). Unlike {@see PaymentRecordingException} this is the gateway's verdict
 * on the money, not missing evidence: the completion rolls back and the
 * money goes back (spec 0010 §E.2).
 */
class PaymentRefusedException extends RuntimeException {}
