<?php

declare(strict_types=1);

namespace Drupal\alt_text_fixer;

/**
 * Deterministic EN/FR/AR alt text rules.
 *
 * Language detection, issue detection and suggestions. This class has no
 * Drupal calls on purpose: the rules are the heart of the module, so they
 * must be testable with plain PHP and give the same answer for the same input
 * (no AI, no network). The rules match the Lycorax Alt Text Fixer WordPress
 * plugin and Joomla extension, so all three agree on what a "bad" alt is.
 */
final class Rules {

  /**
   * Supported suggestion languages.
   */
  public const LANGS = ['en', 'fr', 'ar'];

  /**
   * Maximum alt length; screen readers and search engines cut longer text.
   */
  public const MAX_ALT = 125;

  /**
   * Arabic script block (covers Arabic, Persian and Urdu letters).
   */
  public const ARABIC_RE = '/[\x{0600}-\x{06FF}]/u';

  /**
   * Words that say nothing about the picture, in the three languages.
   */
  public const GENERIC_RE = '/^(image|img|photo|picture|product|produit|untitled|sans titre|dsc|img_\d+|\d+|صورة|منتج|بدون عنوان)$/iu';

  /**
   * Angle words read from file names, per language.
   */
  public const ANGLES = [
    'en' => [
      'FRONT' => 'front view',
      'BACK' => 'back view',
      'LEFT' => 'left side view',
      'RIGHT' => 'right side view',
      'SIDE' => 'side view',
      'TOP' => 'top view',
      'BOTTOM' => 'sole view',
      'SOLE' => 'sole view',
      'DETAIL' => 'close-up detail',
      'ZOOM' => 'close-up detail',
      'LIFESTYLE' => 'worn on model',
      'MODEL' => 'worn on model',
      'PAIR' => 'pair view',
    ],
    'fr' => [
      'FRONT' => 'vue de face',
      'BACK' => 'vue de dos',
      'LEFT' => 'vue du côté gauche',
      'RIGHT' => 'vue du côté droit',
      'SIDE' => 'vue de côté',
      'TOP' => 'vue de dessus',
      'BOTTOM' => 'vue de la semelle',
      'SOLE' => 'vue de la semelle',
      'DETAIL' => 'gros plan sur les détails',
      'ZOOM' => 'gros plan sur les détails',
      'LIFESTYLE' => 'porté par un modèle',
      'MODEL' => 'porté par un modèle',
      'PAIR' => 'vue de la paire',
    ],
    'ar' => [
      'FRONT' => 'منظر أمامي',
      'BACK' => 'منظر خلفي',
      'LEFT' => 'منظر جانبي أيسر',
      'RIGHT' => 'منظر جانبي أيمن',
      'SIDE' => 'منظر جانبي',
      'TOP' => 'منظر علوي',
      'BOTTOM' => 'منظر النعل',
      'SOLE' => 'منظر النعل',
      'DETAIL' => 'لقطة مقرّبة للتفاصيل',
      'ZOOM' => 'لقطة مقرّبة للتفاصيل',
      'LIFESTYLE' => 'يرتديه عارض',
      'MODEL' => 'يرتديه عارض',
      'PAIR' => 'منظر للزوج',
    ],
  ];

  /**
   * French file-name words mapped onto the same angles ("chaussure-dos.jpg").
   */
  public const FILE_ALIASES = [
    'FACE' => 'FRONT',
    'AVANT' => 'FRONT',
    'DOS' => 'BACK',
    'ARRIERE' => 'BACK',
    'COTE' => 'SIDE',
    'DESSUS' => 'TOP',
    'SEMELLE' => 'SOLE',
    'DETAILS' => 'DETAIL',
    'CLOSEUP' => 'DETAIL',
    'MODELE' => 'MODEL',
    'PAIRE' => 'PAIR',
  ];

  /**
   * Accented letters folded when the intl extension is missing.
   */
  private const ACCENTS = [
    'à' => 'a',
    'â' => 'a',
    'ä' => 'a',
    'ç' => 'c',
    'é' => 'e',
    'è' => 'e',
    'ê' => 'e',
    'ë' => 'e',
    'î' => 'i',
    'ï' => 'i',
    'ô' => 'o',
    'ö' => 'o',
    'ù' => 'u',
    'û' => 'u',
    'ü' => 'u',
    'ÿ' => 'y',
    'À' => 'A',
    'Â' => 'A',
    'Ç' => 'C',
    'É' => 'E',
    'È' => 'E',
    'Ê' => 'E',
    'Î' => 'I',
    'Ô' => 'O',
    'Ù' => 'U',
    'Û' => 'U',
  ];

  /**
   * Strips tags, decodes entities and collapses whitespace.
   *
   * @param mixed $s
   *   Any text or HTML.
   *
   * @return string
   *   Plain, trimmed text.
   */
  public static function clean($s): string {
    $s = (string) $s;
    $s = (string) preg_replace('/<[^>]*>/', ' ', $s);
    $s = html_entity_decode($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $s = (string) preg_replace('/\s+/u', ' ', $s);
    return trim($s);
  }

  /**
   * Character length that counts Arabic letters as one each.
   *
   * @param string $s
   *   The text.
   *
   * @return int
   *   Number of characters.
   */
  public static function len(string $s): int {
    return mb_strlen($s, 'UTF-8');
  }

  /**
   * Lowercase that also works for accented letters.
   *
   * @param string $s
   *   The text.
   *
   * @return string
   *   The lowercased text.
   */
  public static function lower(string $s): string {
    return mb_strtolower($s, 'UTF-8');
  }

  /**
   * Normalizes a language code: "fr-FR", "fr_CA", "ar" become "fr" or "ar".
   *
   * @param mixed $v
   *   Language code.
   *
   * @return string|null
   *   A supported language, or NULL.
   */
  public static function normLang($v): ?string {
    if (preg_match('/^([a-z]{2})(?:[-_]|$)/', strtolower(trim((string) $v)), $m) && in_array($m[1], self::LANGS, TRUE)) {
      return $m[1];
    }
    return NULL;
  }

  /**
   * Counts Arabic and Latin letters.
   *
   * @param string $s
   *   The text.
   *
   * @return int[]
   *   Arabic count, Latin count.
   */
  private static function scriptCounts(string $s): array {
    $ar = preg_match_all(self::ARABIC_RE, $s);
    $latin = preg_match_all('/[A-Za-z\x{00C0}-\x{00FF}]/u', $s);
    return [(int) $ar, (int) $latin];
  }

  /**
   * Language of a set of texts by script.
   *
   * @param string[] $texts
   *   Content titles.
   *
   * @return string|null
   *   "ar" when the titles are mostly Arabic, else NULL.
   */
  public static function scriptLang(array $texts): ?string {
    [$ar, $latin] = self::scriptCounts(implode(' ', array_filter(array_map('strval', $texts))));
    return ($ar > 20 && $ar > $latin) ? 'ar' : NULL;
  }

  /**
   * Site language: the owner's setting, the site language, then the titles.
   *
   * @param string $override
   *   One of "auto", "mixed", "en", "fr" or "ar".
   * @param string $locale
   *   Site language code, for example "fr".
   * @param string[] $texts
   *   Sample of content titles.
   *
   * @return array
   *   Keys: lang, source, forced and, for "mixed", mixed.
   */
  public static function detectLang($override, $locale, array $texts = []): array {
    $o = strtolower((string) $override);

    if ($o === 'mixed') {
      // The site language is still the fallback for names with no signal.
      $base = self::detectLang('auto', $locale, $texts);
      $base['source'] = 'mixed';
      $base['mixed'] = TRUE;
      return $base;
    }

    if (in_array($o, self::LANGS, TRUE)) {
      return ['lang' => $o, 'source' => 'override', 'forced' => TRUE];
    }

    $l = self::normLang($locale);
    if ($l && $l !== 'en') {
      return ['lang' => $l, 'source' => 'locale', 'forced' => FALSE];
    }

    // English is the default install language, so it is weak evidence: the
    // script of the titles can overrule it.
    $s = self::scriptLang($texts);
    if ($s) {
      return ['lang' => $s, 'source' => 'titles_script', 'forced' => FALSE];
    }

    return [
      'lang' => $l ?: 'en',
      'source' => $l ? 'locale' : 'default',
      'forced' => FALSE,
    ];
  }

  /**
   * Language for one alt.
   *
   * The words added to an alt must follow the script of the title it is
   * built from, or the alt mixes RTL and LTR text and reads badly in a screen
   * reader.
   *
   * @param mixed $title
   *   The title the alt is built from.
   * @param string $siteLang
   *   Site language.
   * @param bool $forced
   *   TRUE when the owner forced one language.
   * @param bool $perName
   *   TRUE in "mixed" mode: each title picks its own language.
   *
   * @return string
   *   One of en, fr, ar.
   */
  public static function altLangFor($title, string $siteLang, bool $forced = FALSE, bool $perName = FALSE): string {
    if ($forced) {
      return $siteLang;
    }
    if ($perName) {
      return self::textLang($title, $siteLang);
    }

    $t = (string) $title;
    [$ar, $latin] = self::scriptCounts($t);

    if ($ar > $latin) {
      return 'ar';
    }
    if ($siteLang !== 'ar' || !$latin) {
      return $siteLang;
    }
    return preg_match('/[éèêàçùœ]|\b(de|du|des|en|pour|avec|la|le|les)\b/iu', $t) ? 'fr' : 'en';
  }

  /**
   * File name without folder, query, fragment, extension or size suffix.
   *
   * @param mixed $src
   *   Image URL, path or stream URI.
   *
   * @return string
   *   The bare file name.
   */
  public static function fileBase($src): string {
    $f = (string) $src;
    $f = (string) preg_replace('/[?#].*$/', '', $f);
    $f = basename(str_replace('\\', '/', $f));
    $f = rawurldecode($f);
    $f = (string) preg_replace('/\.[a-z0-9]+$/i', '', $f);
    $f = (string) preg_replace('/(-\d+x\d+|-scaled|-rotated|@\dx)$/i', '', $f);
    return $f;
  }

  /**
   * Judges an alt the way a screen reader user and a search engine would.
   *
   * @param mixed $alt
   *   The alt text.
   * @param mixed $title
   *   Title of the content the image is in.
   * @param array $seen
   *   Lowercase alt => how many images use it.
   * @param mixed $src
   *   Image address.
   *
   * @return string[]
   *   Issue codes; empty means the alt is fine.
   */
  public static function altIssues($alt, $title = '', array $seen = [], $src = ''): array {
    $a = self::clean($alt);
    if ($a === '') {
      return ['missing'];
    }

    $out = [];
    $low = self::lower($a);
    $count = isset($seen[$low]) ? (int) $seen[$low] : 0;
    $base = trim(self::lower((string) preg_replace('/[_-]+/', ' ', self::fileBase($src))));

    if ($base !== '' && $low === $base) {
      $out[] = 'filename';
    }
    if (self::len($a) < 5 || preg_match(self::GENERIC_RE, $a)) {
      $out[] = 'generic';
    }
    if (!str_contains($a, ' ') && preg_match('/\.(jpe?g|png|webp|gif|avif)$|^[\w-]*\d{3,}[\w-]*$|_/i', $a)) {
      $out[] = 'filename';
    }
    if (self::len($a) > self::MAX_ALT) {
      $out[] = 'too_long';
    }
    if ($count > 1) {
      $out[] = 'duplicate';
    }
    if (preg_match('/^(image|picture|photo) of /i', $a) || preg_match('/^(image|photo) d[eu] /i', $a) || preg_match('/^صورة (لـ?|ل)/u', $a)) {
      $out[] = 'redundant_prefix';
    }
    if ((string) $title !== '' && self::lower(self::clean($title)) === $low && $count > 1) {
      $out[] = 'title_only';
    }

    return array_values(array_unique($out));
  }

  /**
   * Cuts at a word boundary, max 125 characters including the ellipsis.
   *
   * @param string $s
   *   The text.
   *
   * @return string
   *   The text, at most 125 characters long.
   */
  public static function cap(string $s): string {
    if (self::len($s) <= self::MAX_ALT) {
      return $s;
    }
    $cut = mb_substr($s, 0, self::MAX_ALT - 1, 'UTF-8');
    $cut = (string) preg_replace('/\s+\S*$/u', '', $cut);
    $cut = (string) preg_replace('/[\s,،\-–]+$/u', '', $cut);
    return $cut . '…';
  }

  /**
   * Angle key (FRONT, BACK...) named in a file name.
   *
   * @param mixed $src
   *   Image address.
   *
   * @return string|null
   *   Angle key, or NULL.
   */
  public static function angleFromFile($src): ?string {
    $file = basename((string) preg_replace('/[?#].*$/', '', (string) $src));

    if (class_exists('Normalizer')) {
      $file = (string) \Normalizer::normalize($file, \Normalizer::FORM_D);
    }
    else {
      $file = strtr($file, self::ACCENTS);
    }

    $file = strtoupper((string) preg_replace('/[\x{0300}-\x{036f}]/u', '', $file));
    $keys = array_merge(array_keys(self::ANGLES['en']), array_keys(self::FILE_ALIASES));

    foreach ($keys as $k) {
      if (preg_match('/(^|[_\-.\s])' . $k . '([_\-.\s]|$)/', $file)) {
        return self::FILE_ALIASES[$k] ?? $k;
      }
    }
    return NULL;
  }

  /**
   * Is this text just a camera or file name ("IMG_1234", "a1b2c3d4e5")?
   *
   * @param mixed $s
   *   The text.
   *
   * @return bool
   *   TRUE when the text names a file rather than describing a picture.
   */
  public static function looksLikeFilename($s): bool {
    $s = trim((string) $s);

    return $s === ''
      // Camera, phone and chat app names: IMG_1234, DSC_0042, PXL_2026...,
      // "WhatsApp Image 2026-10-01 at 10.22.33", IMG-20260101-WA0001.
      || (bool) preg_match('/^(img|image|dsc[nf]?|pxl|mvimg|gopr|dji|cimg|pict|imag|photo|pic|screenshot|screen shot|capture|capture d.(é|e)cran|whatsapp image|whatsapp|wa)[\s_\-.]*\d[\d\s_\-.]*((at|à)[\d\s_\-.]+)?(wa\d+)?(\s*\(\d+\))?$/iu', $s)
      // Words that only say "a picture": image-2, unnamed (1), sans-titre.
      || (bool) preg_match('/^(image|img|photo|picture|pic|untitled|sans[\s_-]?titre|unnamed|download|t(é|e)l(é|e)chargement|file|fichier|product|produit)([\s_\-.]*\d+)?(\s*\(\d+\))?$/iu', $s)
      || (bool) preg_match('/^[\w-]*\d{4,}[\w-]*$/', $s)
      // Hashes and UUIDs from upload tools and CDNs (at least one digit, so
      // "facade-decade" stays a word).
      || (bool) preg_match('/^(?=[a-f0-9-]*\d)[a-f0-9-]{12,}$/i', $s);
  }

  /**
   * Is the image file named like a camera or app made it?
   *
   * Only flagged: renaming files can break links, so the module never renames
   * them.
   *
   * @param mixed $src
   *   Image address.
   *
   * @return bool
   *   TRUE for names such as "IMG_1234.jpg" or "WhatsApp Image ...".
   */
  public static function isCameraFilename($src): bool {
    $base = trim(self::fileBase($src));
    if ($base === '') {
      return FALSE;
    }
    // Upload tools add "-1", "-2" when a name is taken ("IMG_1234-1.jpg").
    $base = (string) preg_replace('/-\d{1,2}$/', '', $base);
    return self::looksLikeFilename($base) || self::looksLikeFilename(str_replace(['_', '-'], ' ', $base));
  }

  /**
   * Language of one text: Arabic script, else French or English words.
   *
   * @param mixed $text
   *   The text.
   * @param mixed $fallback
   *   Language used when the text gives no clue.
   *
   * @return string
   *   One of en, fr, ar.
   */
  public static function textLang($text, $fallback = 'en'): string {
    $t = self::clean($text);
    $fallback = in_array($fallback, self::LANGS, TRUE) ? $fallback : 'en';
    [$ar, $latin] = self::scriptCounts($t);

    if ($ar > $latin) {
      return 'ar';
    }
    if (!$latin) {
      return $fallback;
    }

    $fr = preg_match_all('/[éèêëàâçùûîïôœ]|\b(de|du|des|en|pour|avec|la|le|les|et|au|aux|un|une|sans|sur|homme|femme|enfant)\b/iu', $t);
    $en = preg_match_all('/\b(the|and|for|with|of|in|on|men|mens|women|womens|kids|set|pack)\b/i', $t);

    if ($fr > $en) {
      return 'fr';
    }
    if ($en > $fr) {
      return 'en';
    }
    // A Latin name with no clue keeps the site language, unless the site is
    // Arabic, where a Latin name is far more likely English than Arabic.
    return $fallback === 'ar' ? 'en' : $fallback;
  }

  /**
   * Text of the last heading (h1-h6) before an image in a piece of HTML.
   *
   * @param mixed $html
   *   Body HTML.
   * @param string[] $needles
   *   Strings that locate the image (the exact <img> tag, the file name).
   *
   * @return string
   *   The heading text, or an empty string.
   */
  public static function headingNear($html, array $needles): string {
    $html = (string) $html;
    $pos = FALSE;

    foreach ($needles as $n) {
      $n = (string) $n;
      if ($n === '') {
        continue;
      }
      $p = strpos($html, $n);
      if ($p !== FALSE && ($pos === FALSE || $p < $pos)) {
        $pos = $p;
      }
    }

    if ($pos === FALSE) {
      return '';
    }
    if (!preg_match_all('/<h([1-6])\b[^>]*>(.*?)<\/h\1>/is', substr($html, 0, $pos), $m)) {
      return '';
    }

    $text = self::clean(end($m[2]));
    return self::len($text) >= 3 ? self::cap($text) : '';
  }

  /**
   * Suggestion for one image.
   *
   * Order: a caption is the owner's own description (high); a real image
   * title is close (medium); the nearest heading, the file name or the parent
   * title are only hints (review); with no honest context the alt is left
   * empty rather than inventing what is in the picture (manual).
   *
   * @param array $img
   *   Keys: src, caption, title, parent_title, heading, position.
   * @param mixed $lang
   *   One of en, fr, ar.
   *
   * @return array
   *   Keys: alt, confidence, lang.
   */
  public static function suggestMediaAlt(array $img, $lang = 'en'): array {
    $l = in_array($lang, self::LANGS, TRUE) ? $lang : 'en';
    $caption = self::clean($img['caption'] ?? '');
    $title = self::clean($img['title'] ?? '');
    $parent = self::clean($img['parent_title'] ?? '');
    $heading = self::clean($img['heading'] ?? '');
    $src = (string) ($img['src'] ?? '');
    $base = self::fileBase($src);

    $fromFile = (string) preg_replace('/[_-]+/', ' ', $base);
    $fromFile = (string) preg_replace('/\b\d{3,}\b|\b[a-f0-9]{8,}\b/i', '', $fromFile);
    $fromFile = trim((string) preg_replace('/\s+/u', ' ', $fromFile));

    $angle = self::angleFromFile($src);

    // Count only words of 2+ letters: "logo-a" is not a description. Angle
    // words are skipped: "teapot-back.jpg" names one thing plus a view, so the
    // page title with the translated view says more than "Teapot back".
    $angleWords = array_merge(array_keys(self::ANGLES['en']), array_keys(self::FILE_ALIASES));
    $words = 0;
    foreach (explode(' ', $fromFile) as $w) {
      if (self::len($w) >= 2 && !ctype_digit($w) && !($angle && in_array(strtoupper($w), $angleWords, TRUE))) {
        ++$words;
      }
    }

    // Latin file names can't be told apart between English and French, so
    // they serve both; Arabic only reuses a file name written in Arabic.
    $fileOk = $l === 'ar' ? (bool) preg_match(self::ARABIC_RE, $fromFile) : TRUE;

    $titleIsReal = $title !== '' && self::len($title) > 5
      && !self::looksLikeFilename($title)
      && self::lower($title) !== self::lower($base)
      && self::lower($title) !== self::lower($fromFile);

    if ($caption !== '') {
      $alt = $caption;
      $conf = 'high';
    }
    elseif ($titleIsReal) {
      $alt = $title;
      $conf = 'medium';
    }
    elseif ($heading !== '') {
      $alt = $heading;
      $conf = 'review';
    }
    elseif ($words >= 2 && $fileOk && !self::looksLikeFilename($base)) {
      $alt = self::ucfirst($fromFile) . ($parent !== '' && self::lower($parent) !== self::lower($fromFile) ? ' - ' . $parent : '');
      $conf = 'review';
    }
    elseif ($parent !== '') {
      $alt = $parent . ' - ' . ($angle ? self::ANGLES[$l][$angle] : self::imageLabel($l, (int) ($img['position'] ?? 1)));
      $conf = 'review';
    }
    else {
      $alt = '';
      $conf = 'manual';
    }

    return ['alt' => self::cap(self::clean($alt)), 'confidence' => $conf, 'lang' => $l];
  }

  /**
   * Builds "image 2" in the right language.
   *
   * @param string $l
   *   Language.
   * @param int $pos
   *   Position of the image in its content, from 1.
   *
   * @return string
   *   The label.
   */
  private static function imageLabel(string $l, int $pos): string {
    $pos = max(1, $pos);
    return $l === 'ar' ? 'صورة ' . $pos : 'image ' . $pos;
  }

  /**
   * Multibyte-safe ucfirst.
   *
   * @param string $s
   *   The text.
   *
   * @return string
   *   The text with a capital first letter.
   */
  private static function ucfirst(string $s): string {
    return mb_strtoupper(mb_substr($s, 0, 1, 'UTF-8'), 'UTF-8') . mb_substr($s, 1, NULL, 'UTF-8');
  }

}
