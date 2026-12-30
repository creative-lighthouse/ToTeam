import AppDisclosure from './AppDisclosure.vue'

export default {
  title: 'Design System/AppDisclosure',
  component: AppDisclosure,
  tags: ['autodocs'],
  args: {
    title: 'Vergangene Termine (3)',
    defaultOpen: false,
    disabled: false,
  },
  render: (args) => ({
    components: { AppDisclosure },
    setup: () => ({ args }),
    template: `
      <div style="max-width: 460px">
        <AppDisclosure v-bind="args">
          <p>Inhalt des Bereichs.</p>
        </AppDisclosure>
      </div>`,
  }),
}

export const Closed = {}

export const Open = {
  args: { defaultOpen: true },
}

export const WithSummary = {
  render: (args) => ({
    components: { AppDisclosure },
    setup: () => ({ args }),
    template: `
      <div style="max-width: 460px">
        <AppDisclosure v-bind="args" :heading-level="3">
          <template #title>Budgets</template>
          <template #summary>120 € von 500 €</template>
          <p>Inhalt des Bereichs.</p>
        </AppDisclosure>
      </div>`,
  }),
}
