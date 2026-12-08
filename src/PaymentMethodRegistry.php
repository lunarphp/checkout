<?php

namespace Lunar\Checkout;

use Illuminate\Contracts\Container\Container;
use InvalidArgumentException;
use Lunar\Checkout\Contracts\ExclusivePaymentMethod;
use Lunar\Checkout\Contracts\ExplainsUnavailability;
use Lunar\Checkout\Contracts\PaymentMethod;
use Lunar\Checkout\Contracts\PaymentMethodRegistry as PaymentMethodRegistryContract;
use Lunar\Checkout\Exceptions\PaymentMethodMisconfiguredException;
use Lunar\Core\Contracts\ReconcilesPaymentIntents;
use Lunar\Core\Managers\PaymentManager;
use Lunar\Core\Models\Cart;

/**
 * Holds the payment methods a store has enabled (spec 0002 §B). Core ships
 * none — a gateway package or the host app registers methods in a provider's
 * boot(). With nothing registered the payment region projects empty and the
 * checkout reports not-placeable; core stays gateway-free.
 *
 * A method that takes an intent is checked when the registry first resolves
 * it, not when it is added: add() runs in some provider's boot(), and the
 * gateway driver it names may be extended by a provider that boots later.
 * One misconfigured method fails the whole registry on purpose: checkout then
 * renders its unavailable state rather than quietly trading without a card
 * method the store configured.
 */
class PaymentMethodRegistry implements PaymentMethodRegistryContract
{
    /** @var array<int, class-string<PaymentMethod>|PaymentMethod> */
    private array $methods = [];

    /**
     * Whether every registered method has passed ensureVerifiable(). Reset by
     * add(), so a method registered later is still checked. A failed check
     * leaves it false: a misconfigured store keeps failing loudly.
     */
    private bool $verified = false;

    public function __construct(
        private readonly Container $container,
    ) {}

    public function add(string|PaymentMethod $method): static
    {
        $this->methods[] = $method;
        $this->verified = false;

        return $this;
    }

    public function all(): array
    {
        $resolved = [];

        foreach ($this->methods as $method) {
            $instance = $this->resolve($method);
            $handle = $instance->handle();

            if (! $this->verified) {
                $this->ensureVerifiable($instance);
            }

            if (isset($resolved[$handle])) {
                throw new InvalidArgumentException("Duplicate payment method handle [{$handle}].");
            }

            $resolved[$handle] = $instance;
        }

        $this->verified = true;

        return array_values($resolved);
    }

    public function availableFor(Cart $cart): array
    {
        $available = array_values(array_filter(
            $this->all(),
            fn (PaymentMethod $method): bool => $method->isAvailable($cart),
        ));

        $exclusive = array_values(array_filter(
            $available,
            fn (PaymentMethod $method): bool => $method instanceof ExclusivePaymentMethod,
        ));

        return $exclusive !== [] ? $exclusive : $available;
    }

    public function unavailableReasons(Cart $cart): array
    {
        $reasons = [];

        foreach ($this->all() as $method) {
            if (! $method instanceof ExplainsUnavailability || $method->isAvailable($cart)) {
                continue;
            }

            $reason = $method->unavailableReason($cart);

            if ($reason !== null) {
                $reasons[$method->handle()] = $reason;
            }
        }

        return $reasons;
    }

    public function get(string $handle): ?PaymentMethod
    {
        foreach ($this->all() as $method) {
            if ($method->handle() === $handle) {
                return $method;
            }
        }

        return null;
    }

    /**
     * A method that takes an intent must name a driver that can report on
     * it: every completion checks the intent's captured amount against the
     * pinned total, and an intent nothing can read would leave its session
     * pinned for good.
     *
     * @throws PaymentMethodMisconfiguredException
     */
    private function ensureVerifiable(PaymentMethod $method): void
    {
        if (! $method->requiresIntent()) {
            return;
        }

        $prefix = "Payment method [{$method->handle()}] requires a payment intent, but its driver [{$method->driver()}]";

        try {
            $driver = $this->container->make(PaymentManager::class)->driver($method->driver());
        } catch (InvalidArgumentException $e) {
            throw new PaymentMethodMisconfiguredException("{$prefix} could not be resolved.", previous: $e);
        }

        if (! $driver instanceof ReconcilesPaymentIntents) {
            throw new PaymentMethodMisconfiguredException($prefix.' does not implement '.ReconcilesPaymentIntents::class.'.');
        }
    }

    /**
     * @param  class-string<PaymentMethod>|PaymentMethod  $method
     */
    private function resolve(string|PaymentMethod $method): PaymentMethod
    {
        return is_string($method) ? $this->container->make($method) : $method;
    }
}
