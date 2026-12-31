# `poli-page/laravel` example app

Minimal Laravel 13 app demonstrating every public method of the Poli Page PHP SDK through the Laravel package. Each route or command corresponds 1:1 to a step in the SDK's canonical demo ([`examples/demo.php`](https://github.com/poli-page/sdk-php/blob/main/examples/demo.php)). The demo explorer lives at `GET /`.

## Setup

```bash
cd example-app
composer install
php artisan serve
```

The example app reads `POLI_PAGE_API_KEY` (a `pp_sandbox_…` key) and, optionally, `POLI_PAGE_BASE_URL` from the environment or from `example-app/.env` (Laravel loads it; it is gitignored). The demo renders the `getting-started` project's `welcome` template, which every organization has in its `sandbox` environment. If your organization renamed, deleted or unpublished that project, the demo answers `404 PROJECT_NOT_FOUND` or `404 PROJECT_NOT_IN_ENVIRONMENT`: use a fresh organization.

```bash
echo 'POLI_PAGE_API_KEY=pp_sandbox_…' > .env
```

## The interactive demo

Open `http://localhost:8000/`. It is the shared Poli Page demo explorer (vendored in `public/poli-demo/`, stamped by `STAMP.json`): pick a call, edit its fields, run it, and see the handler's own SDK call and the result. The calls come from `public/demo-manifest.json`; a test checks that each call's code appears verbatim in its controller and that the manifest `version` is the pinned package version. The calls on a stored document wait for `POST /documents`.

## Snippets

`snippets/` holds the code the documentation site shows and the repository's README links to, laid out as in a Laravel app. These files are not part of this app: the package's `tests/Unit/DocsSnippetsTest.php` runs them, and `tests/Unit/DocsSnippetsFeatureTest.php` runs the test the Testing page shows (`snippets/tests/`). The signatures of the API page (`snippets/api/`) are not run: `DocsSnippetsTest.php` compares them with `src/`.

## JSON routes (mirror SDK demo steps 1, 2, 4–9)

| SDK demo step | URL | What it does |
|---|---|---|
| 1. `render->pdf()` | `GET /render/pdf` | Returns the welcome PDF as `application/pdf`. |
| 2. `render->pdfStream()` | `GET /render/stream` | Same PDF but via PSR-7 stream + `StreamedResponse`. |
| 2b. `render->preview()` | `GET /render/preview` | The paginated HTML preview, with no PDF and no stored document. |
| 4. `render->document()` | `POST /documents` | Stores the document, returns its descriptor as JSON (every field, plus `id`). |
| 5. `documents->get(id)` | `GET /documents/{id}` | 302 to the presigned PDF URL for a client that sends no `Accept` header or asks for `text/html` (a browser navigation). Any other `Accept`, the `*/*` of the demo page and of `curl` among them, gets the descriptor as JSON (`presignedPdfUrl` included). |
| 6. `documents->thumbnails(id)` | `GET /documents/{id}/thumbnails` | Page thumbnails, as a JSON array with each image in base64 under `data`. |
| 7. `documents->preview(id)` | `GET /documents/{id}/preview` | Stored document's HTML preview. |
| 8. `documents->delete(id)` | `DELETE /documents/{id}` | Soft-delete, `204 No Content`. |
| 8b. `documents->proof(id)` | `GET /documents/{id}/proof` | The proof of the document's generation and its signed `jws`, as JSON. |
| 8c. `documents->verify(sha256)` | `GET /documents/{id}/verify` | The stored documents whose PDF has this document's `sha256` (`409 DOCUMENT_HASH_UNAVAILABLE` when it has none). |
| 9. Error handling | `GET /errors/not-found` | Renders `getting-started` with template `does-not-exist`. The package's error handler answers `404` with the error's `toPayload()` body: `code` (`TEMPLATE_NOT_FOUND`), `message`, `status` and `requestId`. |
| 10. `auth->whoami()` | `GET /me` | The identity of the API key, its key and its organization, as JSON. |

The render routes (`GET /render/pdf`, `GET /render/stream`, `POST /render/file`, `POST /documents`) take optional query parameters `project`, `template` and `name`, defaulting to `getting-started`, `welcome` and `SDK Demo`: `GET /render/pdf?template=does-not-exist` answers the `404 TEMPLATE_NOT_FOUND` payload, `GET /render/pdf?name=Ada` renders `data: { name: "Ada" }`. `GET /documents/{id}/thumbnails` takes `shortSide` (the short side of each page in pixels, an integer; the API checks its bounds) and `format` (`png`, `jpeg`, `webp`), each left to the API's default when absent or blank; other values answer `400` with a JSON body.

`GET /render/preview` takes the same `project`, `template` and `name` as the other render routes.

## Commands

| SDK demo step | Command |
|---|---|
| 3. `renderToFile()` | `php artisan app:demo:render-to-file` |
| (package smoke test) | `php artisan poli-page:render --project=getting-started --template=welcome` |

## Quick smoke

```bash
curl -o welcome.pdf http://localhost:8000/render/pdf
open welcome.pdf
```

If you see a styled welcome PDF, the package + SDK + your API key all work end-to-end.
