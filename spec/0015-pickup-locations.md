# 0015: Pickup locations on Lunar's click-and-collect model

- Status: accepted (2026-12-01), implemented on pickup-locations (2026-12-01)
- Author: Alec Ritson
- Created: 2026-12-01
- Supersedes: [[0013-pickup-points]]
- Depends on: Lunar 2.0.0-beta.1 (`Location::accepts_pickup`, `Cart::setFulfilmentMethod()`,
  `Cart::setPickupLocation()`, `orders.pickup_location_id`), [[0010-cart-session-reconciliation]]
  (fingerprint, pay boundary), [[0012-express-payments]] §G (fulfilment on the squeeze page)
- Out of scope for this package: the host application. A host moves to this model in its own
  change (see §H).

## Problem

Spec 0013 gave the checkout its own click-and-collect model because core had none. The host
bound a `PickupPointProvider`, the checkout kept the customer's mode and a snapshot of the
chosen point in `cart.meta`, and a shipping modifier copied that snapshot onto the pickup
option's meta so it reached the order's shipping line.

Lunar 2.0.0-beta.1 has the model natively:

- A `Location` can accept pickup (`accepts_pickup`). `Location::defaultPickup()` is the default
  location when it accepts pickup, otherwise the first that does by name.
- A cart carries `fulfilment_method` (a fulfilment method key, `shipping` or `pickup`) and
  `pickup_location_id`, written through `Cart::setFulfilmentMethod()` and
  `Cart::setPickupLocation()`. Both setters run core validators.
- `ResolveCartFulfilment` decides the cart's method (the cart's own, else inferred from the
  shipping option) and where it is collected (the cart's location if it still accepts pickup,
  else the shipping option's, else the default pickup location).
- `FillOrderFromCart` writes `orders.pickup_location_id`, and `Order::isPickup()` reads it.
- A pickup `ShippingOption` is one that carries a `pickupLocation`.

Two models for one fact means two places to disagree. The panel shows the order's pickup
location from `orders.pickup_location_id`, while the checkout wrote a snapshot the panel never
reads. This spec removes the checkout's model and uses core's.

## Proposal

### A. Pickup locations

The places a cart can be collected from are the Lunar `Location`s that accept pickup. No
contract supplies them and the host binds nothing. `Support\PickupLocations::offered()` returns
them in the order core picks its default: the default location first, then by name.

The checkout projects each one as a `DataTypes\PickupLocation`:

```
{ id, name, lines, location, hours }
```

- `id` is the location's `public_id`. The integer key never leaves the server.
- `lines` are the address as display lines: `line_one`, `line_two`, `line_three`, `city`,
  `state`, `postcode`, blanks dropped.
- `location` is `{ latitude, longitude }` or null. Lunar keeps no coordinates on a location, so
  a host that wants distances stores them in the location's `meta` under `latitude` and
  `longitude`. Both must be numeric, otherwise the location reads as not located.
- `hours` is one line saying when the location is open, or null. Lunar keeps no opening hours on
  a location, so a host that has them binds `Contracts\PickupLocationHours`; the package binds
  no default. It is asked on every projection rather than copied onto the location, because a
  host usually changes hours on its own screens. A blank answer reads as null. The pickup step
  and the express confirm page show it after the address.

The count decides what the customer sees:

| Locations that accept pickup | Behaviour |
| --- | --- |
| none | Collection is unavailable. Core offers no pickup option and refuses a pickup order. |
| one | Chosen for the customer when the cart becomes a pickup cart. Shown read only. |
| several | A picker in the collect section and on the squeeze page. Required before pay (§D). |

**Customer origin.** `Contracts\LocatesCustomer` stays, as a standalone optional host binding:
`originFor(Cart): ?Coordinates` says where the customer is, typically by geocoding the cart's
shipping postcode. It was a companion of the provider in 0013 and now stands alone, because where
the customer is has nothing to do with where the locations are. Unbound or null means unknown.
`lunar.checkout.pickup.distance_unit` (`'mi'`, `'km'`, or null to follow the delivery country)
is unchanged. Distance is computed in the browser, straight line, as in 0013.

### B. Cart-held state

The state is core's and lives in two columns:

- `carts.fulfilment_method`: `shipping`, `pickup`, or null when nothing chose yet.
- `carts.pickup_location_id`: the chosen location, or null.

The checkout writes nothing to `cart.meta`. `Support\PickupLocations` reads the state:

- `method(Cart)` returns `shipping` or `pickup`. It reads the cart's own method and falls back
  to the stored shipping option for a cart that never chose one, the same inference core's
  resolver makes.
- `chosen(Cart)` returns the cart's location, or null when none is stored or the stored one
  stopped accepting pickup. Core skips such a location the same way.
- `missing(Cart)` is true when the cart is collected, more than one location accepts pickup, and
  none is chosen.

The modes are Lunar's fulfilment method keys end to end. `delivery` and `collect` are gone from
PHP, routes, props, events, the fingerprint and JS.

### C. Setting the fulfilment

`Actions\SetFulfilment` (contract `Contracts\Actions\SetsFulfilment`) is the checkout's only
writer. It takes a cart, not a session, so a host's basket page can call it too.

```php
public function execute(Cart $cart, string $method, ?Location $pickupLocation = null): Cart
```

1. Validate before anything is written. A method other than `shipping` or `pickup` throws a
   `ValidationException` on `fulfilment_method`. A location that does not accept pickup throws one on
   `pickup_location`. A rejected call leaves the cart as it was.
2. In one transaction, call `$cart->setFulfilmentMethod($method)` and
   `$cart->setPickupLocation($location)`, so core's validators run. For `shipping` the location
   is null. For `pickup` it is the given location, else the only location when exactly one
   accepts pickup, else the stored location if it still accepts pickup, else null.
3. Align the stored shipping option. Core needs a pickup option for a collected cart and a
   courier option otherwise, and Lunar keeps the option on the shipping address row. When that
   row exists and the stored option does not fit the method, store the first option that does.
   When none fits, clear the stored option. The order then cannot be created until the customer
   chooses again, which is the true state. When the row does not exist yet, only the method and
   the location are recorded.

`LunarCheckoutDriver` keeps the method and the option in agreement:

- `setFulfilment(session, method)` and `setPickupLocation(session, locationId)` wrap the action,
  resync, and dispatch `FulfilmentSet` (`$method`) and `PickupLocationSet` (`$locationId`, the
  public id). An id that is unknown or does not accept pickup throws a `ValidationException` on
  `pickup_location`.
- `setShippingOption` runs the action when the cart's method is not already the one the chosen
  option implies. A courier option chosen on a collected cart returns it to `shipping` and
  clears the location. A pickup option records `pickup` and applies the only location when
  there is one.
- `storeShippingAddress` re-runs the action for a collected cart whose stored option is not a
  pickup option, so the option lands as soon as the row it needs exists.
- `storeBillingAddress` mirrors the address onto the shipping row for a collected cart with no
  shipping address (the express wallet case, [[0012-express-payments]] §G), then runs the action.

With several pickup shipping options on a cart, the action keeps a stored pickup option and
otherwise stores the first. The cart's location, not the option's, decides where the order is
collected, which is core's own precedence.

### D. Validation

`Validation\Cart\PickupLocationRequired` replaces `PickupPointRequired` and is appended to
`StepList::OrderCreateValidation` after core's `ValidateCartForOrderCreation`:

- fail on `pickup_location` when `PickupLocations::missing()` is true;
- otherwise pass.

A method and a stored option that disagree are core's to refuse: its
`ValidateCartForOrderCreation` fails a `shipping` cart holding a pickup option and a `pickup`
cart holding a courier option, so the checkout does not repeat the check. The pay boundary
reports that refusal as `cart_not_orderable`.

The check exists because core never fails for want of a choice: it falls back to the
default pickup location. With several locations, collecting from one the customer did not
choose is wrong, so the checkout makes the choice explicit.

`complete()` and `assertReadyForPayment()` run the same `missing()` check first and throw
`PaymentConfirmationException('pickup_location_required')` ahead of the generic
`cart_not_orderable`.

The fingerprint covers `fulfilment_method` (the method key) and `pickup_location` (the chosen
location's public id, or null), so a change to either after the pay-boundary pin is a
`fingerprint_mismatch`.

### E. Transport

`projectCheckout()` and the express start JSON response carry:

```
fulfilmentMethod:  'shipping' | 'pickup'
pickupLocations:   [{ id, name, lines, location, hours }]  // [] when none accept pickup
pickupLocationId:  string | null                       // the chosen location's public id
pickupOrigin:      { latitude, longitude } | null      // page projection only
distanceUnit:      'mi' | 'km' | null                  // page projection only
urls.fulfilment:      POST {path}/{session}/fulfilment        { fulfilment_method }
urls.pickupLocation:  POST {path}/{session}/pickup-location   { pickup_location }
```

`shippingMethods[]` and the shipping quote's `methods[]` flag a pickup option with `pickup`
(was `collect`). The routes are `lunar.checkout.fulfilment.store` and
`lunar.checkout.pickup-location.store`. Both are ownership-gated and return `back()`.

### F. UI

`useCheckout.js` holds `state.fulfilmentMethod`, `state.pickupLocations` and `state.pickupLocationId`.
`setFulfilment(method)` and `selectPickupLocation(id)` post optimistically and roll back on
error. Derived values use the same vocabulary: `pickupOption`, `pickupAvailable`,
`pickupUnavailable`, `pickupLocation`, `pickupLocationRequired`.

1. The address block is unchanged from 0013 §F.1. A collected cart still captures the
   customer's own address, because Lunar needs a shipping address row before it can store the
   pickup option, and the payment step uses it as the billing address. Its wording drops
   delivery: "Your details", a "Save & continue" (then "Update details") button, and a phone
   field labelled "Phone (so the branch can contact you)".
2. `PickupSection.vue` shows a single location read only and several as a radio list, nearest
   first when an origin is known. With no location, or an address that has no pickup option, it
   says collection is unavailable and Pay is disabled. It blames the address ("isn't available
   for this address") only when the session has seen a pickup option and the saved address took
   it away (`pickupUnavailableForAddress`); with no location, or no pickup option offered yet,
   it says collection isn't available right now. The CTA hint and the pay boundary's message
   follow the same rule.
3. `ExpressConfirm.vue`'s "Collect from" row shows the chosen location, or the only one.
4. `pickupLocation` falls back to the only location when the cart names none, matching what
   core will do with the order.

`mountExpress()` (host-page wallets) takes `fulfilmentMethod: 'shipping' | 'pickup'`.

### G. The host's cart page

A host that offers the switch before checkout calls `SetsFulfilment` against the cart from its
own endpoint, passing the `Location` it resolved. No session is needed, and the checkout projects
the cart's method and location on first render.

### H. Orders, the panel, and moving a host across

A pickup order's location is the live `Location` on `orders.pickup_location_id`, written by
core. The checkout writes no pickup meta to the order or its shipping line, and nothing is
frozen: an order shows its location as it is now, the same as the panel.

A host on 0013 has to:

1. Create a `Location` with `accepts_pickup` for each place it offered as a pickup point, with
   its address in the location's own columns. For distances, add `latitude` and `longitude` to
   the location's `meta`. To show opening hours, bind `Contracts\PickupLocationHours`.
2. Remove its `PickupPointProvider` binding. If it implemented `LocatesCustomer` on the same
   class, bind that class to `LocatesCustomer` instead.
3. Pass `shipping` or `pickup` and a `Location` to `SetsFulfilment`, and update anything that
   read `cart.meta.fulfilment`, `cart.meta.pickup_point`, `orders.meta.pickup_point` or the
   shipping line's `meta.pickup_point`.
4. Decide what happens to carts in flight. Their `cart.meta` keys are no longer read. A cart
   whose stored option is a pickup option still reads as `pickup`, but its location is not
   carried over. With one location nothing is lost. With several the customer is asked to
   choose again at the pay boundary, unless the host copies `meta.pickup_point.handle` to
   `pickup_location_id` by matching location handles.

## Testing

Package (feature):

- the action: pickup with no address records the method only; with an address stores the
  pickup option; the only location is chosen; several stay unchosen until one is named; a
  stored location is kept, and dropped once it stops accepting pickup; a location that does not
  accept pickup and an unknown method are rejected and leave the cart untouched; returning to
  shipping clears the location and stores the first courier option; the stored option is
  cleared when none fits; cart meta is untouched.
- the driver: sets and reads the method and the location, fires both events, rejects an unknown
  id, keeps method and option in agreement from `setShippingOption`, and stores the pickup
  option when the address arrives.
- validation: several locations and none chosen blocks order creation on `pickup_location`
  and refuses pay with `pickup_location_required`; one location needs no choice; a method and
  option that disagree are refused by core's validator and by the pay boundary as
  `cart_not_orderable`; the fingerprint changes with the method and with
  the location.
- transport: the page and the express start response project the keys in §E, and the routes
  store and reject as §C describes.
- orders: a placed pickup order has the chosen location on `orders.pickup_location_id` and no
  pickup meta. The express wallet flow from the basket page places the same order.

App (`npm test`): the checkout and the squeeze page are rendered to a string for each state in
§F, and any Vue warning fails the test, which catches a template that reads a renamed value.

## Out of scope

- Per-line fulfilment. Core can fulfil each cart line by its own method; the checkout keeps one
  cart-wide switch.
- `PaymentTerms::OnPickup`. Paying at the counter is a payment-terms decision and a separate
  piece of work.
- Per-location availability (stock, opening hours, cut-offs) and filtering the locations by
  basket. 0013's provider received the cart so a host could filter. Core has no such concept
  yet, so every location that accepts pickup is offered.
- A frozen copy of the location on the order. The location is live, as in the panel.
