<?php

declare(strict_types=1);

namespace Drupal\alt_text_fixer;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\File\FileUrlGeneratorInterface;
use Drupal\Core\Session\AnonymousUserSession;

/**
 * Builds /llms.txt and the image sitemap from this site's own content.
 *
 * Only published nodes that an anonymous visitor may view are listed, so the
 * files never reveal anything a visitor could not already see. Nothing here
 * makes an outgoing request.
 */
class SeoBuilder {

  /**
   * Maximum entries in /llms.txt.
   */
  public const LLMS_MAX = 200;

  /**
   * Maximum pages in the image sitemap.
   */
  public const SITEMAP_MAX = 1000;

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected ConfigFactoryInterface $configFactory,
    protected FileUrlGeneratorInterface $fileUrlGenerator,
  ) {}

  /**
   * Is the "SEO extras" switch on?
   *
   * @return bool
   *   TRUE when the files may be served.
   */
  public function enabled(): bool {
    return (bool) $this->configFactory->get('alt_text_fixer.settings')->get('seo_extras')
      && $this->entityTypeManager->hasDefinition('node');
  }

  /**
   * Published nodes an anonymous visitor may view, newest first.
   *
   * @param int $limit
   *   Maximum nodes.
   * @param string $sort
   *   Field to sort on, "created" or "changed".
   *
   * @return \Drupal\Core\Entity\ContentEntityInterface[]
   *   The nodes.
   */
  protected function publicNodes(int $limit, string $sort): array {
    $storage = $this->entityTypeManager->getStorage('node');
    $anonymous = new AnonymousUserSession();
    $out = [];
    $offset = 0;

    // Fetch in pages, because some published nodes may still be hidden from
    // anonymous visitors by node access modules.
    while (count($out) < $limit && $offset < $limit * 5) {
      $ids = $storage->getQuery()
        ->accessCheck(FALSE)
        ->condition('status', 1)
        ->sort($sort, 'DESC')
        ->range($offset, 100)
        ->execute();
      if (!$ids) {
        break;
      }
      $offset += 100;
      foreach ($storage->loadMultiple($ids) as $node) {
        if ($node->access('view', $anonymous) && count($out) < $limit) {
          $out[] = $node;
        }
      }
    }
    return $out;
  }

  /**
   * A short Markdown map of the site for AI assistants (llmstxt.org format).
   *
   * @return string
   *   The file body.
   */
  public function buildLlms(): string {
    $site = $this->configFactory->get('system.site');
    $name = $this->line((string) $site->get('name'));
    $slogan = $this->line((string) $site->get('slogan'));
    $out = '# ' . ($name !== '' ? $name : 'Site') . "\n\n";
    if ($slogan !== '') {
      $out .= '> ' . $slogan . "\n\n";
    }

    $nodes = $this->publicNodes(self::LLMS_MAX, 'created');
    if ($nodes) {
      $out .= "## Content\n\n";
      foreach ($nodes as $node) {
        $title = str_replace(['[', ']'], ['(', ')'], $this->line((string) $node->label()));
        $out .= '- [' . $title . '](' . $node->toUrl('canonical', ['absolute' => TRUE])->toString() . ")\n";
      }
    }
    return $out;
  }

  /**
   * Google image sitemap of recently updated content.
   *
   * @param string $base
   *   Scheme and host of the site, to make relative image paths absolute.
   *
   * @return string
   *   The XML document.
   */
  public function buildSitemap(string $base): string {
    $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
      . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:image="http://www.google.com/schemas/sitemap-image/1.1">' . "\n";

    foreach ($this->publicNodes(self::SITEMAP_MAX, 'changed') as $node) {
      $images = $this->imagesOf($node, $base);
      if (!$images) {
        continue;
      }
      $xml .= '<url><loc>' . $this->xml($node->toUrl('canonical', ['absolute' => TRUE])->toString()) . '</loc>';
      foreach (array_slice($images, 0, 1000) as $src) {
        $xml .= '<image:image><image:loc>' . $this->xml($src) . '</image:loc></image:image>';
      }
      $xml .= "</url>\n";
    }
    return $xml . "</urlset>\n";
  }

  /**
   * Absolute image URLs of one node.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $node
   *   The node.
   * @param string $base
   *   Scheme and host of the site.
   *
   * @return string[]
   *   Unique image URLs.
   */
  protected function imagesOf(ContentEntityInterface $node, string $base): array {
    $srcs = [];
    foreach ($node->getFieldDefinitions() as $name => $definition) {
      $type = $definition->getType();
      if ($type === 'image') {
        foreach ($node->get($name) as $item) {
          $file = $item->entity ?? NULL;
          if ($file && method_exists($file, 'getFileUri')) {
            $srcs[] = $this->fileUrlGenerator->generateAbsoluteString($file->getFileUri());
          }
        }
      }
      elseif (isset(AltTextFixer::TEXT_FIELD_TYPES[$type])) {
        foreach ($node->get($name) as $item) {
          foreach (HtmlImages::find((string) $item->get('value')->getValue()) as $img) {
            $srcs[] = $img['src'];
          }
        }
      }
    }

    $out = [];
    foreach ($srcs as $src) {
      $src = trim((string) preg_replace('/#.*$/', '', (string) $src));
      if ($src === '' || stripos($src, 'data:') === 0) {
        continue;
      }
      if (str_starts_with($src, '//')) {
        $src = 'https:' . $src;
      }
      elseif (!preg_match('#^https?://#i', $src)) {
        $src = rtrim($base, '/') . '/' . ltrim($src, '/');
      }
      $out[$src] = TRUE;
    }
    return array_keys($out);
  }

  /**
   * One line of plain text.
   *
   * @param string $s
   *   Any text.
   *
   * @return string
   *   Text without tags or line breaks.
   */
  protected function line(string $s): string {
    return trim((string) preg_replace('/\s+/u', ' ', strip_tags($s)));
  }

  /**
   * Escapes text for XML.
   *
   * @param string $s
   *   Any text.
   *
   * @return string
   *   Escaped text.
   */
  protected function xml(string $s): string {
    return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
  }

}
