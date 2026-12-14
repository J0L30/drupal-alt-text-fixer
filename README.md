# Alt Text Fixer

Alt Text Fixer finds images with missing, weak or copied alt text in your
content and custom blocks, fills in the easy ones with one click, and lets you
undo every change exactly.

Suggestions come in English, French or Arabic and are built only from what is
already on your site: the figure caption, the image title, the nearest
heading, a readable file name, or the content title. When there is no honest
context, nothing is suggested.

- Download: https://j0l30.github.io/drupal-alt-text-fixer/ (latest:
  [alt_text_fixer-1.0.0.zip](https://j0l30.github.io/drupal-alt-text-fixer/download/alt_text_fixer-1.0.0.zip),
  checksums in [SHA256SUMS.txt](https://j0l30.github.io/drupal-alt-text-fixer/download/SHA256SUMS.txt))
- Bug reports and suggestions:
  [GitHub Issues](https://github.com/J0L30/drupal-alt-text-fixer/issues)
- Security problems: report privately, see [SECURITY.md](SECURITY.md).

A drupal.org project page is planned; until then GitHub is the home of the
module.


## Table of contents

- Requirements
- Installation
- Configuration
- What it does
- Privacy and security
- Known limitations
- Uninstalling
- Maintainers


## Requirements

- Drupal 10.3 or later, or Drupal 11.
- PHP 8.1 or later.
- The core Text module. The core Image, Block Content and Node modules are
  used when they are enabled.

No other modules or libraries are needed.


## Installation

Install as you would normally install a contributed Drupal module. For further
information, see
[Installing Drupal Modules](https://www.drupal.org/docs/extending-drupal/installing-drupal-modules).

With Composer: `composer require drupal/alt_text_fixer`, then
`drush en alt_text_fixer`.


## Configuration

1. Give the **Administer Alt Text Fixer** permission only to trusted roles
   (Administration > People > Permissions). It is marked "restrict access".
2. Open Administration > Configuration > Search and metadata >
   **Alt Text Fixer**.
3. Press **Scan**, read the lists, then press **Fix all…**. A preview shows
   exactly what will be written before anything changes.
4. Optional: on the **Settings** tab, choose the suggestion language, the
   batch size, and whether to serve the SEO extras (off by default).


## What it does

- **Scan** checks every image in formatted text fields (`text_with_summary`,
  `text_long`, `text`, including summaries) and the alt of core image fields,
  on nodes and custom blocks, in every translation. It flags alt text that is
  missing or empty, a file or camera name (`IMG_1234`, `WhatsApp Image ...`),
  generic ("image", "photo"), starts with "Image of", is longer than 125
  characters, or is reused on many images. Image files named by a camera or
  app are flagged too, but never renamed. The result is a score out of 100.
- **Fix all** first shows a dry-run preview, then writes alt text only where
  it is missing, empty, or a file or camera name. Everything else is listed for
  review by hand. Decorative images (`role="presentation"`,
  `aria-hidden="true"`, or an image field whose alt input is switched off) are
  never touched.
- **Language**: suggestions follow each translation's language, else the site
  language. Words added to an alt follow the script of the title they come
  from, so Arabic and Latin text are never mixed in one alt. You can force one
  language, or let each title choose ("mixed").
- **Headings**: an image with no caption or title gets the text of the nearest
  heading above it, marked "review".
- **Undo** puts back the exact original `<img>` tag, byte for byte, for every
  image it changed. If an editor changed that tag after the fix, only the alt
  attribute is restored and the editor's other changes are kept.
- **Revisions**: every Fix all and Undo is saved through the entity API as a
  new revision with the log message "Alt Text Fixer" (or "Alt Text Fixer:
  undo"), so the change shows in the revision history and other modules see a
  normal save.
- **Big sites**: Scan, Fix all and Undo run with the Batch API in small steps
  (20 items by default).
- **SEO extras** (optional, off by default): `/llms.txt` and
  `/alt-text-fixer-image-sitemap.xml`, built from published content that an
  anonymous visitor may view. A real `llms.txt` file in the web root is served
  by the web server first and always wins.


## Privacy and security

- **Fully local.** Scanning and suggestions run on your own server with fixed
  rules. No AI service and no API key.
- **No outgoing requests.** The module never contacts another server: no
  update pings of its own, no analytics, no fonts or scripts from a CDN.
- **No telemetry, no personal data.** The module stores only image data in
  its own two tables: content type and ID, field name, image address, alt text,
  the content title and, for Undo, the original `<img>` tag. It stores no user
  names, IP addresses or visitor data. Its log messages name only the content
  type and ID. The revisions it creates record the acting user, as every
  Drupal revision does.
- **What becomes public:** only if SEO extras is switched on, `/llms.txt` and
  the image sitemap list titles, links and image addresses of published content
  that anonymous visitors can already view. Switch it off and both answer
  "Page not found" at once.
- **Least privilege:** one permission of its own, **Administer Alt Text
  Fixer**, marked "restrict access". Writing also needs update access to each
  content item; items the user may not edit, or that have a newer draft, are
  skipped.
- **CSRF:** every action that changes data is a Drupal form (POST with a form
  token): Scan, the Fix all and Undo confirmation forms, and the settings. No
  plain link changes data. The two SEO routes are read-only GET routes.
- **Escaping:** all output goes through render arrays (`#plain_text`) and Twig
  auto-escaping. Alt text written into HTML is escaped with
  `htmlspecialchars()`. The XML sitemap escapes every value.
- **Database:** every query uses the Database API with placeholders.
- **Uninstall** drops both tables and deletes the module configuration. See
  below.


## Known limitations

- Media entities (Media Library) are not scanned yet; images placed through
  Media show their alt from the media item.
- Content with a newer draft (Content Moderation) is skipped so drafts are not
  overwritten.
- Image field alt values cannot be marked decorative per image in core, so an
  empty image field alt is treated as missing unless the field's alt input is
  switched off.


## Uninstalling

Uninstalling drops the `alt_text_fixer_items` and `alt_text_fixer_originals`
tables, deletes the `alt_text_fixer.settings` configuration and clears cached
SEO files. Alt text already written into your content stays, and so do the
revisions created by Fix all and Undo, as part of your content history. Run
Undo before uninstalling if you want the original alt text back.


## Maintainers

- Youssef Ferri, Lycorax Technologies

Made with love by Youssef Ferri, Lycorax Technologies
