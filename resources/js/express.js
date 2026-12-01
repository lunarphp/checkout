import { createApp, h, reactive } from 'vue'
import { registerElement } from './composables/elements.js'
import ExpressWalletsHost from './components/ExpressWalletsHost.vue'
import StripeExpress from './components/payments/StripeExpress.vue'

// Standalone express mount for host pages outside the checkout bundle
// (spec 0012 SF). The host passes the server-side Express::projection()
// output, the checkout start URL and the cart total; session minting stays
// lazy (first wallet interaction, see StripeExpress's ensureSession()).
//
// This is its own Vite entry/bundle: a separate page load to the checkout
// app's own app.js, so components register into a registry instance of
// their own rather than sharing one with a running checkout app.
registerElement('stripe-express', StripeExpress)

/**
 * Mounts the wallet region on a host page. `fulfilmentMethod` is the cart's own
 * fulfilment method, 'shipping' or 'pickup' (spec 0015 §G): there is no
 * <LunarCheckout> ancestor to read it from here, and a wallet that assumes
 * shipping asks for a shipping address and a courier rate, which overwrites
 * a customer's pickup choice. The host owns that switch and can flip it
 * after the mount, so the method rides in a reactive holder and the returned
 * unmount function carries an `update()` the host calls when its own
 * projection changes.
 */
export function mountExpress(el, { methods, startUrl, amount, currency = 'GBP', fulfilmentMethod = 'shipping' }) {
  const cart = reactive({ fulfilmentMethod })

  const app = createApp({
    render: () => h(ExpressWalletsHost, { methods, startUrl, amount, currency, fulfilmentMethod: cart.fulfilmentMethod }),
  })
  app.mount(el)

  const unmount = () => app.unmount()

  unmount.update = ({ fulfilmentMethod: method }) => {
    if (method !== undefined) {
      cart.fulfilmentMethod = method
    }
  }

  return unmount
}
