import assert from 'node:assert/strict'
import { after, before, test } from 'node:test'
import vue from '@vitejs/plugin-vue'
import { createServer } from 'vite'
import { createSSRApp, h } from 'vue'
import { renderToString } from 'vue/server-renderer'

// Renders the checkout to a string for each pickup state the server can
// project (spec 0015 §F). The components read a few browser globals at
// import and setup, so the bare minimum is stubbed before they load.
globalThis.window = {
  navigator: { userAgent: 'node' },
  location: { search: '', pathname: '/checkout/session' },
  history: { replaceState() {} },
}

const address = { firstName: 'Terry', lastName: 'Sparks', line1: '1 Trade Counter Way', city: 'London', postcode: 'SE1 1AA', countryCode: 'GB' }
const london = { id: '01LONDON', name: 'London', lines: ['Camberwell', 'SE20 8RA'], location: { latitude: 51.4131, longitude: -0.0554 } }
const dartford = { id: '01DARTFORD', name: 'Dartford', lines: ['Unit 4', 'DA2 6EP'], location: null }

const checkout = (overrides) => ({
  uuid: 'session',
  currency: 'GBP',
  items: [{ id: '1', title: 'Cable', qty: 1, price: 1000 }],
  shippingMethods: [
    { id: 'standard', name: 'Standard delivery', sub: '', price: 495, pickup: false },
    { id: 'collection', name: 'Click & collect', sub: '', price: 0, pickup: true },
  ],
  shippingId: 'collection',
  shippingAddress: address,
  addressComplete: true,
  billingAddress: address,
  totals: { sub_total: 1000, discount_total: 0, shipping_total: 0, tax_total: 200, total: 1200 },
  pickupLocations: [london, dartford],
  pickupLocationId: null,
  pickupOrigin: { latitude: 51.5, longitude: -0.1 },
  distanceUnit: 'mi',
  paymentMethods: [],
  urls: {},
  ...overrides,
})

let server
let LunarCheckout
let ExpressConfirm
let warnings

before(async () => {
  server = await createServer({
    configFile: false,
    plugins: [vue()],
    server: { middlewareMode: true },
    appType: 'custom',
    logLevel: 'error',
  })

  LunarCheckout = (await server.ssrLoadModule('/resources/js/components/LunarCheckout.vue')).default
  ExpressConfirm = (await server.ssrLoadModule('/resources/js/pages/ExpressConfirm.vue')).default
})

after(() => server.close())

// A template that reads a name the store no longer exposes renders, with a
// warning. Failing on any warning is what catches a missed rename.
async function render(component, props) {
  warnings = []

  const app = createSSRApp({ render: () => h(component, props) })
  app.config.warnHandler = (message) => warnings.push(message)

  const html = await renderToString(app)

  assert.deepEqual(warnings, [])

  return html
}

const checked = (html) => (html.match(/aria-checked="true"/g) ?? []).length

test('a delivered cart shows the delivery steps and no pickup section', async () => {
  const html = await render(LunarCheckout, { checkout: checkout({ fulfilmentMethod: 'shipping', shippingId: 'standard' }) })

  assert.match(html, /data-active="shipping"/)
  assert.match(html, /Delivery details/)
  assert.doesNotMatch(html, /data-block="pickup"/)
})

test('a collected cart with several locations and none chosen asks for one', async () => {
  const html = await render(LunarCheckout, { checkout: checkout({ fulfilmentMethod: 'pickup' }) })

  assert.match(html, /data-active="pickup"/)
  assert.match(html, /Unit 4 · DA2 6EP/)
  assert.match(html, /\d miles/)
  assert.match(html, /Choose where to collect to continue/)
  assert.equal(checked(html), 1, 'only the fulfilment toggle is checked')
})

test('a collected cart marks the chosen location and stops asking', async () => {
  const html = await render(LunarCheckout, { checkout: checkout({ fulfilmentMethod: 'pickup', pickupLocationId: dartford.id }) })

  assert.doesNotMatch(html, /Choose where to collect to continue/)
  assert.equal(checked(html), 2, 'the fulfilment toggle and the chosen location')
})

test('a single location is shown read only, with nothing to choose', async () => {
  const html = await render(LunarCheckout, { checkout: checkout({ fulfilmentMethod: 'pickup', pickupLocations: [dartford] }) })

  assert.match(html, /<strong>Dartford<\/strong>/)
  assert.doesNotMatch(html, /role="radiogroup" aria-label="Choose where to collect your order"/)
})

test('collection is unavailable when no location accepts pickup', async () => {
  const html = await render(LunarCheckout, { checkout: checkout({ fulfilmentMethod: 'pickup', pickupLocations: [] }) })

  assert.match(html, /Collection is not available right now/)
  assert.doesNotMatch(html, /for this address/)
})

test('collection is unavailable when the address has no pickup option', async () => {
  const html = await render(LunarCheckout, {
    checkout: checkout({ fulfilmentMethod: 'pickup', shippingId: null, shippingMethods: [{ id: 'standard', name: 'Standard delivery', sub: '', price: 495, pickup: false }] }),
  })

  assert.match(html, /Collection is not available for this address/)
})

test('the express confirm page shows where the order is collected from', async () => {
  const chosen = await render(ExpressConfirm, { checkout: checkout({ fulfilmentMethod: 'pickup', pickupLocationId: dartford.id }) })

  assert.match(chosen, /Collect from/)
  assert.match(chosen, /<span class="ln">Dartford<\/span>/)
  assert.doesNotMatch(chosen, /xc-row-label">Shipping method/)

  const only = await render(ExpressConfirm, { checkout: checkout({ fulfilmentMethod: 'pickup', pickupLocations: [london] }) })

  assert.match(only, /<span class="ln">London<\/span>/)
})
