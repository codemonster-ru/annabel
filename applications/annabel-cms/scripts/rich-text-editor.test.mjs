import assert from 'node:assert/strict';
import test from 'node:test';
import { fileURLToPath } from 'node:url';
import vue from '@vitejs/plugin-vue';
import { createServer } from 'vite';
import { createSSRApp } from 'vue';
import { renderToString } from 'vue/server-renderer';

test('rich text segments keep independently named controls outside labels', async () => {
  const server = await createServer({
    root: fileURLToPath(new URL('../', import.meta.url)),
    configFile: false,
    plugins: [vue()],
    server: { middlewareMode: true, watch: null },
    logLevel: 'silent',
  });

  try {
    const { default: RichTextEditor } = await server.ssrLoadModule(
      '/app/Modules/AdminPages/resources/js/components/RichTextEditor.vue',
    );
    const app = createSSRApp(RichTextEditor, {
      modelValue: {
        nodes: [{
          type: 'p',
          children: [
            { type: 'text', text: 'Example' },
            { type: 'link', text: 'Annabel', url: '/annabel' },
          ],
        }],
      },
    });

    const html = await renderToString(app);
    const segments = [...html.matchAll(
      /<div class="rich-editor__segment"[^>]*>(.*?)<\/div>(?=<!--|<div class="rich-editor__segment")/gs,
    )];

    assert.equal(segments.length, 2);
    for (const [, segment] of segments) {
      assert.doesNotMatch(segment, /<label\b/);
      assert.match(segment, /<select\b[^>]*aria-label="Text format"/);
      assert.match(segment, /<input\b[^>]*aria-label="Text"/);
      const removeButton = segment.match(/<button\b[^>]*>(.*?)<\/button>/s);
      assert.ok(removeButton);
      assert.equal(removeButton[1].replace(/<[^>]*>/g, '').trim(), 'Remove');
    }
    assert.doesNotMatch(segments[0][1], /aria-label="Link URL"/);
    assert.match(segments[1][1], /<input\b[^>]*aria-label="Link URL"/);
  } finally {
    await server.close();
  }
});
