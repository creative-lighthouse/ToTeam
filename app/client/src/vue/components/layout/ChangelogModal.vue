<!--
  Neuigkeiten je Version aus CHANGELOG.md (utils/changelog.js); geöffnet über die
  Versionsnummer im Profilmenü.

    <ChangelogModal ref="changelogModal" />
    changelogModal.value.open()
-->
<template>
  <AppModal ref="modal" class="changelog-modal" title="Neuigkeiten" @close="close">
    <p v-if="!releases.length" class="changelog-modal_empty">Noch keine Einträge.</p>

    <article v-for="(release, index) in releases" :key="release.version" class="changelog-modal_release">
      <header class="changelog-modal_release-head">
        <h3 class="changelog-modal_version">ToTeam v{{ release.version }}</h3>
        <span v-if="index === 0" class="changelog-modal_current">Aktuell</span>
        <time v-if="release.date" class="changelog-modal_date">{{ release.date }}</time>
      </header>

      <template v-for="(block, b) in release.blocks" :key="b">
        <h4 v-if="block.type === 'heading'" class="changelog-modal_heading">
          <InlineText :text="block.text" />
        </h4>
        <p v-else-if="block.type === 'paragraph'" class="changelog-modal_text">
          <InlineText :text="block.text" />
        </p>
        <ul v-else class="changelog-modal_list">
          <li v-for="(item, i) in block.items" :key="i"><InlineText :text="item" /></li>
        </ul>
      </template>
    </article>
  </AppModal>
</template>

<script setup>
import { ref, h } from 'vue'
import AppModal from '@components/ui/AppModal.vue'
import { RELEASES, parseInline } from '@utils/changelog'

const releases = RELEASES
const modal = ref(null)

// **fett** ohne v-html: Text in Teile zerlegen, fette als <strong>
const InlineText = props => parseInline(props.text).map(part => (part.bold ? h('strong', part.text) : part.text))
InlineText.props = ['text']

function open() {
  modal.value?.open()
}

function close() {
  modal.value?.close()
}

defineExpose({ open, close })
</script>
