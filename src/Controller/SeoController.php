<?php

declare(strict_types=1);

namespace Drupal\alt_text_fixer\Controller;

use Drupal\alt_text_fixer\SeoBuilder;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Cache\CacheableResponse;
use Drupal\Core\Controller\ControllerBase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Serves /llms.txt and the image sitemap when "SEO extras" is on.
 */
final class SeoController extends ControllerBase {

  public function __construct(protected SeoBuilder $builder) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static($container->get('alt_text_fixer.seo'));
  }

  /**
   * Serves /llms.txt.
   *
   * @return \Drupal\Core\Cache\CacheableResponse
   *   Plain text response.
   */
  public function llms(): CacheableResponse {
    $this->guard();
    return $this->respond($this->builder->buildLlms(), 'text/plain; charset=utf-8');
  }

  /**
   * Serves the image sitemap.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request.
   *
   * @return \Drupal\Core\Cache\CacheableResponse
   *   XML response.
   */
  public function sitemap(Request $request): CacheableResponse {
    $this->guard();
    $response = $this->respond($this->builder->buildSitemap($request->getSchemeAndHttpHost()), 'application/xml; charset=utf-8');
    $response->getCacheableMetadata()->addCacheContexts(['url.site']);
    return $response;
  }

  /**
   * Answers "Page not found" while the switch is off.
   */
  protected function guard(): void {
    if (!$this->builder->enabled()) {
      throw new NotFoundHttpException();
    }
  }

  /**
   * Builds a cacheable response that follows content and setting changes.
   *
   * @param string $body
   *   Response body.
   * @param string $type
   *   Content type.
   *
   * @return \Drupal\Core\Cache\CacheableResponse
   *   The response.
   */
  protected function respond(string $body, string $type): CacheableResponse {
    $response = new CacheableResponse($body, 200, [
      'Content-Type' => $type,
      'X-Robots-Tag' => 'noindex',
      'X-Content-Type-Options' => 'nosniff',
    ]);
    $meta = (new CacheableMetadata())
      ->setCacheTags(['node_list', 'alt_text_fixer_seo', 'config:alt_text_fixer.settings', 'config:system.site'])
      ->setCacheMaxAge(43200);
    $response->addCacheableDependency($meta);
    return $response;
  }

}
