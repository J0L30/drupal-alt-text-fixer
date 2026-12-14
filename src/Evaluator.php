<?php

declare(strict_types=1);

namespace Drupal\alt_text_fixer;

/**
 * Pure scan logic: turns what is known about one image into a record.
 */
final class Evaluator {

  /**
   * Confidence levels, best first. "manual" is never applied by Fix all.
   */
  public const CONFIDENCE = ['high', 'medium', 'review', 'manual'];

  /**
   * Builds the scan record for one image.
   *
   * @param array $img
   *   Keys: alt (NULL = no alt attribute), src, title, caption, parent_title,
   *   heading, position, decorative (TRUE when the owner marked the image as
   *   decorative).
   * @param array $seen
   *   Lowercase alt => number of images using it.
   * @param array $lang
   *   Keys lang, forced and mixed, from Rules::detectLang().
   *
   * @return array
   *   Keys: issues, camera, suggestion, confidence, lang, fixable.
   */
  public static function evaluate(array $img, array $seen, array $lang): array {
    $siteLang = $lang['lang'] ?? 'en';
    $forced = !empty($lang['forced']);
    $src = (string) ($img['src'] ?? '');
    $alt = $img['alt'] ?? NULL;
    $ctxTitle = (string) ($img['parent_title'] ?? '');

    $issues = Rules::altIssues((string) $alt, $ctxTitle, $seen, $src);
    $camera = Rules::isCameraFilename($src);

    $titleForLang = $ctxTitle !== '' ? $ctxTitle : (string) ($img['title'] ?? '');
    $altLang = Rules::altLangFor($titleForLang, $siteLang, $forced, !empty($lang['mixed']));

    $suggestion = '';
    $confidence = 'manual';

    if ($issues) {
      $s = Rules::suggestMediaAlt($img, $altLang);
      $suggestion = $s['alt'];
      $confidence = $s['confidence'];

      // Suggesting the text the image already has would "fix" nothing.
      if ($suggestion !== '' && Rules::lower($suggestion) === Rules::lower(Rules::clean((string) $alt))) {
        $suggestion = '';
        $confidence = 'manual';
      }
    }

    return [
      'issues' => $issues,
      'camera' => $camera,
      'suggestion' => $suggestion,
      'confidence' => $confidence,
      'lang' => $altLang,
      'fixable' => self::fixable($alt, $issues, !empty($img['decorative'])) && $suggestion !== '',
    ];
  }

  /**
   * Tells whether Fix all may write this alt.
   *
   * Fix all only writes where the alt is missing, empty, or a file or camera
   * name. Other problems (too long, duplicate, "image of...") are listed for
   * review by hand. Images marked as decorative are never touched.
   *
   * @param string|null $alt
   *   Current alt, NULL when there is no alt attribute.
   * @param string[] $issues
   *   Issue codes from Rules::altIssues().
   * @param bool $decorative
   *   TRUE when the owner marked the image as decorative.
   *
   * @return bool
   *   TRUE when Fix all may write a new alt.
   */
  public static function fixable(?string $alt, array $issues, bool $decorative = FALSE): bool {
    if ($decorative) {
      return FALSE;
    }
    if (in_array('missing', $issues, TRUE) || in_array('filename', $issues, TRUE)) {
      return TRUE;
    }
    return Rules::looksLikeFilename(Rules::clean((string) $alt));
  }

  /**
   * Share of images whose alt text needs no change, 0 to 100.
   *
   * @param int $total
   *   Images scanned.
   * @param int $withIssue
   *   Images with at least one issue.
   *
   * @return int|null
   *   The score, or NULL when nothing was scanned.
   */
  public static function score(int $total, int $withIssue): ?int {
    if ($total <= 0) {
      return NULL;
    }
    return (int) round(100 * max(0, $total - $withIssue) / $total);
  }

}
