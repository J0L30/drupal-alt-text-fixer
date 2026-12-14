<?php

declare(strict_types=1);

namespace Drupal\alt_text_fixer\Form;

use Drupal\alt_text_fixer\AltTextFixer;
use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Confirmation of Undo.
 */
final class UndoConfirmForm extends ConfirmFormBase {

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
    return 'alt_text_fixer_undo_confirm';
  }

  /**
   * {@inheritdoc}
   */
  public function getQuestion() {
    return $this->formatPlural($this->fixer->countUndoPending(), 'Restore the original alt text of 1 image?', 'Restore the original alt text of @count images?');
  }

  /**
   * {@inheritdoc}
   */
  public function getDescription() {
    return $this->t('Images left untouched since the fix get their exact original tag back. Images edited since then get only their original alt back. Each content item gets a new revision.');
  }

  /**
   * {@inheritdoc}
   */
  public function getConfirmText() {
    return $this->t('Undo');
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
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    batch_set([
      'title' => $this->t('Restoring alt text'),
      'operations' => [['alt_text_fixer_batch_undo', []]],
      'finished' => 'alt_text_fixer_batch_finished',
      'file' => $this->moduleFile(),
    ]);
    $form_state->setRedirectUrl($this->getCancelUrl());
  }

}
