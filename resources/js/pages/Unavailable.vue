<script setup>
import { ref } from 'vue'
import BrandHead from '../components/BrandHead.vue'
import Icon from '../components/primitives/Icon.vue'
import { useCheckoutTheme } from '../composables/useCheckoutTheme.js'

/**
 * Checkout is closed for now (a payment method the store registered cannot be
 * used as configured). Rendered by the package's exception renderer with a
 * 503: the basket is untouched, so the customer is sent back to it with
 * whichever support contacts the store configured.
 */
const props = defineProps({
  support: { type: Object, default: () => ({}) },
  backUrl: { type: String, default: '/' },
  merchant: { type: String, default: 'Store' },
  theme: { type: Object, default: () => ({}) },
  branding: { type: Object, default: () => ({}) },
})

const root = ref(null)
useCheckoutTheme(root, () => props.theme)
</script>

<template>
  <div ref="root" class="lunar-checkout">
    <div class="processing-page">
      <BrandHead :merchant="merchant" :logo="branding.logo" :logo-alt="branding.logoAlt" :back-url="backUrl" />

      <div class="processing-card" role="status">
        <span class="ico processing-slow-ico"><Icon name="circle-alert" :size="26" /></span>
        <h1 class="processing-title">Checkout is temporarily unavailable</h1>
        <p class="processing-copy">
          We cannot take payments right now. Your basket has been saved, so please try again
          shortly or contact the store.
        </p>
        <ul v-if="support.phone || support.email" class="processing-support">
          <li v-if="support.phone">
            <a :href="`tel:${support.phone.replace(/\s+/g, '')}`">{{ support.phone }}</a>
          </li>
          <li v-if="support.email">
            <a :href="`mailto:${support.email}`">{{ support.email }}</a>
          </li>
        </ul>
        <a :href="backUrl" class="btn btn-secondary unavailable-back">Back to your basket</a>
      </div>
    </div>
  </div>
</template>
