<?php

declare(strict_types=1);

namespace Drupal\alt_text_fixer\Form;

use Drupal\alt_text_fixer\AltTextFixer;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Link;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * The one admin page: summary, Scan, Fix all, Undo and the review lists.
 *
 * Every action that changes data is a Form API submit (POST with a form
 * token) or a confirmation form, never a plain link.
 */
final class DashboardForm extends FormBase {

  use ImageListTrait;

  public function __construct(
    protected AltTextFixer $fixer,
    protected DateFormatterInterface $dateFormatter,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('alt_text_fixer.fixer'),
      $container->get('date.formatter'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'alt_text_fixer_dashboard';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $s = $this->fixer->getSummary();

    $form['summary'] = [
      '#theme' => 'alt_text_fixer_summary',
      '#score' => $s['score'],
      '#scanned' => $s['scanned'],
      '#with_issue' => $s['with_issue'],
      '#fixable' => $s['fixable'],
      '#camera' => $s['camera'],
      '#undo' => $s['undo'],
      '#last_scan' => $s['last_scan'] ? $this->dateFormatter->format($s['last_scan'], 'short') : NULL,
    ];

    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['scan'] = [
      '#type' => 'submit',
      '#value' => $this->t('Scan'),
      '#button_type' => 'primary',
      '#submit' => ['::submitScan'],
    ];
    if ($s['fixable'] > 0) {
      $form['actions']['fix'] = Link::createFromRoute($this->t('Fix all… (preview first)'), 'alt_text_fixer.fix', [], [
        'attributes' => ['class' => ['button']],
      ])->toRenderable();
    }
    if ($s['undo'] > 0) {
      $form['actions']['undo'] = Link::createFromRoute($this->t('Undo…'), 'alt_text_fixer.undo', [], [
        'attributes' => ['class' => ['button', 'button--danger']],
      ])->toRenderable();
    }
    if ($s['undo_failed'] > 0) {
      $form['actions']['retry'] = [
        '#type' => 'submit',
        '#value' => $this->t('Let Undo retry @count skipped images', ['@count' => $s['undo_failed']]),
        '#submit' => ['::submitRetryUndo'],
      ];
    }

    if ($s['issues']) {
      $rows = [];
      foreach ($s['issues'] as $code => $count) {
        $rows[] = [
          ['data' => ['#plain_text' => $this->issueLabel((string) $code)]],
          ['data' => ['#plain_text' => (string) $count]],
        ];
      }
      $form['issues'] = [
        '#type' => 'details',
        '#title' => $this->t('Issues found'),
        '#open' => TRUE,
        'table' => [
          '#type' => 'table',
          '#header' => [$this->t('Issue'), $this->t('Images')],
          '#rows' => $rows,
        ],
      ];
    }

    $preview = $this->fixer->getPreview(50);
    if ($preview) {
      $form['preview'] = [
        '#type' => 'details',
        '#title' => $this->t('What Fix all would write (first 50)'),
        '#open' => FALSE,
        'table' => $this->imageTable($preview, TRUE),
      ];
    }

    $manual = $this->fixer->getManual(50);
    if ($manual) {
      $form['manual'] = [
        '#type' => 'details',
        '#title' => $this->t('To review by hand (first 50)'),
        '#description' => $this->t('Fix all does not change these: the alt text exists but is too long, repeated, generic or starts with "Image of", or there is no honest context to build one from.'),
        '#open' => FALSE,
        'table' => $this->imageTable($manual, FALSE),
      ];
    }

    $form['note'] = [
      '#type' => 'item',
      '#markup' => $this->t('Every change is saved as a new revision with the log message "Alt Text Fixer". Content with a newer draft, or content you may not edit, is skipped.'),
    ];

    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    // Each button has its own submit handler.
  }

  /**
   * Starts the scan batch.
   */
  public function submitScan(array &$form, FormStateInterface $form_state): void {
    batch_set([
      'title' => $this->t('Scanning images'),
      'operations' => [['alt_text_fixer_batch_scan', []]],
      'finished' => 'alt_text_fixer_batch_finished',
      'file' => $this->moduleFile(),
    ]);
  }

  /**
   * Lets Undo try again the images it skipped.
   */
  public function submitRetryUndo(array &$form, FormStateInterface $form_state): void {
    $this->fixer->resetUndoFailures();
    $this->messenger()->addStatus($this->t('Skipped images will be tried again on the next Undo.'));
  }

}
