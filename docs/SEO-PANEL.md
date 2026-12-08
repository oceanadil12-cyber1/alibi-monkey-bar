# SEO & Marketing panel (`/seo/`)

A separate web app at **`/seo/`** (like `/admin/` and `/kds/`) where the Marketing
team and the Software Team manage the website's SEO, blog, tracking codes, custom
code and schema without touching code. Everything is stored in MySQL and every
change goes through **draft → preview → publish**, with a full version history.

Live address: <https://alibiwiltonmanor.com/seo/>

---

## Who can sign in

Accounts are made by an admin in **Admin → Team accounts**. Pick the role:

| Role | SEO panel | Admin panel | Kitchen display |
| --- | --- | --- | --- |
| **Admin** | Everything, plus "Marketing may publish custom code" | Yes | Yes |
| **Software Team** (`developer`) | Everything, including technical settings and publishing code | Yes | Yes |
| **Marketing** (`marketing`) | Pages & SEO, headings, blog, images, tracking, schema, blog settings. Custom code is saved as a draft for the Software Team to publish | No (sent to `/seo/`) | No |
| Staff, Kitchen | No | as before | as before |

The owner account (`admin` + the team password) also works here.

Changing an account's password, role or on/off state signs it out of every panel at
once. The panel has its own session cookie (path `/seo/`), signs out after a period
of inactivity, and every sign-in (and failed sign-in) appears in the admin Activity
log and the sign-in alerts.

---

## What the team can do

| Area | What it covers |
| --- | --- |
| **Dashboard** | SEO health of every page (errors, warnings), drafts waiting to publish, latest changes |
| **Pages & SEO** | Per page: meta title and description (with length counters and a Google preview), URL slug, canonical, index/noindex, follow/nofollow, Open Graph title, description and image (with a social card preview), every heading (change its level H1–H6 or its words; the heading outline is checked), FAQs (FAQPage schema), breadcrumb schema, custom JSON-LD, custom code that applies to the page, team notes |
| **Blog posts** | Title, slug, H1, author, category, tags, published and updated dates (a future date schedules the post), summary, featured image and alt text, introduction, content sections (H2, H3, text, image, bullet list, quote, YouTube video, button, and HTML for the Software Team), automatic table of contents, FAQs, external references (with nofollow), related posts, call to action, meta and social fields, Article / BlogPosting / NewsArticle schema, share buttons. "Insert a link" adds internal links to pages and posts |
| **Images** | Upload (JPG, PNG, WebP, GIF up to 8 MB; made smaller and turned into WebP when the server has GD), browse and pick the site's images |
| **Tracking & analytics** | GA4, Google Tag Manager, Search Console verification, Meta Pixel, TikTok Pixel, LinkedIn Insight, Bing verification, Facebook domain verification, Pinterest. Paste the ID or the whole snippet: the ID is picked out and checked. The official code is added to every page and post. Previews never fire tracking |
| **Custom code** | Any other snippet (Google Ads conversion, chat widgets…), placed in the head, right after `<body>`, after the footer or before `</body>`, on all pages, only on chosen pages, or on all except chosen pages (the blog counts as one choice) |
| **Schema** | Organization / BarOrPub: name, address, phone, hours, logo, price range, cuisine, social profiles; WebSite; breadcrumbs; custom JSON-LD. Invalid JSON can't be published |
| **Change history** | Every save, publish, restore, discard and delete, with who and when. Preview any old version and restore it as the draft |
| **Settings** | Blog name, menu link, intro, posts per page, default call to action. Technical (Software Team and admins only): site address, automatic tags, sitemap, robots.txt, redirects (301/302), template page, safe mode |
| **How to use** | A short guide for the Marketing team |

### Rules that keep the site safe

- **Nothing changes on the website until Publish.** Save draft keeps the work;
  Preview (also before saving) opens the page with a "PREVIEW" bar, `noindex`, and
  no tracking.
- **Errors block publishing** only for things that would break the site: an invalid
  or reserved slug, a bad canonical, invalid JSON-LD, an invalid tracking ID. Other
  checks (title length, missing alt text, heading order…) are warnings.
- **Changing a slug** redirects the old address with a 301 (query strings such as
  `?utm_source=` are kept), rewrites the site's own links to the page, and the old
  address keeps redirecting after later changes too (up to 20 old addresses per page
  or post, shown under the slug field).
- **Safe mode** (Settings) switches off every custom-code snippet at once if
  something breaks. Tracking codes stay on.
- **Custom code** can only be published by the Software Team or an admin, unless an
  admin turns on "Marketing may publish custom code". HTML blocks in blog posts follow
  the same rule. The server enforces this, not just the form.
- **If anything in the SEO layer fails**, visitors get the page's plain HTML file:
  the site never breaks because of the panel.
- The panel sends `noindex` and is disallowed in robots.txt; its private files
  (`seo/inc/`, `api/seo-lib.php`, `api/seo-site.php`) answer 404/403.

---

## How it works (for developers)

```
visitor ──► .htaccess / .router.php ──► api/seo-render.php ──► api/seo-site.php
                                                                    │ reads
                                              api/data/seo/live.json (published snapshot)
                                                                    ▲ rebuilt on every publish
team ──► /seo/ (seo/index.php + seo/inc/) ──► api/seo-lib.php ──► MySQL: seo_items, seo_revisions
```

- **Routing.** `.htaccess` sends `/`, every root `*.html` page, `/blog/`,
  `/blog/{slug}`, `sitemap.xml`, `robots.txt` and unknown addresses to
  `api/seo-render.php` (`.router.php` does the same for the local PHP server).
- **Rendering** (`api/seo-site.php`). The page file is read and decorated with the
  published SEO data: title, description, robots, canonical, Open Graph and Twitter
  tags, JSON-LD, heading changes, tracking codes, custom code, the Blog menu link and
  rewritten links for changed slugs. Blog pages are built from the template page's
  header and footer (Settings → template page, default `about.html`) plus
  `css/blog.css`. Responses carry an ETag (304 when unchanged).
- **Data** (`api/seo-lib.php`). One row per item in `seo_items`
  (`kind` = page, blog, code or settings; `item_key` = file name, post id, snippet id
  or `site` / `tracking` / `schema`). Each row has `draft_json` and `live_json`;
  status is *new* (never published), *live* or *changed* (draft differs from live).
  Every action writes a full copy to `seo_revisions`. Deleting is a soft delete
  (`deleted_at`). All records are merged over defaults in `seo_defaults()`, so new
  fields need no migration.
- **Live snapshot.** Publishing rebuilds `api/data/seo/live.json` from the database,
  so visitors' pages never wait for MySQL. If the file is missing it is rebuilt.
- **Tables** are created by `api/setup.sql` / `db_ensure_schema()`; the
  `admin_users.role` column gets the `developer` and `marketing` values
  automatically (`db_add_missing_columns()`).
- **Panel** (`seo/`). `seo/index.php` signs in, checks CSRF on every POST and routes
  `?page=` to `seo/inc/pages/*.php`. `?api=upload|media|links` serves the editor's
  JSON (`seo/inc/api.php`); `?preview=` renders previews (`seo/inc/preview.php`). It
  reuses the admin panel's helpers and styles (`admin/inc/ui.php`, `admin.css`) plus
  `seo/assets/seo.css` and `seo/assets/seo.js`. Its Content Security Policy allows
  no inline scripts.
- **Uploads** go to `images/blog/YEAR/` with a random suffix in the name; the file's
  real type is checked, not its name. The folder must be writable on the server.

### Deploying

`make-upload-package.ps1` includes `seo/`, `css/blog.css` and the new `api/seo-*.php`
files. After uploading:

1. Open `/seo/` once: the tables are created if missing.
2. In **Admin → Team accounts**, create accounts with the Marketing or Software Team
   role.
3. In **SEO → Settings**, set **Site address** to `https://alibiwiltonmanor.com` so
   canonical and social links always use the main domain (blank = the address the
   visitor used).
4. In **SEO → Schema**, check the business details (hours, phone, address) and
   publish: the Organization schema goes live only after that.
5. Add the tracking IDs under **Tracking & analytics** and publish.
6. Make sure `images/blog/` can be created and written by PHP, and that `api/data/`
   stays writable (it already is for the rest of the site).
