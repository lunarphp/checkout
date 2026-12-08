<script setup>
import { onBeforeUnmount, onMounted, ref } from 'vue'
import BrandHead from '../components/BrandHead.vue'
import Icon from '../components/primitives/Icon.vue'
import { useCheckoutTheme } from '../composables/useCheckoutTheme.js'

/**
 * Post-confirmation landing (CheckoutController::processing). The server has
 * already tried to settle the session against the gateway before rendering
 * this; landing here means the outcome is still in flight. Poll the same
 * endpoint: each poll re-settles server-side, and the redirect it eventually
 * issues (success URL, or back to the checkout on failure) is followed.
 *
 * When the payment cannot be confirmed yet (the polling window runs out, or
 * reconciliation has already handed the session to the store) the page
 * holds: the customer is told not to pay again and given the checkout
 * reference to quote, with whichever support contacts the store configured.
 */
const props = defineProps({
  pollUrl: { type: String, required: true },
  stalled: { type: Boolean, default: false },
  reference: { type: String, default: '' },
  support: { type: Object, default: () => ({}) },
  merchant: { type: String, default: 'Store' },
  theme: { type: Object, default: () => ({}) },
  branding: { type: Object, default: () => ({}) },
})

const root = ref(null)
useCheckoutTheme(root, () => props.theme)

// After this many quiet polls, stop hammering the gateway and level with the
// customer: reconciliation keeps settling the payment, or hands it to the store.
const MAX_POLLS = 24
const holding = ref(props.stalled)

let timer = null
let polls = 0

async function poll() {
  try {
    const response = await fetch(props.pollUrl, {
      credentials: 'same-origin',
      redirect: 'follow',
      headers: { Accept: 'text/html' },
    })

    if (response.url && response.url !== props.pollUrl) {
      window.location.assign(response.url)

      return
    }
  } catch {
    // Transient network blip: the next poll covers it.
  }

  polls += 1

  if (polls >= MAX_POLLS) {
    holding.value = true

    return
  }

  timer = setTimeout(poll, 2500)
}

onMounted(() => {
  if (!holding.value) {
    timer = setTimeout(poll, 2500)
  }
})

onBeforeUnmount(() => clearTimeout(timer))
</script>

<template>
  <div ref="root" class="lunar-checkout">
    <div class="processing-page">
      <BrandHead :merchant="merchant" :logo="branding.logo" :logo-alt="branding.logoAlt" />

      <div class="processing-card" role="status" aria-live="polite">
        <template v-if="!holding">
          <span class="spinner processing-spinner"></span>
          <h1 class="processing-title">Confirming your payment</h1>
          <p class="processing-copy">
            Your payment has been submitted. Hold on a moment while we confirm it with your bank
            and place your order. Do not refresh or close this page just yet.
          </p>
        </template>
        <template v-else>
          <span class="ico processing-slow-ico"><Icon name="clock" :size="26" /></span>
          <h1 class="processing-title">We're confirming your payment</h1>
          <p class="processing-copy">
            We have not been able to confirm your payment yet. You have not been charged twice,
            so please do not pay again. It is safe to close this page. Contact us quoting your
            checkout reference and we will confirm your order.
          </p>
          <div v-if="reference" class="processing-reference">
            <span class="processing-reference-label">Checkout reference</span>
            <code class="processing-reference-value">{{ reference }}</code>
          </div>
          <ul v-if="support.phone || support.email" class="processing-support">
            <li v-if="support.phone">
              <a :href="`tel:${support.phone.replace(/\s+/g, '')}`">{{ support.phone }}</a>
            </li>
            <li v-if="support.email">
              <a :href="`mailto:${support.email}`">{{ support.email }}</a>
            </li>
          </ul>
        </template>
      </div>
    </div>
  </div>
</template>
