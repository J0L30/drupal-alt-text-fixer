<?php

declare(strict_types=1);

namespace Drupal\alt_text_fixer\Form;

use Drupal\Core\Link;
use Drupal\Core\Url;

/**
 * Shared helpers of the Alt Text Fixer forms: tables and labels.
 *
 * All values from the database go out as #plain_text, so they are escaped.
 */
trait ImageListTrait {

  /**
   * Builds a table of images.
   *
   * @param object[] $rows
   *   Rows of the items table.
   * @param bool $withSuggestion
   *   TRUE to show the suggested alt.
   *
   * @return array
   *   A render array.
   */
  protected function imageTable(array $rows, bool $withSuggestion): array {
    $header = [$this->t('Content'), $this->t('Image'), $this->t('Current alt'), $this->t('Issues')];
    if ($withSuggestion) {
      $header[] = $this->t('New alt');
      $header[] = $this->t('Confidence');
    }

    $out = [];
    foreach ($rows as $r) {
      $current = (int) $r->has_alt === 1 ? (string) $r->current_alt : (string) $this->t('(no alt attribute)');
      $issues = array_map(fn ($c) => $this->issueLabel($c), array_filter(explode(',', (string) $r->issues)));
      if ((int) $r->camera === 1) {
        $issues[] = $this->t('camera file name');
      }
      $line = [
        ['data' => $this->contentLink((string) $r->entity_type, (int) $r->entity_id, (string) $r->item_title)],
        ['data' => ['#plain_text' => basename((string) $r->src)]],
        ['data' => ['#plain_text' => $current]],
        ['data' => ['#plain_text' => implode(', ', $issues)]],
      ];
      if ($withSuggestion) {
        $line[] = [
          'data' => ['#plain_text' => (string) $r->suggestion],
          'dir' => $r->lang === 'ar' ? 'rtl' : 'ltr',
          'lang' => (string) $r->lang,
        ];
        $line[] = ['data' => ['#plain_text' => $this->confidenceLabel((string) $r->confidence)]];
      }
      $out[] = $line;
    }

    return [
      '#type' => 'table',
      '#header' => $header,
      '#rows' => $out,
    ];
  }

  /**
   * Link to the edit form of the content, or its title as plain text.
   *
   * @param string $type
   *   Entity type ID.
   * @param int $id
   *   Entity ID.
   * @param string $title
   *   Entity label.
   *
   * @return array
   *   A render array.
   */
  protected function contentLink(string $type, int $id, string $title): array {
    $route = 'entity.' . $type . '.edit_form';
    $label = $title !== '' ? $title : $type . ' ' . $id;
    try {
      $url = Url::fromRoute($route, [$type => $id]);
      return Link::fromTextAndUrl($label, $url)->toRenderable();
    }
    catch (\Exception $e) {
      return ['#plain_text' => $label];
    }
  }

  /**
   * Human label of an issue code.
   *
   * @param string $code
   *   Issue code.
   *
   * @return string
   *   Translated label.
   */
  protected function issueLabel(string $code): string {
    $labels = [
      'missing' => $this->t('missing or empty'),
      'filename' => $this->t('file or camera name'),
      'generic' => $this->t('too generic'),
      'too_long' => $this->t('longer than 125 characters'),
      'duplicate' => $this->t('same alt on several images'),
      'redundant_prefix' => $this->t('starts with "Image of"'),
      'title_only' => $this->t('only repeats the title'),
    ];
    return (string) ($labels[$code] ?? $code);
  }

  /**
   * Human label of a confidence level.
   *
   * @param string $code
   *   Confidence code.
   *
   * @return string
   *   Translated label.
   */
  protected function confidenceLabel(string $code): string {
    $labels = [
      'high' => $this->t('high (caption)'),
      'medium' => $this->t('medium (image title)'),
      'review' => $this->t('review (heading, file name or page title)'),
      'manual' => $this->t('manual'),
    ];
    return (string) ($labels[$code] ?? $code);
  }

  /**
   * Path of the .module file that holds the batch callbacks.
   *
   * @return string
   *   Path relative to the Drupal root.
   */
  protected function moduleFile(): string {
    return \Drupal::service('extension.list.module')->getPath('alt_text_fixer') . '/alt_text_fixer.module';
  }

}
