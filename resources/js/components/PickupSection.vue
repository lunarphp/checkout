<script setup>
import { computed, ref } from 'vue'
import Icon from './primitives/Icon.vue'
import DeliverySection from './DeliverySection.vue'
import { useCheckout } from '../composables/useCheckout.js'
import { distanceBetween, formatDistance } from '../utils/distance.js'

const { state, pickupUnavailable, pickupUnavailableForAddress, pickupLocationRequired, selectPickupLocation } = useCheckout()

// --- Distance (spec 0015 §A) -------------------------------------------------
//
// Locations that know where they are get a distance from the customer
// origin: the host's, geocoded from the delivery postcode, or the browser's
// on request. Straight line is enough to choose between a few locations.

const locatable = computed(() => state.pickupLocations.some((location) => location.location))
const canLocate = computed(
  () => locatable.value && !state.pickupOrigin && typeof navigator !== 'undefined' && 'geolocation' in navigator,
)
const locating = ref(false)
const locateError = ref('')

// Miles where the delivery country counts in miles, kilometres elsewhere,
// unless the host has said which.
const unit = computed(
  () => state.distanceUnit ?? (['GB', 'US'].includes(state.shippingAddress?.countryCode) ? 'mi' : 'km'),
)

// Nearest first once an origin is known; the server's order until then.
const locations = computed(() => {
  const origin = state.pickupOrigin
  const withDistance = state.pickupLocations.map((location) => ({
    ...location,
    distance: origin && location.location ? distanceBetween(origin, location.location) : null,
  }))

  if (!origin) return withDistance

  return withDistance.sort((a, b) => (a.distance ?? Infinity) - (b.distance ?? Infinity))
})

// Only on the customer's click: no permission prompt on load, and a refusal
// leaves the list exactly as it was.
function useMyLocation() {
  if (locating.value || !canLocate.value) return

  locating.value = true
  locateError.value = ''

  navigator.geolocation.getCurrentPosition(
    (position) => {
      state.pickupOrigin = { latitude: position.coords.latitude, longitude: position.coords.longitude }
      locating.value = false
    },
    () => {
      locateError.value = 'We could not get your location.'
      locating.value = false
    },
    { maximumAge: 300000, timeout: 10000 },
  )
}
</script>

<template>
  <!-- The address block always renders: Lunar needs a shipping address row
       before it can offer the pickup option at all (spec 0015 §F.1). -->
  <DeliverySection variant="pickup" />

  <section class="block" data-block="pickup">
    <div class="block-head">
      <h2 class="block-title">
        <span class="block-step"><span class="num">3</span><span class="chk ico"><Icon name="check" /></span></span>
        Collect from
      </h2>
    </div>

    <!-- Nowhere accepts pickup, no pickup option, or the address took it away: switch to delivery. -->
    <div v-if="pickupUnavailable" class="locked">
      <span class="ico"><Icon name="store" :size="17" /></span>
      {{ pickupUnavailableForAddress ? "Click & collect isn't available for this address." : "Click & collect isn't available right now." }}
    </div>

    <!-- One location: there is nothing to choose, shown read-only. -->
    <div v-else-if="state.pickupLocations.length === 1" class="locked">
      <span class="ico"><Icon name="store" :size="17" /></span>
      <span>
        <strong>{{ state.pickupLocations[0].name }}</strong>
        <span v-for="(line, i) in state.pickupLocations[0].lines" :key="i" class="pmeta"> · {{ line }}</span>
        <span v-if="state.pickupLocations[0].hours" class="pmeta"> · {{ state.pickupLocations[0].hours }}</span>
      </span>
    </div>

    <div v-else role="radiogroup" aria-label="Choose where to collect your order">
      <button
        v-for="location in locations"
        :key="location.id"
        type="button"
        class="pick"
        role="radio"
        :aria-checked="state.pickupLocationId === location.id"
        @click="selectPickupLocation(location.id)"
      >
        <span class="radio" aria-hidden="true"></span>
        <span class="pbody">
          <span class="ptop">
            <span class="pname">{{ location.name }}</span>
            <span v-if="location.distance !== null" class="pprice">{{ formatDistance(location.distance, unit) }}</span>
          </span>
          <span class="pmeta">{{ [...location.lines, location.hours].filter(Boolean).join(' · ') }}</span>
        </span>
      </button>
      <p v-if="pickupLocationRequired" class="help" role="alert">Choose where to collect to continue.</p>

      <button v-if="canLocate" type="button" class="locate" :disabled="locating" @click="useMyLocation">
        <Icon name="locate" :size="15" />
        {{ locating ? 'Finding your location…' : 'Show distances from my location' }}
      </button>
      <p v-if="locateError" class="help" role="alert">{{ locateError }}</p>
    </div>
  </section>
</template>
