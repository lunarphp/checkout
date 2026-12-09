import { computed, inject, provide, reactive, watch } from 'vue'
import { router } from '@inertiajs/vue3'
import { money } from '../utils/money.js'
import { trackCheckoutEvent, trackCheckoutStart } from '../utils/analytics.js'

export const CHECKOUT_KEY = Symbol('lunar-checkout')

// Shown wherever a collected cart cannot be collected, so both the pay
// boundary's refusal and the CTA hint read the same (spec 0015 §F). The
// address is blamed only when it took away a pickup option this session
// offered; otherwise (no location, no pickup option set up) no address helps.
export const PICKUP_UNAVAILABLE = 'Collection is not available for this address. Switch to delivery to continue.'
export const PICKUP_NO_LOCATIONS = 'Collection is not available right now. Switch to delivery to continue.'

// The delivering counterpart. The host usually has something better to say
// (`deliveryNotice`, spec 0011 §H); this is the plain fact when it does not.
export const DELIVERY_UNAVAILABLE = 'We cannot deliver to this address. Change the delivery address to continue.'

// Plain JSON POST outside Inertia: the pay boundary and gateway calls are
// request/response, not page visits. Module-level (not tied to a checkout
// store) so a component without a <LunarCheckout> ancestor, like the
// host-page express mount (spec 0012 SF), can use it too. `fallbackMessage`
// is caller-supplied: a hardcoded "Payment could not be started." made no
// sense surfacing on the delivery step's address lookup.
export async function postJson(url, body, fallbackMessage = 'The request could not be completed.') {
  const xsrf = decodeURIComponent(document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/)?.[1] ?? '')

  const response = await fetch(url, {
    method: 'POST',
    credentials: 'same-origin',
    headers: {
      'Content-Type': 'application/json',
      Accept: 'application/json',
      'X-XSRF-TOKEN': xsrf,
    },
    body: JSON.stringify(body),
  })

  const payload = await response.json().catch(() => ({}))

  if (!response.ok) {
    const errors = payload.errors ?? {}
    const field = Object.keys(errors)[0] ?? null
    const message = Object.values(errors).flat()[0] ?? payload.message
    const error = new Error(message || fallbackMessage)
    // Which input the server refused, so callers can react to one field
    // (a stale fingerprint) without parsing customer copy.
    error.field = field
    throw error
  }

  return payload
}

// Line 1 + postcode is identity enough, the same test the address book uses.
// Missing either side reads as "not different": nothing to compare yet.
/** The saved address flagged as the customer's billing default, or null. */
export function defaultBillingEntry(savedAddresses) {
  return (savedAddresses ?? []).find((entry) => entry.billingDefault) ?? null
}

export function addressesDiffer(a, b) {
  if (!a || !b) return false
  return a.line1 !== b.line1 || a.postcode !== b.postcode
}

/**
 * Instance-scoped checkout store (spec 0003 §F — provide/inject, never a
 * module singleton, so concurrent SSR requests don't bleed). Created once per
 * <LunarCheckout> and injected by the section components.
 *
 * The pricing engine mirrors the Tender v2 prototype's calc(): everything
 * derives from items + fulfilment + shipping + discount. Replaced by the
 * server-driven CheckoutData breakdown once spec 0001/0004 land.
 */
export function createCheckout(data) {
  const state = reactive({
    // Server state (spec 0015 §E): a reload must not fall back to shipping
    // while the cart is collected. A Lunar fulfilment method key.
    fulfilmentMethod: data.fulfilmentMethod ?? 'shipping', // 'shipping' | 'pickup'
    pickupLocations: data.pickupLocations ?? [], // [{ id, name, lines, location }]
    pickupLocationId: data.pickupLocationId ?? null,
    // Where the customer is, if the host could say (spec 0015 §A):
    // { latitude, longitude } or null. The browser can fill it in later.
    pickupOrigin: data.pickupOrigin ?? null,
    // 'mi' | 'km' | null (follow the delivery country).
    distanceUnit: data.distanceUnit ?? null,
    method: 'card', // card | paypal | clearpay | klarna
    items: data.items ?? [],
    currency: data.currency ?? 'GBP',
    vatRate: data.vatRate ?? 0.2,
    shippingMethods: data.shippingMethods ?? [],
    // Set once any projection has carried a pickup option. A pickup option
    // missing after that went with the address; missing before it, it may
    // never have been set up, so the address is not to blame.
    pickupOffered: (data.shippingMethods ?? []).some((m) => m.pickup),
    // Selection is server state (the cart's stored option) — no client-side
    // default; nothing is "chosen" until the cart says so.
    shippingId: data.shippingId ?? null,
    shippingAddress: data.shippingAddress ?? null,
    // The cart's stored billing address, if any. pay() copies the delivery
    // address across when the customer keeps the two the same, so only a
    // stored address that differs means "the customer captured their own".
    billingAddress: data.billingAddress ?? null,
    // The signed-in customer's address book (empty for guests), offered for
    // one-click selection; writes still go through the shipping-address route.
    savedAddresses: data.savedAddresses ?? [],
    // The only countries the delivery step offers (spec 0011 §H): [{ code, name }].
    countries: data.countries ?? [],
    // The host's sentence on why delivery is missing or limited here, or null.
    deliveryNotice: data.deliveryNotice ?? null,
    // Server-derived money figures (minor units). When present they are the
    // single source of truth for the summary; the client calc below is the
    // prototype fallback for payloads without them.
    totals: data.totals ?? null,
    urls: data.urls ?? {},
    // Server-projected custom elements (spec 0001). Rendered via the frontend
    // component registry; see composables/elements.js.
    elements: data.elements ?? [],
    // Registered payment methods (spec 0002) — empty when the host has
    // enabled no gateway, in which case the payment region renders empty.
    paymentMethods: data.paymentMethods ?? [],
    paymentUnavailable: data.paymentUnavailable ?? [],
    // The fingerprint of the cart state being shown; echoed to the pay
    // boundary so the server pins exactly what the customer confirmed.
    fingerprint: data.fingerprint ?? null,
    // A reload with a distinct billing address on the cart resumes unticked,
    // so the customer sees the address they captured rather than losing it.
    // With none yet, a saved billing default that is not the delivery
    // address starts the box unticked so that address is used instead.
    billingSame: data.billingAddress
      ? !addressesDiffer(data.billingAddress, data.shippingAddress)
      : !addressesDiffer(defaultBillingEntry(data.savedAddresses)?.address, data.shippingAddress),
    // Set once the customer ticks or unticks the box themselves; from then
    // on a changed delivery address no longer moves it for them.
    billingTouched: false,
    payError: '',
    // The discount code on the cart, server-owned like the totals.
    coupon: data.coupon ?? null,
    discountError: '',
    addressValid: Boolean(data.addressComplete),
    processing: false,
    paid: false,
  })

  state.method = state.paymentMethods[0]?.handle ?? null

  // GA4 begin_checkout for a host running Tag Manager, once per session.
  trackCheckoutStart(data.uuid, { items: state.items, currency: state.currency })

  // Bounced back from the processing page: the gateway reported the charge
  // failed and the session was reopened for another attempt.
  if (new URLSearchParams(window.location.search).get('payment') === 'failed') {
    state.payError =
      'Your payment could not be completed and you have not been charged. Check your payment details and try again.'
    window.history.replaceState({}, '', window.location.pathname)
  }

  // Re-sync from a fresh `checkout` prop after an Inertia partial reload —
  // options, selection and totals are all server-owned.
  function sync(fresh) {
    state.fulfilmentMethod = fresh.fulfilmentMethod ?? 'shipping'
    state.pickupLocations = fresh.pickupLocations ?? []
    state.pickupLocationId = fresh.pickupLocationId ?? null
    // A browser-supplied origin survives the reload; the host's only
    // replaces nothing.
    state.pickupOrigin = fresh.pickupOrigin ?? state.pickupOrigin
    state.distanceUnit = fresh.distanceUnit ?? null
    state.items = fresh.items ?? []
    state.shippingMethods = fresh.shippingMethods ?? []
    state.pickupOffered = state.pickupOffered || state.shippingMethods.some((m) => m.pickup)
    state.shippingId = fresh.shippingId ?? null
    state.shippingAddress = fresh.shippingAddress ?? null
    state.billingAddress = fresh.billingAddress ?? null
    state.savedAddresses = fresh.savedAddresses ?? []
    state.countries = fresh.countries ?? []
    state.deliveryNotice = fresh.deliveryNotice ?? null
    state.totals = fresh.totals ?? null
    state.coupon = fresh.coupon ?? null
    state.urls = fresh.urls ?? {}
    state.elements = fresh.elements ?? []
    state.paymentMethods = fresh.paymentMethods ?? []
    state.paymentUnavailable = fresh.paymentUnavailable ?? []
    state.fingerprint = fresh.fingerprint ?? null
    state.addressValid = Boolean(fresh.addressComplete)

    if (!state.paymentMethods.some((m) => m.handle === state.method)) {
      state.method = state.paymentMethods[0]?.handle ?? null
    }
  }

  const fmt = (minor) => money(minor, state.currency)

  const subtotal = computed(() => state.items.reduce((s, i) => s + i.price * i.qty, 0))
  const itemCount = computed(() => state.items.reduce((s, i) => s + i.qty, 0))
  const shippingMethod = computed(() => state.shippingMethods.find((m) => m.id === state.shippingId))
  const baseShipping = computed(() => (state.fulfilmentMethod === 'pickup' ? 0 : (shippingMethod.value?.price ?? 0)))

  const breakdown = computed(() => {
    // Server totals win outright — shipping, VAT and discounts are cart
    // calculations, not client arithmetic.
    if (state.totals) {
      return {
        subtotal: state.totals.sub_total,
        baseShipping: state.totals.shipping_total,
        shipping: state.totals.shipping_total,
        discGoods: state.totals.discount_total,
        discShip: 0,
        total: state.totals.total,
        vat: state.totals.tax_total,
      }
    }

    // Discounts only ever come from the server totals above.
    const shipping = baseShipping.value
    const total = subtotal.value + shipping
    const vat = Math.round((total * state.vatRate) / (1 + state.vatRate))
    return { subtotal: subtotal.value, baseShipping: shipping, shipping, discGoods: 0, discShip: 0, total, vat }
  })

  const totalLabel = computed(() => fmt(breakdown.value.total))

  // Core decides whether a code is valid; the reload brings back the cart's
  // coupon and the discounted totals. Resolves true once the code is on.
  function applyDiscount(raw) {
    const code = (raw || '').trim()
    state.discountError = ''
    if (!code) return Promise.resolve(false)

    return new Promise((resolve) => {
      router.post(
        state.urls.coupon,
        { coupon_code: code },
        {
          preserveScroll: true,
          preserveState: true,
          only: ['checkout'],
          onSuccess: () => resolve(true),
          onError: (errors) => {
            state.discountError = errors.coupon_code ?? `"${code}" isn't a valid code.`
            resolve(false)
          },
          onHttpException: (response) => {
            state.discountError =
              response.status === 429 ? 'Too many attempts. Try again in a minute.' : "Couldn't apply that code. Try again."
            resolve(false)
            return false
          },
          onNetworkError: () => {
            state.discountError = "Couldn't apply that code. Try again."
            resolve(false)
            return false
          },
          onCancel: () => resolve(false),
        },
      )
    })
  }

  function removeDiscount() {
    state.discountError = ''
    router.delete(state.urls.coupon, { preserveScroll: true, preserveState: true, only: ['checkout'] })
  }

  // Registered elements placed in a given layout region ('main' | 'summary').
  function elementsIn(region) {
    return state.elements.filter((el) => el.region === region)
  }

  // Persist an element's captured data to the checkout session via its store
  // route, then reload only the `checkout` prop so element data() round-trips.
  // Returns a promise that settles once the visit finishes (success or
  // error), so callers, namely the pending-write flush below, can await the
  // write actually landing rather than firing and forgetting it.
  function storeElement(element, data, options = {}) {
    return new Promise((resolve) => {
      router.post(element.storeUrl, data, {
        preserveScroll: true,
        preserveState: true,
        only: ['checkout'],
        ...options,
        onFinish: (...args) => {
          options.onFinish?.(...args)
          resolve()
        },
      })
    })
  }

  // Components with their own debounced local writes (e.g. OrderDetails'
  // PO reference / delivery notes) register a flush callback here. `pay()`
  // awaits every registered flush before it posts to the pay boundary, so a
  // customer who types a reference and clicks Pay inside the debounce window
  // doesn't lose it. Returns an unregister function for symmetry, though
  // nothing currently unmounts mid-checkout.
  const pendingWrites = new Set()
  function registerPendingWrite(fn) {
    pendingWrites.add(fn)
    return () => pendingWrites.delete(fn)
  }

  // Each flush is isolated: a synchronous throw or a rejected promise from
  // one registrant is swallowed rather than left to reject Promise.all and
  // block payment on a failure that's unrelated to the charge itself.
  async function flushPendingWrites() {
    await Promise.all(
      Array.from(pendingWrites).map((fn) =>
        Promise.resolve()
          .then(() => fn())
          .catch(() => {}),
      ),
    )
  }

  // Options a courier delivers; collection renders through the fulfilment
  // toggle, not the radio list.
  const deliveryMethods = computed(() => state.shippingMethods.filter((m) => !m.pickup))
  const pickupOption = computed(() => state.shippingMethods.find((m) => m.pickup) ?? null)

  // Lunar refuses a pickup order with nowhere to collect it from, so an
  // option alone is not enough.
  const pickupAvailable = computed(() => pickupOption.value !== null && state.pickupLocations.length > 0)
  // With a single location there is nothing to choose: Lunar collects from it
  // whether or not the cart names it.
  const pickupLocation = computed(
    () =>
      state.pickupLocations.find((location) => location.id === state.pickupLocationId) ??
      (state.pickupLocations.length === 1 ? state.pickupLocations[0] : null),
  )
  // Pickup chosen and either nowhere accepts it, or an address is saved and
  // there is still no pickup option (outside the zone, say): the order cannot
  // be created, and the only thing the customer can do about it is switch to
  // delivery. Say that instead of asking for a location that would not help.
  // Before an address exists Lunar offers no options at all, so a missing
  // option then is "not yet", never "unavailable".
  const pickupUnavailable = computed(
    () =>
      state.fulfilmentMethod === 'pickup' &&
      (state.pickupLocations.length === 0 || (state.addressValid && pickupOption.value === null)),
  )
  // The same dead end on the delivering side: an address the couriers will
  // not serve leaves no option to store, so the cart carries no shipping
  // charge and cannot create an order. Nothing upstream notices, so without
  // this the total quietly drops by the delivery charge and Pay fails at the
  // boundary with the generic "cannot be placed right now".
  const deliveryUnavailable = computed(
    () => state.fulfilmentMethod === 'shipping' && state.addressValid && deliveryMethods.value.length === 0,
  )
  // Unavailable because of the saved address: somewhere accepts pickup, an
  // earlier projection offered the option, and this address took it away.
  const pickupUnavailableForAddress = computed(
    () =>
      state.pickupLocations.length > 0 &&
      state.addressValid &&
      pickupOption.value === null &&
      state.pickupOffered,
  )
  const pickupUnavailableMessage = computed(() => (pickupUnavailableForAddress.value ? PICKUP_UNAVAILABLE : PICKUP_NO_LOCATIONS))
  const deliveryUnavailableMessage = computed(() => state.deliveryNotice || DELIVERY_UNAVAILABLE)
  // Several locations on offer and none chosen: pay is blocked until one is.
  const pickupLocationRequired = computed(
    () =>
      state.fulfilmentMethod === 'pickup' &&
      !pickupUnavailable.value &&
      state.pickupLocations.length > 1 &&
      !state.pickupLocationId,
  )

  // Store the delivery address on the cart. Options are address-dependent, so
  // the partial reload re-projects them (and the totals) fresh.
  function storeShippingAddress(payload, options = {}) {
    router.post(state.urls.shippingAddress, payload, {
      preserveScroll: true,
      preserveState: true,
      only: ['checkout'],
      ...options,
    })
  }

  // Store a billing address of the customer's own (the box unticked). Same
  // partial reload as the delivery address: the billing address is a
  // fingerprint input, and the projection brings the new one back.
  function storeBillingAddress(payload, options = {}) {
    router.post(state.urls.billingAddress, payload, {
      preserveScroll: true,
      preserveState: true,
      only: ['checkout'],
      ...options,
    })
  }

  // True once the customer has captured a billing address that is not just
  // the delivery address copied across.
  const billingDiffers = computed(() => addressesDiffer(state.billingAddress, state.shippingAddress))

  // The customer's saved default billing address, if they have one.
  const defaultBilling = computed(() => defaultBillingEntry(state.savedAddresses))

  // The delivery address is often chosen after the page loads, so the
  // default-billing decision is re-made when it changes, until the customer
  // has made the choice themselves or captured a billing address of their own.
  watch(
    () => [state.shippingAddress?.line1, state.shippingAddress?.postcode],
    () => {
      if (state.billingTouched || billingDiffers.value) return

      state.billingSame = !addressesDiffer(defaultBilling.value?.address, state.shippingAddress)
    },
  )

  // GA4 step events for a host running Tag Manager (utils/analytics.js).
  // Shipping is sent once per tier chosen, payment once per method paid with,
  // so a retry or a reselection is not counted twice.
  const trackedShipping = new Set()
  const trackedPayment = new Set()

  function trackShipping(tier) {
    if (!tier || trackedShipping.has(tier)) return

    if (trackCheckoutEvent('add_shipping_info', { items: state.items, currency: state.currency, shipping_tier: tier })) {
      trackedShipping.add(tier)
    }
  }

  function trackPayment(method) {
    const type = method?.handle

    if (!type || trackedPayment.has(type)) return

    if (trackCheckoutEvent('add_payment_info', { items: state.items, currency: state.currency, payment_type: type })) {
      trackedPayment.add(type)
    }
  }

  // Select a shipping option. Optimistic highlight, server-confirmed — the
  // reload brings back the cart's stored selection and recalculated totals.
  function selectShipping(id) {
    const previous = state.shippingId
    state.shippingId = id

    router.post(
      state.urls.shippingOption,
      { shipping_option: id },
      {
        preserveScroll: true,
        preserveState: true,
        only: ['checkout'],
        onSuccess: () => {
          trackShipping(state.shippingMethods.find((m) => m.id === id)?.name)
        },
        onError: () => {
          state.shippingId = previous
        },
      },
    )
  }

  // The fulfilment method is cart state (spec 0015 §B). The server stores or
  // releases the pickup option itself, so this posts no shipping option.
  function setFulfilment(method) {
    if (state.fulfilmentMethod === method) return

    const previous = state.fulfilmentMethod
    state.fulfilmentMethod = method

    router.post(
      state.urls.fulfilment,
      { fulfilment_method: method },
      {
        preserveScroll: true,
        preserveState: true,
        only: ['checkout'],
        onSuccess: () => {
          if (method === 'pickup') trackShipping(pickupOption.value?.name ?? 'Collect')
        },
        onError: () => {
          state.fulfilmentMethod = previous
        },
      },
    )
  }

  function selectPickupLocation(id) {
    const previous = state.pickupLocationId
    state.pickupLocationId = id

    router.post(
      state.urls.pickupLocation,
      { pickup_location: id },
      {
        preserveScroll: true,
        preserveState: true,
        only: ['checkout'],
        onError: () => {
          state.pickupLocationId = previous
        },
      },
    )
  }

  const activePaymentMethod = computed(() => state.paymentMethods.find((m) => m.handle === state.method) ?? null)

  // The active method's own reason pay must wait (spec 0014 §C): a purchase
  // order reference the account requires, say. Server-computed on every
  // projection, so it tracks element edits through the partial reloads.
  const paymentBlocker = computed(() => activePaymentMethod.value?.paymentBlocker ?? null)

  // Whether the checkout knows who is ordering: a signed-in account or a
  // guest email the contact step persisted (the element's props round-trip
  // it). No contact element registered means the host owns that concern.
  const contactKnown = computed(() => {
    const contact = state.elements.find((el) => el.handle === 'contact')
    return !contact || Boolean(contact.props?.signedIn || contact.props?.email)
  })

  // Whether money changes hands at this checkout. False for on-account,
  // offline and other synchronous methods: the order is placed, nothing is
  // paid, and no copy on the page may say otherwise.
  const paysAtCheckout = computed(() => !(activePaymentMethod.value && activePaymentMethod.value.requiresIntent === false))

  // Nothing is charged at the checkout for a synchronous method, so the
  // button must not promise a payment.
  const payLabel = computed(() => (paysAtCheckout.value ? `Pay ${totalLabel.value}` : 'Place order'))

  // The active method's component registers how to confirm with the gateway
  // (e.g. stripe.confirmPayment). Null means nothing client-side to confirm.
  let paymentConfirm = null
  function registerPaymentConfirm(fn) {
    paymentConfirm = fn
  }

  // A gateway component that could not bring its form up says so here, so
  // the pay gate can repeat that copy instead of a raw gateway complaint.
  let paymentFormError = ''
  function setPaymentFormError(message) {
    paymentFormError = message || ''
  }

  // Unpin a session whose gateway confirmation failed. The server reopens it
  // only after the gateway confirms no money was captured; a captured charge
  // completes the order instead, which lands here as `completed`.
  async function releasePaymentPin() {
    try {
      const result = await postJson(state.urls.paymentRelease, {}, 'The payment could not be completed.')

      if (result.outcome === 'completed') {
        window.location.reload()

        return
      }

      if (result.fingerprint) {
        state.fingerprint = result.fingerprint
      }
    } catch {
      // Leave it frozen: the reconciliation sweep owns unconfirmable outcomes.
    }
  }

  async function pay() {
    if (state.processing || !activePaymentMethod.value) return

    // The server refuses every one of these too (spec 0010 §E Gate 2); the
    // point here is that Pay always answers with what is missing.
    if (!contactKnown.value) {
      state.payError = 'Enter your email address so we can send your order confirmation.'
      return
    }

    if (!state.addressValid) {
      state.payError =
        state.fulfilmentMethod === 'pickup'
          ? 'Enter your details above so we know who is collecting.'
          : 'Enter your delivery address to continue.'
      return
    }

    if (pickupUnavailable.value) {
      state.payError = pickupUnavailableMessage.value
      return
    }

    if (deliveryUnavailable.value) {
      state.payError = deliveryUnavailableMessage.value
      return
    }

    if (pickupLocationRequired.value) {
      state.payError = 'Choose where you would like to collect your order.'
      return
    }

    if (paymentBlocker.value) {
      state.payError = paymentBlocker.value
      return
    }

    // A gateway method with nothing registered to confirm means its form
    // never came up (bad key, blocked script, load error). Pinning now would
    // freeze the session and hand the customer the gateway's own wording.
    // A zero total completes server-side whatever the method, so no form is
    // needed there.
    if (activePaymentMethod.value.requiresIntent !== false && breakdown.value.total > 0 && !paymentConfirm) {
      state.payError = paymentFormError || 'The payment form has not loaded. Refresh the page and try again.'
      return
    }

    // The step before payment may never have been a click: a single
    // shipping option the server chose, say. Send it now so the funnel
    // has no gap, then the payment step.
    trackShipping(state.fulfilmentMethod === 'pickup' ? (pickupOption.value?.name ?? 'Collect') : shippingMethod.value?.name)
    trackPayment(activePaymentMethod.value)

    state.processing = true
    state.payError = ''

    // Set once the browser has been told to leave: the button then stays
    // busy for as long as the navigation takes instead of re-arming.
    let leaving = false

    try {
      // Let any debounced element write in flight (or still pending) land
      // before we pin the fingerprint and post to the pay boundary.
      await flushPendingWrites()

      // Collecting, step 2 is "Your details" and is the billing address by
      // definition (spec 0015 §F.1); the choice only exists for delivery.
      const billingFromDelivery = state.billingSame || state.fulfilmentMethod === 'pickup'

      // The box unticked is a promise of a billing address; without one the
      // order validator would refuse at the boundary with a message about
      // the cart, so say what is actually missing here.
      if (!billingFromDelivery && !state.billingAddress) {
        throw new Error('Save your billing address before paying.')
      }

      // Billing defaults to the delivery address unless the customer has
      // captured their own below the payment method.
      if (billingFromDelivery && state.shippingAddress) {
        const a = state.shippingAddress
        const billing = await postJson(
          state.urls.billingAddress,
          {
            first_name: a.firstName,
            last_name: a.lastName,
            company_name: a.companyName,
            line1: a.line1,
            line2: a.line2,
            city: a.city,
            state: a.state,
            postcode: a.postcode,
            country_code: a.countryCode,
            phone: a.phone,
            // The cart state the customer is looking at. The write hands
            // back a fresh fingerprint, so without this the server could
            // not tell a basket changed elsewhere from this address write.
            fingerprint: state.fingerprint,
          },
          'Your billing address could not be saved.',
        )

        // The billing address is a fingerprint input, so this write just
        // changed the live fingerprint. Pin against the one the server
        // computed after the write, or the pay boundary rejects the stale
        // page-load fingerprint on every first pay.
        if (billing?.fingerprint) {
          state.fingerprint = billing.fingerprint
        }
      }

      // Pin the session against exactly what the customer confirmed. A method
      // needing no gateway confirmation (offline / pay-on-collection) — or a
      // zero total — completes server-side right here instead.
      const result = await postJson(
        state.urls.pay,
        {
          fingerprint: state.fingerprint,
          payment_method: state.method,
        },
        'Payment could not be started.',
      )

      if (result.completed) {
        // Order placed, nothing paid: no "payment confirmed" overlay, the
        // busy button carries the customer to the confirmation. Same exit
        // as the gateway path: the processing route settles a completed
        // session straight onto the store's confirmation page.
        leaving = true
        window.location.assign(state.urls.processing)

        return
      }

      // Hand over to the gateway component (3DS, wallet sheets…). A failed
      // or abandoned confirmation leaves the session pinned server-side, so
      // release it before surfacing the error — otherwise every retry 409s
      // against a frozen session until the reconciliation sweep runs.
      if (paymentConfirm) {
        try {
          await paymentConfirm()
        } catch (confirmError) {
          await releasePaymentPin()
          throw confirmError
        }
      }

      // The gateway accepted the confirmation. Hand off to the processing
      // page, which settles the session against the gateway's ACTUAL outcome
      // server-side and forwards to the store's success URL — never trust
      // this client-side signal alone, and never leave the customer parked on
      // the checkout watching a spinner that depends on a webhook arriving.
      state.paid = true
      leaving = true
      window.location.assign(state.urls.processing)
    } catch (error) {
      state.payError = error?.message || 'Payment failed — you have not been charged.'
      state.paid = false

      // A stale-basket refusal means the totals on screen are not the ones
      // the server holds. Bring them in line so the customer checks the
      // real figure and the next Pay pins against it.
      if (error?.field === 'fingerprint') {
        router.reload({ only: ['checkout'], preserveScroll: true, preserveState: true })
      }
    } finally {
      if (!leaving) state.processing = false
    }
  }

  const store = {
    state,
    sync,
    fmt,
    subtotal,
    itemCount,
    shippingMethod,
    deliveryMethods,
    deliveryUnavailable,
    pickupUnavailableMessage,
    deliveryUnavailableMessage,
    pickupOption,
    pickupAvailable,
    pickupUnavailable,
    pickupUnavailableForAddress,
    contactKnown,
    pickupLocation,
    pickupLocationRequired,
    selectPickupLocation,
    baseShipping,
    breakdown,
    totalLabel,
    applyDiscount,
    removeDiscount,
    elementsIn,
    storeElement,
    storeShippingAddress,
    storeBillingAddress,
    billingDiffers,
    defaultBilling,
    selectShipping,
    setFulfilment,
    activePaymentMethod,
    paymentBlocker,
    paysAtCheckout,
    payLabel,
    registerPaymentConfirm,
    setPaymentFormError,
    registerPendingWrite,
    // Exposed so a page that posts to the pay boundary itself (the express
    // confirm squeeze page, spec 0012 SD) can await the same in-flight
    // element writes `pay()` does below, rather than duplicating the set.
    flushPendingWrites,
    postJson,
    pay,
  }

  provide(CHECKOUT_KEY, store)
  return store
}

// `optional: true` returns null instead of throwing when there is no
// <LunarCheckout> ancestor: the host-page express mount (spec 0012 SF) reads
// this to fall back to its own props rather than requiring the full checkout
// provider.
export function useCheckout({ optional = false } = {}) {
  const store = inject(CHECKOUT_KEY, null)

  if (!store && !optional) {
    throw new Error('useCheckout() must be used inside <LunarCheckout>')
  }

  return store
}
