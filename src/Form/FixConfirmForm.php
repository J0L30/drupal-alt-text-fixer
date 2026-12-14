<?php

declare(strict_types=1);

namespace Drupal\alt_text_fixer\Form;

use Drupal\alt_text_fixer\AltTextFixer;
use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Dry-run preview of Fix all, then confirmation.
 */
final class FixConfirmForm extends ConfirmFormBase {

  use ImageListTrait;

  public function __construct(protected AltTextFixer $fixer) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static($container->get('alt_text_fixer.fixer'));
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'alt_text_fixer_fix_confirm';
  }

  /**
   * {@inheritdoc}
   */
  public function getQuestion() {
    return $this->formatPlural($this->fixer->countPending(), 'Write the new alt text on 1 image?', 'Write the new alt text on @count images?');
  }

  /**
   * {@inheritdoc}
   */
  public function getDescription() {
    return $this->t('Nothing has been changed yet: this is a preview of exactly what will be written. Each content item gets a new revision, and Undo restores the original tags byte for byte.');
  }

  /**
   * {@inheritdoc}
   */
  public function getConfirmText() {
    return $this->t('Fix all');
  }

  /**
   * {@inheritdoc}
   */
  public function getCancelUrl(): Url {
    return new Url('alt_text_fixer.dashboard');
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form = parent::buildForm($form, $form_state);
    $total = $this->fixer->countPending();
    if ($total === 0) {
      $form['empty'] = ['#markup' => $this->t('Nothing to fix. Run a scan first.')];
      unset($form['actions']['submit']);
      return $form;
    }
    $form['preview'] = $this->imageTable($this->fixer->getPreview(200), TRUE);
    $form['preview']['#weight'] = -10;
    if ($total > 200) {
      $form['more'] = [
        '#markup' => $this->t('The first 200 of @count images are shown.', ['@count' => $total]),
        '#weight' => -9,
      ];
    }
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    batch_set([
      'title' => $this->t('Writing alt text'),
      'operations' => [['alt_text_fixer_batch_fix', []]],
      'finished' => 'alt_text_fixer_batch_finished',
      'file' => $this->moduleFile(),
    ]);
    $form_state->setRedirectUrl($this->getCancelUrl());
  }

}
