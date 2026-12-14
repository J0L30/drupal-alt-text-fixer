<?php

declare(strict_types=1);

namespace Drupal\alt_text_fixer;

/**
 * Finds <img> tags in stored HTML and changes only their alt attribute.
 *
 * DOMDocument is not used on purpose: loading and saving a whole body would
 * re-format the owner's HTML. Here only the bytes of the one <img> tag change,
 * so Undo can put back the exact original tag.
 */
final class HtmlImages {

  /**
   * One <img> tag, with quoted attribute values that may contain ">".
   */
  private const TAG_RE = '/<img\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*>/i';

  /**
   * One attribute: name, then an optional value.
   */
  private const ATTR_RE = '/\s([a-zA-Z_:][-a-zA-Z0-9_:.]*)(?:\s*=\s*("[^"]*"|\'[^\']*\'|[^\s"\'=<>`]+))?/';

  /**
   * Lists the images in a piece of HTML.
   *
   * @param string $html
   *   Stored HTML.
   *
   * @return array
   *   One entry per image, keys: offset, tag, src, alt (NULL when absent),
   *   title, caption_attr (data-caption), decorative.
   */
  public static function find(string $html): array {
    $out = [];
    if (!preg_match_all(self::TAG_RE, $html, $m, PREG_OFFSET_CAPTURE)) {
      return $out;
    }

    foreach ($m[0] as [$tag, $offset]) {
      $attrs = self::attributes($tag);
      $out[] = [
        'offset' => (int) $offset,
        'tag' => $tag,
        'src' => $attrs['src'] ?? '',
        'alt' => array_key_exists('alt', $attrs) ? $attrs['alt'] : NULL,
        'title' => $attrs['title'] ?? '',
        // CKEditor 5 in Drupal keeps the caption in data-caption.
        'caption_attr' => $attrs['data-caption'] ?? '',
        // role="presentation" or aria-hidden="true" is the owner saying
        // "decorative".
        'decorative' => in_array(strtolower($attrs['role'] ?? ''), ['presentation', 'none'], TRUE)
          || strtolower($attrs['aria-hidden'] ?? '') === 'true',
      ];
    }
    return $out;
  }

  /**
   * Reads the attributes of one tag.
   *
   * @param string $tag
   *   One <img> tag.
   *
   * @return array
   *   Lowercase attribute name => decoded value.
   */
  public static function attributes(string $tag): array {
    $inner = (string) preg_replace('/^<img\b|\/?>$/i', '', $tag);
    $out = [];

    if (preg_match_all(self::ATTR_RE, ' ' . $inner, $m, PREG_SET_ORDER)) {
      foreach ($m as $a) {
        $name = strtolower($a[1]);
        if (isset($out[$name])) {
          continue;
        }
        $v = $a[2] ?? '';
        $v = ($v !== '' && ($v[0] === '"' || $v[0] === "'")) ? substr($v, 1, -1) : $v;
        $out[$name] = html_entity_decode($v, ENT_QUOTES | ENT_HTML5, 'UTF-8');
      }
    }
    return $out;
  }

  /**
   * Sets or removes the alt attribute of one tag.
   *
   * @param string $tag
   *   One <img> tag.
   * @param string|null $alt
   *   New alt, or NULL to remove the attribute.
   *
   * @return string
   *   The changed tag. Nothing else in it changes.
   */
  public static function setAlt(string $tag, ?string $alt): string {
    $attr = $alt === NULL ? '' : ' alt="' . htmlspecialchars($alt, ENT_QUOTES | ENT_HTML5, 'UTF-8') . '"';

    // Walking the attributes consumes quoted values whole, so "alt=" inside a
    // title is never touched.
    if (preg_match_all(self::ATTR_RE, $tag, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE, 4)) {
      foreach ($m as $a) {
        if (strtolower($a[1][0]) === 'alt') {
          return substr_replace($tag, $attr, $a[0][1], strlen($a[0][0]));
        }
      }
    }

    if ($alt === NULL) {
      return $tag;
    }
    return substr($tag, 0, 4) . $attr . substr($tag, 4);
  }

  /**
   * Caption of the <figure> the image sits in, if any.
   *
   * @param string $html
   *   Stored HTML.
   * @param int $offset
   *   Byte offset of the <img> tag.
   *
   * @return string
   *   The caption as plain text, or an empty string.
   */
  public static function figcaption(string $html, int $offset): string {
    $before = substr($html, 0, $offset);
    $open = strripos($before, '<figure');

    if ($open === FALSE || stripos($before, '</figure>', $open) !== FALSE) {
      return '';
    }

    $after = substr($html, $offset);
    $close = stripos($after, '</figure>');
    if ($close === FALSE) {
      return '';
    }

    return preg_match('/<figcaption\b[^>]*>(.*?)<\/figcaption>/is', substr($after, 0, $close), $m) ? Rules::clean($m[1]) : '';
  }

  /**
   * Locates one image again at write time.
   *
   * Same position and same src, else the first image with that src.
   *
   * @param array $images
   *   Result of find().
   * @param int $index
   *   Position recorded at scan time.
   * @param string $src
   *   Source recorded at scan time.
   *
   * @return int|null
   *   Index in $images, or NULL when the image is gone.
   */
  public static function locate(array $images, int $index, string $src): ?int {
    if (isset($images[$index]) && $images[$index]['src'] === $src) {
      return $index;
    }
    foreach ($images as $i => $img) {
      if ($img['src'] === $src) {
        return $i;
      }
    }
    return NULL;
  }

  /**
   * Replaces the tag found at $offset with $newTag.
   *
   * @param string $html
   *   Stored HTML.
   * @param int $offset
   *   Byte offset of the old tag.
   * @param string $oldTag
   *   The old tag.
   * @param string $newTag
   *   The new tag.
   *
   * @return string
   *   The HTML with only that tag changed.
   */
  public static function replaceAt(string $html, int $offset, string $oldTag, string $newTag): string {
    return substr_replace($html, $newTag, $offset, strlen($oldTag));
  }

}
