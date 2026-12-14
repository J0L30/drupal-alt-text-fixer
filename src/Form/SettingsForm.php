<?php

declare(strict_types=1);

namespace Drupal\alt_text_fixer\Form;

use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Settings: suggestion language, batch size and the optional SEO extras.
 */
class SettingsForm extends ConfigFormBase {

  /**
   * Cache tags invalidator.
   */
  protected CacheTagsInvalidatorInterface $cacheTagsInvalidator;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    $instance = parent::create($container);
    $instance->cacheTagsInvalidator = $container->get('cache_tags.invalidator');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'alt_text_fixer_settings';
  }

  /**
   * {@inheritdoc}
   */
  protected function getEditableConfigNames(): array {
    return ['alt_text_fixer.settings'];
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $config = $this->config('alt_text_fixer.settings');

    $form['language'] = [
      '#type' => 'select',
      '#title' => $this->t('Suggestion language'),
      '#options' => [
        'auto' => $this->t('Automatic: each translation, else the site language'),
        'mixed' => $this->t('Mixed: follow the language of each title'),
        'en' => $this->t('Always English'),
        'fr' => $this->t('Always French'),
        'ar' => $this->t('Always Arabic'),
      ],
      '#default_value' => $config->get('language') ?? 'auto',
      '#description' => $this->t('Words added to an alt follow the script of the title they come from, so Arabic and Latin text are never mixed in one alt.'),
    ];

    $form['batch_size'] = [
      '#type' => 'number',
      '#title' => $this->t('Items per batch step'),
      '#min' => 1,
      '#max' => 100,
      '#default_value' => $config->get('batch_size') ?? 20,
      '#description' => $this->t('Lower it if a big site times out.'),
    ];

    $form['seo_extras'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Serve /llms.txt and an image sitemap'),
      '#default_value' => (bool) $config->get('seo_extras'),
      '#description' => $this->t('Off by default. When on, <a href=":llms">/llms.txt</a> and <a href=":map">the image sitemap</a> list the titles, links and image addresses of published content that anonymous visitors can already see. Switch it off and both return "Page not found" at once.', [
        ':llms' => Url::fromRoute('alt_text_fixer.llms')->toString(),
        ':map' => Url::fromRoute('alt_text_fixer.image_sitemap')->toString(),
      ]),
    ];

    return parent::buildForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    if (!in_array($form_state->getValue('language'), ['auto', 'mixed', 'en', 'fr', 'ar'], TRUE)) {
      $form_state->setErrorByName('language', $this->t('Choose a language from the list.'));
    }
    parent::validateForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $this->config('alt_text_fixer.settings')
      ->set('language', (string) $form_state->getValue('language'))
      ->set('batch_size', max(1, min(100, (int) $form_state->getValue('batch_size'))))
      ->set('seo_extras', (bool) $form_state->getValue('seo_extras'))
      ->save();
    // Cached 404 pages and cached SEO files must follow the switch at once.
    $this->cacheTagsInvalidator->invalidateTags(['alt_text_fixer_seo', '4xx-response']);
    parent::submitForm($form, $form_state);
  }

}
