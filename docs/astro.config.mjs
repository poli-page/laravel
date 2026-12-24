import { defineConfig } from 'astro/config';
import { fileURLToPath } from 'node:url';
import mdx from '@astrojs/mdx';
import starlight from '@astrojs/starlight';
import { unified } from '@astrojs/markdown-remark';

import { withTheme } from './src/preset/theme/with-theme.js';
import { rehypeInlineCodeBreaks } from './src/preset/theme/inline-code-breaks.js';
import {
  polipagePreset,
  enforcePageShape,
} from './src/preset/index.js';
import { canonicalSlugsNoHome } from './src/lint/canonical-slugs-no-home.js';

// The preset lives at docs/src/preset/. It's vendored from the
// sdk-docs-preset reference repo; see docs/src/preset/README.md.
// The `@preset` alias is what every MDX file uses to import shared
// components (e.g. `@preset/components/ApiKeyCallout.astro`) and the
// shared CSS path (`@preset/styles/poli-page.css`).
const presetRoot = fileURLToPath(new URL('./src/preset', import.meta.url));

// Pages embed their code from the example app's files: `@example-app/…?raw`.
const exampleAppRoot = fileURLToPath(new URL('../example-app', import.meta.url));

// The page-set lint, with the integration profile (the preset's canonical-slugs
// lint minus its `index.mdx` requirement: the site has no home page). It goes in both places:
// `markdown.processor` lints `.md` pages, `mdx()` lints `.mdx` pages.
const lint = [enforcePageShape, [canonicalSlugsNoHome, { profile: 'integration' }]];

// Run `astro build` from this folder (`npm run build` in docs/): the preset
// and the lint read the pages from the working directory.
export default defineConfig({
  site: 'https://poli-page.github.io',
  base: '/laravel',
  // The site has no home page: `/` opens the Install page.
  redirects: { '/': '/laravel/getting-started/install/' },
  vite: {
    resolve: {
      alias: { '@preset': presetRoot, '@example-app': exampleAppRoot },
    },
  },
  markdown: {
    processor: unified({ remarkPlugins: lint, rehypePlugins: [rehypeInlineCodeBreaks] }),
  },
  integrations: [
    starlight(
      withTheme(
        polipagePreset({
          profile: 'integration',
          framework: 'Laravel',
          repo: 'poli-page/laravel',
        }),
      ),
    ),
    // After starlight(), so Starlight uses this mdx() instead of its own.
    // No `rehypePlugins` here: `.mdx` pages inherit the processor's list, where Starlight and
    // Expressive Code add their own plugins. A list given to mdx() would replace it.
    mdx({ optimize: true, gfm: true, remarkPlugins: lint }),
  ],
});
