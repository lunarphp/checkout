import assert from 'node:assert/strict'
import { after, before, test } from 'node:test'
import vue from '@vitejs/plugin-vue'
import { router } from '@inertiajs/vue3'
import { createServer } from 'vite'
import { createSSRApp } from 'vue'
import { renderToString } from 'vue/server-renderer'

// Applying a discount code awaits an Inertia visit. Each way that visit can
// end must settle the promise and, unless the customer cancelled, say why.
globalThis.window = {
  navigator: { userAgent: 'node' },
  location: { search: '', pathname: '/checkout/session' },
  history: { replaceState() {} },
}

let server
let createCheckout

before(async () => {
  server = await createServer({
    configFile: false,
    plugins: [vue()],
    server: { middlewareMode: true },
    appType: 'custom',
    logLevel: 'error',
  })
  ;({ createCheckout } = await server.ssrLoadModule('/resources/js/composables/useCheckout.js'))
})

after(() => server.close())

/** Apply a code while the visit ends through the given callback. */
async function applyEndingWith(end) {
  const post = router.post
  router.post = (url, data, options) => end(options)

  try {
    let store

    // The store provides itself, so it is created inside a component's setup.
    await renderToString(
      createSSRApp({
        setup() {
          store = createCheckout({ uuid: 'session', currency: 'GBP', items: [], urls: { coupon: '/checkout/session/coupon' } })

          return () => null
        },
      }),
    )

    const applied = await Promise.race([
      store.applyDiscount('SAVE10'),
      new Promise((resolve) => setTimeout(() => resolve('pending'), 200)),
    ])

    return { applied, error: store.state.discountError }
  } finally {
    router.post = post
  }
}

test('a rejected code shows the server message', async () => {
  const result = await applyEndingWith((o) => o.onError({ coupon_code: 'The coupon code is invalid.' }))

  assert.deepEqual(result, { applied: false, error: 'The coupon code is invalid.' })
})

test('a throttled attempt asks the customer to wait', async () => {
  const result = await applyEndingWith((o) => o.onHttpException({ status: 429 }))

  assert.deepEqual(result, { applied: false, error: 'Too many attempts. Try again in a minute.' })
})

for (const status of [403, 419, 500]) {
  test(`a ${status} response still tells the customer it failed`, async () => {
    const result = await applyEndingWith((o) => o.onHttpException({ status }))

    assert.deepEqual(result, { applied: false, error: "Couldn't apply that code. Try again." })
  })
}

test('a network failure settles and tells the customer it failed', async () => {
  const result = await applyEndingWith((o) => o.onNetworkError(new Error('offline')))

  assert.deepEqual(result, { applied: false, error: "Couldn't apply that code. Try again." })
})

test('a cancelled visit settles without an error', async () => {
  const result = await applyEndingWith((o) => o.onCancel())

  assert.deepEqual(result, { applied: false, error: '' })
})
