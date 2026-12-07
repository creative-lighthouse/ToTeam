import { setup } from '@storybook/vue3-vite'
import { createPinia } from 'pinia'

import '../app/client/src/scss/main.scss'

setup((app) => {
  app.use(createPinia())
  // Stories laufen ohne Router — Links werden zu einfachen Ankern
  app.component('RouterLink', {
    props: { to: { type: [String, Object], default: '' } },
    template: '<a href="#" @click.prevent><slot /></a>',
  })
})

/** @type {import('@storybook/vue3-vite').Preview} */
const preview = {
  parameters: {
    controls: {
      matchers: {
        color: /(background|color)$/i,
        date: /Date$/i,
      },
    },
  },
}

export default preview
