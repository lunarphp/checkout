<?php

namespace Lunar\Checkout\Drivers;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Validation\ValidationException;
use Lunar\Checkout\Contracts\Actions\CreatesCheckoutSession;
use Lunar\Checkout\Contracts\Actions\InvalidatesCheckoutSession;
use Lunar\Checkout\Contracts\Actions\SetsFulfilment;
use Lunar\Checkout\Contracts\Actions\SyncsCheckoutSession;
use Lunar\Checkout\DataObjects\CartSnapshot;
use Lunar\Checkout\DataObjects\CheckoutAddress;
use Lunar\Checkout\DataTypes\PickupLocation;
use Lunar\Checkout\Events\BillingAddressStored;
use Lunar\Checkout\Events\CheckoutCompletionFailed;
use Lunar\Checkout\Events\CheckoutPaymentConfirmationFailed;
use Lunar\Checkout\Events\CheckoutSessionCompleted;
use Lunar\Checkout\Events\CouponApplied;
use Lunar\Checkout\Events\CouponRemoved;
use Lunar\Checkout\Events\CustomerAssociated;
use Lunar\Checkout\Events\FulfilmentSet;
use Lunar\Checkout\Events\OrderPlacing;
use Lunar\Checkout\Events\PickupLocationSet;
use Lunar\Checkout\Events\ShippingAddressStored;
use Lunar\Checkout\Events\ShippingOptionSet;
use Lunar\Checkout\Exceptions\CheckoutSessionConflictException;
use Lunar\Checkout\Exceptions\CheckoutSessionNotOperableException;
use Lunar\Checkout\Exceptions\PaymentConfirmationException;
use Lunar\Checkout\Exceptions\PaymentRecordingException;
use Lunar\Checkout\Exceptions\PaymentRefusedException;
use Lunar\Checkout\Models\CheckoutSession;
use Lunar\Checkout\States\CheckoutSession\Completed;
use Lunar\Checkout\States\CheckoutSession\Open;
use Lunar\Checkout\States\CheckoutSession\PaymentProcessing;
use Lunar\Checkout\Support\PaymentIntentGateway;
use Lunar\Checkout\Support\PickupLocations;
use Lunar\Core\Contracts\Purchasable;
use Lunar\Core\Contracts\ShippingManifest;
use Lunar\Core\Drivers\FulfilmentMethods\Pickup;
use Lunar\Core\Drivers\FulfilmentMethods\Shipping;
use Lunar\Core\Enums\PaymentTerms;
use Lunar\Core\Managers\DiscountManager;
use Lunar\Core\Models\Cart;
use Lunar\Core\Models\CartAddress;
use Lunar\Core\Models\Channel;
use Lunar\Core\Models\Country;
use Lunar\Core\Models\Location;
use Lunar\Core\Models\Order;
use Lunar\Core\Models\ProductVariant;
use Lunar\Core\PaymentTypes\AbstractPayment;

/**
 * The default checkout driver — ingests a Lunar {@see Cart} into a session,
 * mediates every cart read/write while the session is `Open`, and finalises it
 * into a Lunar order under the spec 0010 integrity model (driver-owned
 * fingerprint, guarded sync, pay-boundary pin, completion re-verify).
 */
class LunarCheckoutDriver extends AbstractCheckoutDriver
{
    public function __construct(
        private CreatesCheckoutSession $createCheckoutSession,
        private SyncsCheckoutSession $syncCheckoutSession,
        private InvalidatesCheckoutSession $invalidateCheckoutSession,
        private DiscountManager $discounts,
        private ShippingManifest $shippingManifest,
        private ConnectionInterface $db,
        private Dispatcher $events,
        private SetsFulfilment $setFulfilment,
        private PaymentIntentGateway $paymentIntentGateways,
    ) {}

    public function createSession(mixed $source, array $attributes = []): CheckoutSession
    {
        if (! $source instanceof Cart) {
            throw new \InvalidArgumentException(
                'The lunar checkout driver expects a ['.Cart::class.'] source, ['.get_debug_type($source).'] given.'
            );
        }

        return $this->createCheckoutSession->execute(
            $source,
            $this->buildSnapshot($source->recalculate()),
            $attributes,
        );
    }

    /**
     * Resume the cart's live `Open` session if one exists and has not expired;
     * otherwise fall through to {@see createSession} (which supersedes an
     * expired `Open` sibling, or refuses if one is `PaymentProcessing`).
     */
    public function resolveOrCreateSession(mixed $source, array $attributes = []): CheckoutSession
    {
        if (! $source instanceof Cart) {
            throw new \InvalidArgumentException(
                'The lunar checkout driver expects a ['.Cart::class.'] source, ['.get_debug_type($source).'] given.'
            );
        }

        $existing = CheckoutSession::query()
            ->where('cart_reference', (string) $source->id)
            ->where('status', Open::$name)
            ->first();

        if ($existing !== null && ! $existing->isExpired()) {
            return $existing;
        }

        return $this->createSession($source, $attributes);
    }

    /**
     * Spec 0010 §E.2: drafted at the pin; re-verify, then place. Synchronous
     * path (`Open`): the pay gate runs here, in the same transaction as order
     * creation, against the submitted confirmation token. Async path
     * (`PaymentProcessing`): the live cart must still match the fingerprint
     * pinned at the gate, which drafted the order. Idempotent keyed on the
     * session.
     *
     * The order and the session's completion commit together. Anything that
     * throws once they have committed (an after-commit observer or listener,
     * e.g. Scout indexing the order) is reported, not rethrown: the order
     * stands, so no caller may treat it as a failed payment (spec 0010 §E.2).
     */
    public function complete(CheckoutSession $session, ?string $confirmationToken = null): mixed
    {
        if ($session->status instanceof Completed) {
            return $session->order_reference;
        }

        $placed = null;

        try {
            return $this->db->transaction(function () use ($session, $confirmationToken, &$placed) {
                // Consistent-read protocol: lock the cart row, load everything
                // once, verify and build the order from that same loaded set.
                $cart = Cart::query()
                    ->whereKey((int) $session->cart_reference)
                    ->lockForUpdate()
                    ->first();

                if ($cart === null) {
                    throw new CheckoutSessionNotOperableException('The session\'s source cart no longer exists.');
                }

                $live = $this->buildSnapshot($cart->recalculate());

                $isSync = $session->status instanceof Open;

                if ($isSync) {
                    if ($session->isExpired()) {
                        throw new CheckoutSessionNotOperableException('The checkout session has expired.');
                    }

                    if ($confirmationToken === null) {
                        throw new PaymentConfirmationException('missing_confirmation');
                    }

                    $this->assertPinnedContext($session, $live);
                    $expected = $confirmationToken;
                } else {
                    // Pinned at the pay gate; expiry never blocks completing a
                    // PaymentProcessing session.
                    $expected = $session->cart_fingerprint;
                }

                if (! hash_equals($expected, $live->fingerprint)) {
                    $this->events->dispatch(new CheckoutCompletionFailed($session, 'verify-mismatch'));

                    throw new PaymentConfirmationException('fingerprint_mismatch');
                }

                if ($isSync) {
                    $this->assertPickupLocationChosen($cart);
                    $this->assertShippingOptionChosen($cart);
                    $this->assertContactKnown($session, $cart);
                    // The async path set them at the pin, where it drafted.
                    $this->applyPaymentTerms($session, $cart);
                }

                if ($isSync && ! $cart->canCreateOrder()) {
                    throw new PaymentConfirmationException('cart_not_orderable');
                }

                /*
                 * Adopt the order a webhook-first authorize() already placed.
                 * Otherwise adopt the draft as built only when the pay gate built
                 * it from exactly the cart just verified, so no rebuild runs after
                 * capture. Any other draft (one an earlier failed attempt left, or
                 * one a session pinned without the gate never refreshed) predates
                 * a cart change: createOrder() reuses it and rebuilds it here.
                 *
                 * The fingerprint does not cover payment terms (they come with
                 * Pay, not with the page the customer confirmed), so a draft an
                 * earlier attempt built for another method must match the cart's
                 * terms too. The pin sets them before it drafts, so a draft built
                 * there always does.
                 */
                $draft = $cart->draftOrder;

                $adoptable = $draft !== null
                    && ($draft->meta['checkout_fingerprint'] ?? null) === $live->fingerprint
                    && $draft->payment_terms === ($cart->payment_terms ?? PaymentTerms::Checkout);

                $order = $cart->completedOrder
                    ?? ($adoptable ? $draft : null)
                    ?? $cart->createOrder();

                $this->stampContactEmail($session, $cart, $order);

                /*
                 * How the customer chose to pay, for the panel, mails and any
                 * ERP feed (spec 0014 §D). The session records the handle at the
                 * pay boundary; a webhook-first placement arrives here through
                 * CompleteSessionOnPaymentSuccess with the same session.
                 */
                $handle = $session->meta['payment_handle'] ?? null;

                if (is_string($handle) && $handle !== '' && ($order->meta['payment_method'] ?? null) !== $handle) {
                    $order->update(['meta' => array_merge((array) $order->meta, ['payment_method' => $handle])]);
                }

                /*
                 * Last point before the order becomes real, and the one place both
                 * the sync and webhook-first paths converge (spec 0011 §F). Inside
                 * the transaction and the cart-row lock, so a listener's writes are
                 * atomic with placement. The event gets a clone: $order is stamped
                 * with placed_at right below, and that must not retroactively
                 * mutate the "about to be placed" snapshot a listener (or a faked
                 * assertion) already read.
                 */
                $this->events->dispatch(new OrderPlacing(clone $order, $session));

                $attributes = [
                    'order_reference' => (string) $order->id,
                    'completed_at' => now(),
                    'active_cart_reference' => null,
                ];

                if ($isSync) {
                    $attributes['amount_subtotal'] = $live->amountSubtotal;
                    $attributes['amount_total'] = $live->amountTotal;
                    $attributes['cart_fingerprint'] = $live->fingerprint;
                }

                /*
                 * The session leaves PaymentProcessing before the gateway records
                 * the payment below: authorize() fires PaymentAttemptEvent, and
                 * CompleteSessionOnPaymentSuccess would otherwise find this very
                 * session still pinned and complete it a second time from inside
                 * the first. All of it sits in one transaction under the cart lock,
                 * so nothing observes the session completed without its order.
                 */
                // Each path completes only from the status it verified: a session
                // that reconcile reopened (refunded) while this ran must not be
                // completed by the async path that read it PaymentProcessing.
                $transitioned = $session->transitionGuarded(
                    [$isSync ? Open::$name : PaymentProcessing::$name],
                    Completed::$name,
                    $attributes,
                );

                if (! $transitioned) {
                    throw new CheckoutSessionConflictException('frozen');
                }

                /*
                 * The webhook is a backstop over the gateway's shared authorize()
                 * path, not the only writer of payment evidence (spec 0002 §E).
                 * A PaymentProcessing session reaching here has captured money
                 * behind its intent; run that same authorize() against the order
                 * now, so the Transaction rows exist whether or not a webhook
                 * ever arrives. Webhook-first placement already recorded them.
                 */
                if (! $isSync && ! $order->isPlaced()) {
                    $this->recordPayment($session, $order);
                }

                /*
                 * Completing the session places the order (spec 0002 §D). A gateway
                 * that placed it during authorize() keeps its own timestamp; a
                 * synchronous method — offline, pay-on-collection, a zero total —
                 * has no gateway to do it, and would otherwise leave a draft order
                 * behind a completed checkout. Stamping placed_at is what emits
                 * OrderPlaced, so stock and fulfilment react either way.
                 */
                if (! $order->isPlaced()) {
                    $order->update(['placed_at' => now()]);
                }

                $this->events->dispatch(new CheckoutSessionCompleted($session));

                return $placed = $order;
            });
        } catch (\Throwable $e) {
            // Only once the completion is in the database: anything that
            // threw before the commit rolled it back and must surface.
            if ($placed === null || ! $this->completionCommitted($session, $placed)) {
                throw $e;
            }

            report($e);

            return $placed;
        }
    }

    /**
     * Whether the session's completion with this order is in the database, so
     * the transaction that wrote it committed and whatever threw ran after
     * that. A failed commit rolled the completion back and reads false here,
     * as does a read that cannot reach the database.
     */
    private function completionCommitted(CheckoutSession $session, Order $order): bool
    {
        try {
            return CheckoutSession::query()
                ->whereKey($session->getKey())
                ->where('status', Completed::$name)
                ->where('order_reference', (string) $order->id)
                ->exists();
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * The terms of the method chosen at Pay (`meta.payment_terms`, null when
     * paid at the checkout) onto the locked cart, before core validates it
     * for an order and copies it onto one. Set after the fingerprint check
     * and inside the transaction, so a refused attempt rolls them back and
     * leaves the cart as it was. Terms are not a fingerprint input: they
     * change no amount, and the customer's token predates the method choice.
     * A session completed without the pay boundary recorded no terms, and
     * the cart's own are left alone.
     */
    private function applyPaymentTerms(CheckoutSession $session, Cart $cart): void
    {
        $meta = (array) $session->meta;

        if (! array_key_exists('payment_terms', $meta)) {
            return;
        }

        $terms = PaymentTerms::tryFrom((string) $meta['payment_terms']);

        if ($cart->payment_terms !== $terms) {
            $cart->setPaymentTerms($terms);
        }
    }

    /**
     * Run the gateway's authorize() against the order for the session's
     * captured intent, so the money is recorded as Transaction rows on the
     * sync path exactly as the webhook path records it. A gateway that throws
     * leaves the order placed: a charge without an order is the one outcome
     * the completion boundary must never produce, and missing evidence is
     * recoverable. A gateway that answers with a refusal (an intent for
     * another amount, or another cart's) is a verdict on the money instead,
     * so the completion rolls back and the caller returns the money.
     *
     * @throws PaymentRefusedException
     */
    private function recordPayment(CheckoutSession $session, Order $order): void
    {
        $reference = $session->payment_intent_ref;

        if ($reference === null) {
            return;
        }

        $gateway = $this->paymentIntentGateways->for($session);

        if (! $gateway instanceof AbstractPayment) {
            return;
        }

        try {
            // `reference` is the key core's CreatesPaymentIntents documents;
            // `payment_intent` is the one drivers read before it.
            $authorize = $gateway->order($order)->withData(['reference' => $reference, 'payment_intent' => $reference])->authorize();
        } catch (\Throwable $e) {
            report(new PaymentRecordingException(
                "Could not record payment intent [{$reference}] on order [{$order->id}]: {$e->getMessage()}",
                previous: $e,
            ));

            return;
        }

        if ($authorize !== null && ! $authorize->success) {
            throw new PaymentRefusedException(
                "The gateway refused payment intent [{$reference}] for order [{$order->id}]: {$authorize->message}",
            );
        }
    }

    public function snapshot(CheckoutSession $session): CartSnapshot
    {
        return $this->buildSnapshot($this->resolveCart($session)->recalculate());
    }

    public function fingerprint(CheckoutSession $session): string
    {
        return $this->snapshot($session)->fingerprint;
    }

    /**
     * The pay-boundary gate (spec 0010 §E): step 0 (pinned currency/channel),
     * token match, Gate 2, the atomic one-statement pin, then the cart's
     * draft order, so an order exists before any money moves.
     */
    public function assertReadyForPayment(CheckoutSession $session, string $confirmedFingerprint): void
    {
        // Step 0 runs outside the transaction: a diverged context voids the
        // gateway intent and cancels the session, and a rollback must not
        // undo that half while the void stands.
        $this->assertPinnedContext($session, $this->buildSnapshot($this->resolveCart($session)->calculate()));

        $this->db->transaction(function () use ($session, $confirmedFingerprint) {
            // Verify, pin and draft from one locked read of the cart, so the
            // draft holds exactly what the pinned fingerprint covers.
            $cart = Cart::query()
                ->whereKey((int) $session->cart_reference)
                ->lockForUpdate()
                ->first();

            if ($cart === null) {
                throw new CheckoutSessionNotOperableException('The session\'s source cart no longer exists.');
            }

            $live = $this->buildSnapshot($cart->recalculate());

            if (! hash_equals($confirmedFingerprint, $live->fingerprint)) {
                $this->events->dispatch(new CheckoutPaymentConfirmationFailed($session));

                throw new PaymentConfirmationException('fingerprint_mismatch');
            }

            $this->assertPickupLocationChosen($cart);
            $this->assertShippingOptionChosen($cart);
            $this->assertContactKnown($session, $cart);
            $this->applyPaymentTerms($session, $cart);

            if (! $cart->canCreateOrder()) {
                throw new PaymentConfirmationException('cart_not_orderable');
            }

            // The pin: one guarded statement — the expiry predicate lives here,
            // not in a pre-check (spec 0010 §E).
            $pinned = CheckoutSession::query()
                ->whereKey($session->getKey())
                ->where('status', Open::$name)
                ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
                ->update([
                    'status' => PaymentProcessing::$name,
                    'amount_subtotal' => $live->amountSubtotal,
                    'amount_total' => $live->amountTotal,
                    'cart_fingerprint' => $live->fingerprint,
                    'payment_processing_at' => now(),
                    'updated_at' => now(),
                ]);

            if ($pinned !== 1) {
                $session->refresh();

                if ($session->isExpired() || ! ($session->status instanceof Open || $session->status instanceof PaymentProcessing)) {
                    throw new CheckoutSessionNotOperableException('The checkout session is expired or terminal.');
                }

                throw new CheckoutSessionConflictException('frozen');
            }

            // Reuses the draft a failed or refunded earlier attempt left
            // behind, refreshed from this cart (spec 0010 §E). The stamp is
            // what completion checks before adopting the draft unrebuilt.
            $draft = $cart->createOrder();
            $draft->update(['meta' => array_merge((array) $draft->meta, ['checkout_fingerprint' => $live->fingerprint])]);
        });

        $session->refresh();
    }

    /*
    |--------------------------------------------------------------------------
    | Store verbs
    |--------------------------------------------------------------------------
    */

    /**
     * The contact step's email onto the session and onto every cart address
     * that already exists, so an order created from this cart carries it even
     * when it is placed before completion runs (the gateway's authorize() on a
     * webhook-first payment creates the order straight from the cart rows).
     * Addresses saved later pick it up through withContactEmail().
     *
     * A row keeps an email of its own (a wallet sheet's site contact): only
     * rows with none, or with the email this step gave them last time, follow
     * a change here.
     */
    public function storeContact(CheckoutSession $session, array $data): CartSnapshot
    {
        $cart = $this->operableCart($session);

        $email = is_string($data['email'] ?? null) && trim($data['email']) !== '' ? trim($data['email']) : null;
        $previous = $session->customer_email;

        foreach ([$cart->shippingAddress, $cart->billingAddress] as $address) {
            if ($address === null) {
                continue;
            }

            $changes = [];

            if ($email !== null && $this->followsContactStep($address->contact_email, $previous)) {
                $changes['contact_email'] = $email;
            }

            if ($address->type === 'shipping' && ! empty($data['phone'])) {
                $changes['contact_phone'] = $data['phone'];
            }

            if ($changes !== []) {
                $address->update($changes);
            }
        }

        if ($email !== null) {
            $session->customer_email = $email;
            $session->save();
        }

        return $this->resync($session, $cart);
    }

    public function storeShippingAddress(CheckoutSession $session, array $data): CartSnapshot
    {
        $cart = $this->operableCart($session);

        // Lunar replaces the address row wholesale and the chosen shipping
        // option rides on that row, so an address edit after a rate was
        // picked (the express confirm page's name field, say) would silently
        // strip the selection and fail order creation at pay. Re-apply it
        // when the new address still offers it.
        $previousOption = $cart->shippingAddress?->shipping_option;

        $cart->setShippingAddress($this->withContactEmail($session, $cart->shippingAddress, $data));

        if ($previousOption !== null) {
            $option = $this->shippingManifest->getOption($cart, $previousOption);

            if ($option !== null) {
                $cart->setShippingOption($option);
            }
        }

        // A cart that chose pickup before it had an address (spec 0015 §C)
        // gets its pickup option stored now that the row exists.
        if (PickupLocations::method($cart) === Pickup::KEY && ! PickupLocations::storedOptionIsPickup($cart)) {
            $cart = $this->setFulfilment->execute($cart->refresh(), Pickup::KEY);
        }

        $snapshot = $this->resync($session, $cart);

        $this->events->dispatch(new ShippingAddressStored($session));

        return $snapshot;
    }

    public function storeBillingAddress(CheckoutSession $session, array $data): CartSnapshot
    {
        $cart = $this->operableCart($session);

        $cart->setBillingAddress($this->withContactEmail($session, $cart->billingAddress, $data));

        // Spec 0015 §F: a wallet sheet started on a collected cart asks for
        // no shipping address, so this billing address is the only one the
        // cart gets. Lunar keeps the chosen option on the shipping row, so
        // mirror the address there when no row exists and store the pickup
        // option the row now allows. Without it a guest's express pickup
        // order has no address and no pickup option, and the hold is refused.
        // The address is the customer's own either way.
        if ($cart->shippingAddress === null && PickupLocations::method($cart) === Pickup::KEY) {
            $cart->setShippingAddress($this->withContactEmail($session, null, $data));
            $cart = $this->setFulfilment->execute($cart->refresh(), Pickup::KEY);
        }

        $snapshot = $this->resync($session, $cart);

        $this->events->dispatch(new BillingAddressStored($session));

        return $snapshot;
    }

    public function setShippingOption(CheckoutSession $session, string $identifier): CartSnapshot
    {
        $cart = $this->operableCart($session);

        $option = $this->shippingManifest->getOption($cart, $identifier);

        if ($option === null) {
            throw ValidationException::withMessages([
                'shipping_option' => 'The selected shipping option is not available.',
            ]);
        }

        $cart->setShippingOption($option);

        // Method and option never disagree (spec 0015 §C): a courier option
        // chosen while collecting clears the pickup location; a pickup option
        // chosen while delivering records pickup and applies the only
        // location when there is just one.
        $method = $option->isPickup() ? Pickup::KEY : Shipping::KEY;

        if ($cart->fulfilment_method !== $method) {
            $cart = $this->setFulfilment->execute($cart->refresh(), $method);
        }

        $snapshot = $this->resync($session, $cart);

        $this->events->dispatch(new ShippingOptionSet($session, $identifier));

        return $snapshot;
    }

    public function setFulfilment(CheckoutSession $session, string $method): CartSnapshot
    {
        $cart = $this->operableCart($session);

        $cart = $this->setFulfilment->execute($cart, $method);

        $snapshot = $this->resync($session, $cart);

        $this->events->dispatch(new FulfilmentSet($session, $method));

        return $snapshot;
    }

    public function setPickupLocation(CheckoutSession $session, string $locationId): CartSnapshot
    {
        $cart = $this->operableCart($session);

        $location = PickupLocations::find($locationId);

        if ($location === null) {
            throw ValidationException::withMessages([
                'pickup_location' => 'The selected pickup location is not available.',
            ]);
        }

        $cart = $this->setFulfilment->execute($cart, Pickup::KEY, $location);

        $snapshot = $this->resync($session, $cart);

        $this->events->dispatch(new PickupLocationSet($session, $locationId));

        return $snapshot;
    }

    public function applyCoupon(CheckoutSession $session, string $code): CartSnapshot
    {
        $cart = $this->operableCart($session);

        if (! $this->discounts->validateCoupon($code)) {
            throw ValidationException::withMessages([
                'coupon_code' => 'The coupon code is invalid.',
            ]);
        }

        $cart->coupon_code = $code;
        $cart->save();
        $cart->calculate(force: true);

        $snapshot = $this->resync($session, $cart);

        $this->events->dispatch(new CouponApplied($session, $code));

        return $snapshot;
    }

    public function removeCoupon(CheckoutSession $session): CartSnapshot
    {
        $cart = $this->operableCart($session);

        $cart->coupon_code = null;
        $cart->save();
        $cart->calculate(force: true);

        $snapshot = $this->resync($session, $cart);

        $this->events->dispatch(new CouponRemoved($session));

        return $snapshot;
    }

    public function associateCustomer(CheckoutSession $session, string $customerReference, ?string $email = null): CartSnapshot
    {
        $cart = $this->operableCart($session);

        // Deliberately fingerprint-neutral (spec 0010 §D): identity is not a
        // payment-relevant input, so association never bounces a checkout.
        $session->customer_reference = $customerReference;

        if ($email !== null) {
            $session->customer_email = $email;
        }

        $session->save();

        $this->events->dispatch(new CustomerAssociated($session, $customerReference));

        return $this->buildSnapshot($cart->recalculate());
    }

    /*
    |--------------------------------------------------------------------------
    | Read verbs
    |--------------------------------------------------------------------------
    */

    public function getShippingAddress(CheckoutSession $session): ?CheckoutAddress
    {
        return $this->toCheckoutAddress($this->resolveCart($session)->shippingAddress);
    }

    public function getBillingAddress(CheckoutSession $session): ?CheckoutAddress
    {
        return $this->toCheckoutAddress($this->resolveCart($session)->billingAddress);
    }

    public function getShippingOptions(CheckoutSession $session): array
    {
        $cart = $this->resolveCart($session)->calculate();

        return $this->shippingManifest->getOptions($cart)
            ->map(fn ($option): array => [
                'identifier' => $option->identifier,
                'name' => $option->name,
                'description' => $option->description,
                'price' => $option->getPrice()->value,
                'pickup' => $option->isPickup(),
            ])
            ->values()
            ->all();
    }

    public function getSelectedShippingOption(CheckoutSession $session): ?string
    {
        return $this->resolveCart($session)->shippingAddress?->shipping_option;
    }

    public function getFulfilment(CheckoutSession $session): string
    {
        return PickupLocations::method($this->resolveCart($session));
    }

    public function getPickupLocations(CheckoutSession $session): array
    {
        return PickupLocations::offered()
            ->map(fn (Location $location): array => PickupLocation::fromModel($location, PickupLocations::hours($location))->toArray())
            ->all();
    }

    public function getSelectedPickupLocation(CheckoutSession $session): ?string
    {
        return PickupLocations::chosen($this->resolveCart($session))?->public_id;
    }

    public function getLines(CheckoutSession $session): array
    {
        $cart = $this->resolveCart($session)->calculate();

        return $cart->lines
            ->loadMorph('purchasable', [ProductVariant::class => ['product.thumbnail', 'images']])
            ->map(fn ($line): array => [
                'identifier' => (string) $line->id,
                'description' => $line->purchasable?->getDescription(),
                'sku' => $line->purchasable?->getIdentifier(),
                // Variant thumbnail, falling back to the product's; the order
                // summary shows a placeholder icon when there is none.
                'image' => $this->lineImage($line->purchasable),
                'quantity' => $line->quantity,
                'unit_price' => $line->unitPrice?->value,
                'sub_total' => $line->subTotal?->value,
                'total' => $line->total?->value,
            ])
            ->values()
            ->all();
    }

    private function lineImage(?Purchasable $purchasable): ?string
    {
        if (! $purchasable instanceof ProductVariant) {
            return null;
        }

        return $purchasable->getThumbnail()?->getUrl('small') ?: null;
    }

    public function getCoupon(CheckoutSession $session): ?string
    {
        return $this->resolveCart($session)->coupon_code;
    }

    public function getTotals(CheckoutSession $session): array
    {
        $cart = $this->resolveCart($session)->calculate();

        return [
            'sub_total' => $cart->subTotal?->value ?? 0,
            'discount_total' => $cart->discountTotal?->value ?? 0,
            'shipping_total' => $cart->shippingSubTotal?->value ?? 0,
            'tax_total' => $cart->taxTotal?->value ?? 0,
            'total' => $cart->total?->value ?? 0,
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Internals
    |--------------------------------------------------------------------------
    */

    private function resolveCart(CheckoutSession $session): Cart
    {
        $cart = Cart::query()->with('lines.purchasable')->find((int) $session->cart_reference);

        if ($cart === null) {
            throw new CheckoutSessionNotOperableException('The session\'s source cart no longer exists.');
        }

        return $cart;
    }

    /**
     * Store verbs only operate while `Open` and unexpired: PaymentProcessing
     * is frozen (409), terminal/expired is gone (410).
     */
    private function operableCart(CheckoutSession $session): Cart
    {
        if ($session->status instanceof PaymentProcessing) {
            throw new CheckoutSessionConflictException('frozen');
        }

        if (! $session->status instanceof Open || $session->isExpired()) {
            throw new CheckoutSessionNotOperableException('The checkout session is expired or terminal.');
        }

        return $this->resolveCart($session)->calculate();
    }

    private function resync(CheckoutSession $session, Cart $cart): CartSnapshot
    {
        $snapshot = $this->buildSnapshot($cart->calculate(force: true));

        $this->syncCheckoutSession->execute($session, $snapshot);

        return $snapshot;
    }

    private function buildSnapshot(Cart $cart): CartSnapshot
    {
        return new CartSnapshot(
            amountSubtotal: $cart->subTotal?->value ?? 0,
            amountTotal: $cart->total?->value ?? 0,
            currencyCode: $cart->currency->code,
            channelHandle: $this->channelHandle($cart),
            fingerprint: $this->computeFingerprint($cart),
            hasAppliedDiscount: ($cart->discountTotal?->value ?? 0) > 0,
            couponCode: $cart->coupon_code,
        );
    }

    /**
     * The cart has no channel relation in v2 — resolve the handle from the
     * FK once per driver instance.
     */
    private function channelHandle(Cart $cart): string
    {
        return Channel::query()->whereKey($cart->channel_id)->value('handle') ?? 'default';
    }

    /**
     * The driver-owned integrity fingerprint (spec 0010 §D): an HMAC over a
     * structured payload covering line content, address identity, the selected
     * shipping option, the coupon, the payable total and the currency. Customer
     * identity is deliberately excluded; this is NOT `Cart::fingerprint()` and
     * is never resolved through the swappable `GeneratesFingerprint` binding.
     */
    private function computeFingerprint(Cart $cart): string
    {
        $payload = [
            'lines' => $cart->lines
                ->map(fn ($line): array => [
                    'type' => $line->purchasable_type,
                    'id' => (string) $line->purchasable_id,
                    'quantity' => $line->quantity,
                    'sub_total' => $line->subTotal?->value,
                ])
                ->values()
                ->all(),
            'shipping_address' => $this->addressIdentity($cart->shippingAddress),
            'billing_address' => $this->addressIdentity($cart->billingAddress),
            'shipping_option' => $cart->shippingAddress?->shipping_option,
            'fulfilment_method' => PickupLocations::method($cart),
            'pickup_location' => PickupLocations::chosen($cart)?->public_id,
            'coupon' => $cart->coupon_code,
            'amount_total' => $cart->total?->value ?? 0,
            'currency' => $cart->currency->code,
        ];

        return hash_hmac('sha256', (string) json_encode($payload), (string) config('app.key'));
    }

    /**
     * The address fields that identify WHERE the order goes — contact details
     * are excluded (payment-neutral).
     */
    private function addressIdentity(?CartAddress $address): ?array
    {
        if ($address === null) {
            return null;
        }

        return [
            'first_name' => $address->first_name,
            'last_name' => $address->last_name,
            'company_name' => $address->company_name,
            'line_one' => $address->line_one,
            'line_two' => $address->line_two,
            'line_three' => $address->line_three,
            'city' => $address->city,
            'state' => $address->state,
            'postcode' => $address->postcode,
            'country_id' => $address->country_id,
        ];
    }

    /**
     * Gate step 0 (spec 0010 §E): live currency/channel must equal the pinned
     * values — divergence invalidates (void-first) and rejects.
     */
    private function assertPinnedContext(CheckoutSession $session, CartSnapshot $live): void
    {
        if ($live->currencyCode === $session->currency_code
            && $live->channelHandle === $session->channel_handle) {
            return;
        }

        $this->invalidateCheckoutSession->execute($session, 'context_diverged');

        throw new PaymentConfirmationException('context_diverged');
    }

    /**
     * A collected cart with several pickup locations and none chosen gets its
     * own reason ahead of the generic cart_not_orderable (spec 0015 §D).
     */
    private function assertPickupLocationChosen(Cart $cart): void
    {
        if (PickupLocations::missing($cart)) {
            throw new PaymentConfirmationException('pickup_location_required');
        }
    }

    /**
     * A delivering cart with no stored option (spec 0010 §E Gate 2). The
     * option rides on the shipping address row and Lunar replaces that row
     * wholesale, so an address edit that lands somewhere the couriers do not
     * serve leaves the cart deliverable in intent and unpriced in fact. That
     * is its own refusal: the customer has to change the address, which
     * "cannot be placed right now" never tells them.
     */
    private function assertShippingOptionChosen(Cart $cart): void
    {
        if (PickupLocations::method($cart) === Pickup::KEY) {
            return;
        }

        if (blank($cart->shippingAddress?->shipping_option)) {
            throw new PaymentConfirmationException('shipping_option_required');
        }
    }

    /**
     * An order needs someone to send it to (spec 0010 §E Gate 2). A signed-in
     * customer carries an email through the account; a guest must have left
     * one through the contact step, which persists onto the session model and
     * the shipping address. Nothing else on the cart proves a reachable
     * customer, so the pay boundary refuses with its own reason rather than
     * placing an order no confirmation can reach.
     */
    private function assertContactKnown(CheckoutSession $session, Cart $cart): void
    {
        $email = $session->customer_email
            ?? $cart->shippingAddress?->contact_email
            ?? $cart->user?->email;

        if (! is_string($email) || trim($email) === '') {
            throw new PaymentConfirmationException('contact_required');
        }
    }

    /**
     * The address payload with the customer's email carried over. Lunar
     * rewrites the address row wholesale and the address forms never send an
     * email, so without this the contact step's email is wiped. An email the
     * payload carries (a wallet sheet's) wins, then the row's own, then the
     * session's.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function withContactEmail(CheckoutSession $session, ?CartAddress $existing, array $data): array
    {
        $address = $this->toCartAddressData($data);
        $email = $address['contact_email'] ?? $existing?->contact_email ?? $session->customer_email;

        if (is_string($email) && trim($email) !== '') {
            $address['contact_email'] = $email;
        }

        return $address;
    }

    /**
     * Whether an address row's email came from the contact step (or it has
     * none), so a new contact email should replace it.
     */
    private function followsContactStep(?string $rowEmail, ?string $previousContactEmail): bool
    {
        if ($rowEmail === null || trim($rowEmail) === '') {
            return true;
        }

        return $previousContactEmail !== null
            && strcasecmp(trim($rowEmail), trim($previousContactEmail)) === 0;
    }

    /**
     * Give every address on the placed order an email to write to. The cart's
     * rows can still lack one (contact given after the last address write, or
     * a signed-in customer known only through the account), and the order is
     * what confirmations and the panel read.
     */
    private function stampContactEmail(CheckoutSession $session, Cart $cart, Order $order): void
    {
        $email = $session->customer_email ?? $cart->user?->email;

        if (! is_string($email) || trim($email) === '') {
            return;
        }

        $order->addresses()
            ->where(fn ($query) => $query->whereNull('contact_email')->orWhere('contact_email', ''))
            ->update(['contact_email' => $email]);
    }

    /**
     * Inverse of {@see toCheckoutAddress()}: the backend-neutral address
     * payload (spec 0010 §B) mapped onto Lunar's CartAddress columns. Absent
     * keys are dropped so partial updates never null-out stored fields.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function toCartAddressData(array $data): array
    {
        $countryCode = $data['country_code'] ?? null;

        return array_filter([
            'first_name' => $data['first_name'] ?? null,
            'last_name' => $data['last_name'] ?? null,
            'company_name' => $data['company_name'] ?? null,
            'line_one' => $data['line1'] ?? null,
            'line_two' => $data['line2'] ?? null,
            'line_three' => $data['line3'] ?? null,
            'city' => $data['city'] ?? null,
            'state' => $data['state'] ?? null,
            'postcode' => $data['postcode'] ?? null,
            'contact_phone' => $data['phone'] ?? null,
            'contact_email' => $data['email'] ?? null,
            'delivery_instructions' => $data['delivery_instructions'] ?? null,
            'country_id' => is_string($countryCode)
                ? Country::query()->where('iso2', strtoupper($countryCode))->value('id')
                : null,
        ], fn (mixed $value): bool => $value !== null);
    }

    private function toCheckoutAddress(?CartAddress $address): ?CheckoutAddress
    {
        if ($address === null) {
            return null;
        }

        return new CheckoutAddress(
            countryCode: $address->country?->iso2 ?? '',
            firstName: $address->first_name,
            lastName: $address->last_name,
            companyName: $address->company_name,
            line1: $address->line_one,
            line2: $address->line_two,
            line3: $address->line_three,
            city: $address->city,
            state: $address->state,
            postcode: $address->postcode,
            phone: $address->contact_phone,
            email: $address->contact_email,
            deliveryInstructions: $address->delivery_instructions,
        );
    }
}
