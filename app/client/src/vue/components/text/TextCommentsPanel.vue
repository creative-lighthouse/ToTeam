<template>
  <aside class="text-side-panel text-comments-panel no-print" aria-label="Kommentare">
    <header class="text-side-panel_head">
      <MessageSquareIcon :size="16" />
      <h2>Kommentare<span v-if="threads.length"> ({{ threads.length }})</span></h2>
      <button type="button" class="text-side-panel_close" aria-label="Kommentare ausblenden" title="Kommentare ausblenden" @click="$emit('close')">
        <XIcon :size="16" />
      </button>
    </header>

    <div ref="scroller" class="text-side-panel_body">
      <!-- Neuer Kommentar an der markierten Stelle -->
      <form v-if="comments.draft" class="text-comments-panel_thread is-active text-comments-panel_draft" @submit.prevent="submitDraft">
        <blockquote class="text-comments-panel_quote">{{ comments.draft.quote }}</blockquote>
        <textarea
          ref="draftInput"
          v-model="draftText"
          class="input text-comments-panel_input"
          rows="3"
          maxlength="5000"
          placeholder="Kommentar schreiben…"
          aria-label="Kommentar"
          @keydown.enter.ctrl.prevent="submitDraft"
          @keydown.enter.meta.prevent="submitDraft"
          @keydown.esc.prevent="comments.draft = null"
        ></textarea>
        <div class="text-comments-panel_form-actions">
          <AppButton size="small" variant="secondary" type="button" @click="comments.draft = null">Abbrechen</AppButton>
          <AppButton size="small" type="submit" :disabled="busy || !draftText.trim()">Kommentieren</AppButton>
        </div>
      </form>

      <p v-if="!threads.length && !comments.draft" class="text-comments-panel_empty">
        Noch keine Kommentare.
        <template v-if="comments.canCreate"> Markiere eine Stelle im Text und tippe auf „Kommentieren“.</template>
        <template v-else-if="canComment"> Im Modus „Kommentieren“ kannst du Stellen im Text markieren und kommentieren.</template>
      </p>

      <article
        v-for="thread in threads"
        :key="thread.ID"
        :ref="el => threadEls.set(thread.ID, el)"
        class="text-comments-panel_thread"
        :class="{ 'is-active': comments.activeId === thread.ID, 'is-orphan': !isPlaced(thread) }"
        @click="activate(thread)"
      >
        <blockquote class="text-comments-panel_quote" :title="isPlaced(thread) ? 'Zur Stelle springen' : undefined">{{ thread.Quote }}</blockquote>
        <p v-if="!isPlaced(thread)" class="text-comments-panel_orphan">Die Stelle steht so nicht mehr im Text.</p>

        <div v-for="comment in [thread, ...thread.Replies]" :key="comment.ID" class="text-comments-panel_comment" :class="{ 'is-reply': comment.ParentID }">
          <div class="text-comments-panel_meta">
            <AppAvatar :src="comment.Author?.Avatar" :alt="comment.Author?.Name || ''" :name="comment.Author?.Name || '?'" img-class="text-comments-panel_avatar" />
            <strong>{{ comment.Author?.Name || 'Unbekannt' }}</strong>
            <time :datetime="comment.Created" :title="fullDate(comment.Created)">{{ shortDate(comment.Created) }}</time>
            <span v-if="comment.EditedAt" class="text-comments-panel_edited" :title="fullDate(comment.EditedAt)">(bearbeitet)</span>
          </div>

          <form v-if="editingId === comment.ID" class="text-comments-panel_edit" @submit.prevent="saveEdit(comment)" @click.stop>
            <textarea
              v-model="editText"
              class="input text-comments-panel_input"
              rows="3"
              maxlength="5000"
              aria-label="Kommentar bearbeiten"
              @keydown.enter.ctrl.prevent="saveEdit(comment)"
              @keydown.enter.meta.prevent="saveEdit(comment)"
              @keydown.esc.prevent="editingId = null"
            ></textarea>
            <div class="text-comments-panel_form-actions">
              <AppButton size="small" variant="secondary" type="button" @click="editingId = null">Abbrechen</AppButton>
              <AppButton size="small" type="submit" :disabled="busy || !editText.trim()">Speichern</AppButton>
            </div>
          </form>
          <AppLinkifiedText v-else :text="comment.Content" class="text-comments-panel_text" />

          <div class="text-comments-panel_actions" @click.stop>
            <button
              type="button"
              class="text-comments-panel_like"
              :class="{ 'is-active': comment.Liked }"
              :aria-pressed="!!comment.Liked"
              :title="comment.Liked ? 'Gefällt mir nicht mehr' : 'Gefällt mir'"
              :disabled="likeBusy.has(comment.ID)"
              @click="toggleLike(comment)"
            >
              <ThumbsUpIcon :size="14" />
              <span v-if="comment.LikeCount">{{ comment.LikeCount }}</span>
            </button>
            <button v-if="!comment.ParentID" type="button" class="text-comments-panel_link" @click="startReply(thread)">Antworten</button>
            <button v-if="comment.CanEdit" type="button" class="text-comments-panel_link" @click="startEdit(comment)">Bearbeiten</button>
            <button v-if="comment.CanDelete" type="button" class="text-comments-panel_link text-comments-panel_link--danger" @click="remove(comment)">Löschen</button>
          </div>
        </div>

        <form v-if="replyTo === thread.ID" class="text-comments-panel_reply" @submit.prevent="submitReply(thread)" @click.stop>
          <textarea
            :ref="el => el && (replyInput = el)"
            v-model="replyText"
            class="input text-comments-panel_input"
            rows="2"
            maxlength="5000"
            placeholder="Antworten…"
            aria-label="Antwort"
            @keydown.enter.ctrl.prevent="submitReply(thread)"
            @keydown.enter.meta.prevent="submitReply(thread)"
            @keydown.esc.prevent="replyTo = null"
          ></textarea>
          <div class="text-comments-panel_form-actions">
            <AppButton size="small" variant="secondary" type="button" @click="replyTo = null">Abbrechen</AppButton>
            <AppButton size="small" type="submit" :disabled="busy || !replyText.trim()">Antworten</AppButton>
          </div>
        </form>
      </article>
    </div>
  </aside>
</template>

<script setup>
import { ref, computed, watch, nextTick } from 'vue'
import { MessageSquareIcon, ThumbsUpIcon, XIcon } from '@lucide/vue'
import { useTextStore } from '@stores/text'
import { toast } from '@utils/toast'
import AppAvatar from '@components/ui/AppAvatar.vue'
import AppButton from '@components/ui/AppButton.vue'
import AppLinkifiedText from '@components/ui/AppLinkifiedText.vue'

/**
 * Kommentarspalte einer Text-Seite (Desktop rechts, auf schmalen Bildschirmen
 * unten). `comments` ist der Kontext aus TextPageView: list, draft, activeId,
 * positions (Kommentar-ID → Position im Text; fehlt = losgelöst), jump(id).
 */
const props = defineProps({
  page: { type: Object, required: true },
  comments: { type: Object, required: true },
  canComment: { type: Boolean, default: false },
})
defineEmits(['close'])

const store = useTextStore()
const scroller = ref(null)
const draftInput = ref(null)
const threadEls = new Map()
const draftText = ref('')
const replyTo = ref(null)
const replyText = ref('')
let replyInput = null
const editingId = ref(null)
const editText = ref('')
const busy = ref(false)
const likeBusy = ref(new Set())

const isPlaced = thread => props.comments.positions?.[thread.ID] !== undefined

// In der Reihenfolge des Textes, losgelöste am Ende (älteste zuerst)
const threads = computed(() => [...props.comments.list].sort((a, b) => {
  const pa = props.comments.positions?.[a.ID]
  const pb = props.comments.positions?.[b.ID]
  if (pa === undefined && pb === undefined) return a.ID - b.ID
  if (pa === undefined) return 1
  if (pb === undefined) return -1
  return pa - pb || a.ID - b.ID
}))

const dateShort = new Intl.DateTimeFormat('de-DE', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' })
const dateFull = new Intl.DateTimeFormat('de-DE', { dateStyle: 'full', timeStyle: 'short' })
const parse = value => new Date(String(value).replace(' ', 'T'))
const shortDate = value => (value ? dateShort.format(parse(value)) : '')
const fullDate = value => (value ? dateFull.format(parse(value)) : '')

// Neuer Kommentar: Eingabe fokussieren
watch(() => props.comments.draft, async draft => {
  draftText.value = ''
  if (!draft) return
  await nextTick()
  scroller.value?.scrollTo({ top: 0, behavior: 'smooth' })
  draftInput.value?.focus()
})

// Aktiver Kommentar (Klick im Text): in der Liste sichtbar machen
watch(() => props.comments.activeId, id => {
  if (id) nextTick(() => threadEls.get(id)?.scrollIntoView({ behavior: 'smooth', block: 'nearest' }))
})

function activate(thread) {
  props.comments.activeId = thread.ID
  props.comments.jump?.(thread.ID)
}

function setList(response) {
  if (!response?.success) {
    toast.error('Fehler', { text: response?.error || 'Kommentar konnte nicht gespeichert werden.' })
    return false
  }
  props.comments.list = response.data.comments
  return true
}

async function submitDraft() {
  const content = draftText.value.trim()
  if (!content || busy.value || !props.comments.draft) return
  busy.value = true
  try {
    const { quote, prefix, suffix } = props.comments.draft
    const response = await store.createComment(props.page.ID, { content, quote, prefix, suffix })
    if (setList(response)) {
      props.comments.draft = null
      props.comments.activeId = response.data.id
    }
  } finally {
    busy.value = false
  }
}

async function startReply(thread) {
  editingId.value = null
  replyTo.value = thread.ID
  replyText.value = ''
  props.comments.activeId = thread.ID
  await nextTick()
  replyInput?.focus()
}

async function submitReply(thread) {
  const content = replyText.value.trim()
  if (!content || busy.value) return
  busy.value = true
  try {
    if (setList(await store.createComment(props.page.ID, { content, parentId: thread.ID }))) {
      replyTo.value = null
    }
  } finally {
    busy.value = false
  }
}

function startEdit(comment) {
  replyTo.value = null
  editingId.value = comment.ID
  editText.value = comment.Content
}

async function saveEdit(comment) {
  const content = editText.value.trim()
  if (!content || busy.value) return
  busy.value = true
  try {
    if (setList(await store.updateComment(comment.ID, content))) editingId.value = null
  } finally {
    busy.value = false
  }
}

async function remove(comment) {
  const replies = comment.Replies?.length
  const question = replies
    ? `Kommentar samt ${replies} Antwort${replies === 1 ? '' : 'en'} löschen?`
    : 'Kommentar löschen?'
  if (!confirm(question)) return
  busy.value = true
  try {
    if (setList(await store.deleteComment(comment.ID))) {
      if (props.comments.activeId === comment.ID) props.comments.activeId = null
      toast.success('Kommentar gelöscht')
    }
  } finally {
    busy.value = false
  }
}

async function toggleLike(comment) {
  likeBusy.value.add(comment.ID)
  try {
    const response = await store.likeComment(comment.ID)
    if (response?.success) {
      comment.Liked = response.data.Liked
      comment.LikeCount = response.data.LikeCount
    }
  } finally {
    likeBusy.value.delete(comment.ID)
  }
}
</script>
